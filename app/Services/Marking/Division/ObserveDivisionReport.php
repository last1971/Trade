<?php

namespace App\Services\Marking\Division;

use App\ChzBatch;
use App\MarkDivision;
use App\Services\Marking\ChzClient;
use App\Services\Marking\MarkingException;

/** Отправляет и проверяет отчёт существующая очередь. Здесь только состояние операции и итоговая сверка. */
class ObserveDivisionReport implements DivisionStep
{
    public function __construct(private DivisionLedger $ledger, private ChzClient $client)
    {
    }

    public function execute(MarkDivision $operation): void
    {
        $batch = $this->ledger->batch($operation);
        if ($batch->STATUS === ChzBatch::STATUS_ERROR) {
            throw new MarkingException($batch->ERROR_TEXT ?: 'Отчёт о делении отклонён. Откройте очередь отправки в ЧЗ.');
        }
        if ($batch->REPORT_ID) $operation->stage = 'confirming';
        if ($batch->STATUS === ChzBatch::STATUS_DONE) {
            $expected = [$operation->parent_ki => $operation->remaining()];
            foreach ($operation->children as $child) $expected[$child['ki']] = $child['quantity'];
            // Родитель и до 500 детей: сверяем ограниченными пачками.
            $actual = [];
            foreach (array_chunk(array_keys($expected), 500) as $kis) {
                $answer = $this->client->post('codes/info', ['inn' => $this->client->inn(), 'codes' => $kis]);
                foreach ($answer['codes'] ?? [] as $code) $actual[$code['ki']] = $code;
            }
            foreach ($expected as $ki => $quantity) {
                $code = $actual[$ki] ?? [];
                if (empty($code['known']) || !isset($code['quantity']) || $code['quantity'] !== $quantity) {
                    throw new MarkingException('Отчёт принят, но количество ещё не подтверждено для ' . $ki . '. Проверьте результат позже.');
                }
            }
            $this->ledger->verifyQuantities($operation);
            $operation->stage = 'done';
            $operation->active_markcode = null;
        }
        $operation->save();
    }
}
