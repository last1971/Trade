<?php

namespace App\Services\Marking\Division;

use App\ChzBatch;
use App\MarkCode;
use App\MarkDivision;
use App\Services\Marking\MarkingException;
use Illuminate\Support\Facades\DB;

/** Весь товарный учёт деления: существующая SP, связи и очередь Firebird. */
class DivisionLedger
{
    public function __construct(private DivisionRules $rules)
    {
    }

    public function validateParent(int $id, ?int $expected = null): MarkCode
    {
        $parent = MarkCode::findOrFail($id);
        $this->rules->parent($parent->getAttributes(), $expected);
        $pending = DB::connection('firebird')->select(
            'select first 1 b.ID from CHZ_BATCH b join CHZ_BATCH_KI k on k.BATCH_ID = b.ID '
            . 'join MARKCODES m on m.KI = k.KI '
            . 'left join MARKCODES_REMARK r on r.NEW_MARKCODE = m.MARKCODE and r.REMARK_TYPE = 2 '
            . "where (m.MARKCODE = ? or r.OLD_MARKCODE = ?) and b.KIND in ('division', 'apply', 'intro') "
            . "and (b.STATUS is null or b.STATUS <> 'DONE')", [$id, $id]);
        if ($pending) throw new MarkingException('У марки есть незавершённая отправка в ЧЗ; сначала завершите её');
        return $parent;
    }

    public function validateOperation(MarkDivision $operation): MarkCode
    {
        $parent = $this->validateParent($operation->markcode, $operation->original_quantity);
        if (trim($parent->KI) !== $operation->parent_ki || trim($parent->GTIN) !== $operation->gtin) {
            throw new MarkingException('Исходная марка изменилась. Операция остановлена.');
        }
        return $parent;
    }

    public function recover(MarkDivision $operation): ?array
    {
        $children = [];
        foreach ($operation->children as $child) {
            $row = DB::connection('firebird')->selectOne(
                'select m.MARKCODE, m.QUANTITY, r.OLD_MARKCODE, r.TRANSFERRED_QTY '
                . 'from MARKCODES m left join MARKCODES_REMARK r on r.NEW_MARKCODE = m.MARKCODE and r.REMARK_TYPE = 2 '
                . 'where m.KI = ?', [$child['ki']]);
            if (!$row) continue;
            if ((int)$row->OLD_MARKCODE !== $operation->markcode || (int)$row->TRANSFERRED_QTY !== $child['quantity']) {
                throw new MarkingException('Новая марка уже использована в другой операции');
            }
            $children[] = $child + ['id' => (int)$row->MARKCODE];
        }
        if (!$children) return null;
        if (count($children) !== count($operation->children)) {
            throw new MarkingException('В базе найдена только часть деления. Нужна проверка; повторная запись запрещена.');
        }
        $batch = $this->findBatch(array_column($children, 'ki'));
        if (!$batch) throw new MarkingException('Марки записаны, но единая пачка деления не найдена');
        return ['children' => $children, 'batch_id' => (int)$batch->ID];
    }

    public function register(MarkDivision $operation, array $codes): array
    {
        $kms = array_column($codes, 'km', 'ki');
        $db = DB::connection('firebird');
        $db->getPdo()->setAttribute(\PDO::ATTR_AUTOCOMMIT, 0);
        $db->beginTransaction();
        try {
            // Общая блокировка строки защищает запись и от параллельного Delphi.
            $db->selectOne('select MARKCODE from MARKCODES where MARKCODE = ? with lock', [$operation->markcode]);
            $recovered = $this->recover($operation);
            if ($recovered) {
                $db->commit();
                return $recovered;
            }
            $this->validateOperation($operation);
            $children = [];
            foreach ($operation->children as $child) {
                $km = $kms[$child['ki']] ?? '';
                if (strpos($km, chr(29)) === false || strlen($km) > 150 || strncmp($km, $child['ki'], strlen($child['ki'])) !== 0) {
                    throw new MarkingException('Полный код новой марки отсутствует или не соответствует КИ');
                }
                $row = $db->selectOne('select NEW_MARKCODE from MARKCODE_SPLIT(?, ?, ?, ?)',
                    [$operation->parent_ki, $child['ki'], $child['quantity'], $km]);
                if (!$row || !$row->NEW_MARKCODE) throw new MarkingException('Процедура деления не вернула новую марку');
                $children[] = $child + ['id' => (int)$row->NEW_MARKCODE];
            }
            $batch = new ChzBatch([
                'KIND' => ChzBatch::KIND_DIVISION, 'CNT' => count($children),
                'STATUS' => ChzBatch::STATUS_READY, 'CREATED_BY' => $operation->created_by,
            ]);
            $batch->save();
            foreach ($children as $child) {
                $db->table('CHZ_BATCH_KI')->insert(['BATCH_ID' => $batch->ID, 'KI' => $child['ki']]);
            }
            $db->commit();
            return ['children' => $children, 'batch_id' => (int)$batch->ID];
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            $db->getPdo()->setAttribute(\PDO::ATTR_AUTOCOMMIT, 1);
        }
    }

    private function findBatch(array $kis): ?ChzBatch
    {
        // Повтор отчёта через общий outbox создаёт новую пачку с теми же КИ.
        $ids = DB::connection('firebird')->table('CHZ_BATCH_KI')->where('KI', $kis[0])->pluck('BATCH_ID');
        foreach (ChzBatch::whereIn('ID', $ids)->where('KIND', ChzBatch::KIND_DIVISION)->orderByDesc('ID')->get() as $batch) {
            $actual = $batch->kis();
            if (count($actual) === count($kis) && !array_diff($kis, $actual)) return $batch;
        }
        return null;
    }

    public function batch(MarkDivision $operation): ChzBatch
    {
        $batch = $this->findBatch(array_column($operation->children, 'ki'));
        if (!$batch) throw new MarkingException('Пачка деления не найдена');
        $operation->batch_id = (int)$batch->ID;
        return $batch;
    }

    public function verifyQuantities(MarkDivision $operation): void
    {
        $expected = [$operation->parent_ki => $operation->remaining()];
        foreach ($operation->children as $child) $expected[$child['ki']] = $child['quantity'];
        foreach ($expected as $ki => $quantity) {
            $actual = MarkCode::where('KI', $ki)->value('QUANTITY');
            if ($actual === null || (int)$actual !== $quantity) {
                throw new MarkingException('Количество в нашей базе изменилось: ' . $ki . '. Требуется сверка.');
            }
        }
    }
}
