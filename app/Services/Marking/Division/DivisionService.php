<?php

namespace App\Services\Marking\Division;

use App\MarkDivision;
use App\Services\Marking\ChzOutboxService;
use App\Services\Marking\MarkCodeChzService;
use App\Services\Marking\MarkingException;
use Illuminate\Support\Facades\DB;

/** Координатор сохраняемой операции: продолжает готовые этапы под одной блокировкой. */
class DivisionService
{
    public function __construct(private DivisionRules $rules, private DivisionLedger $ledger,
        private MarkCodeChzService $info, private ChzOutboxService $outbox,
        private EmitDivisionCodes $emit, private RegisterDivisionCodes $register,
        private ObserveDivisionReport $observe)
    {
    }

    public function latest(int $id): ?MarkDivision
    {
        return MarkDivision::where('markcode', $id)->orderByRaw('active_markcode IS NULL')
            ->orderByDesc('created_at')->first();
    }

    public function start(int $id, string $requestId, array $quantities, string $actor): MarkDivision
    {
        return $this->locked('parent:' . $id, function () use ($id, $requestId, $quantities, $actor) {
            $existing = MarkDivision::find($requestId);
            if ($existing) {
                $values = $this->rules->quantities($quantities, $existing->original_quantity);
                if ($existing->markcode !== $id || $existing->quantities !== $values) {
                    throw new MarkingException('Этот идентификатор уже относится к другому делению');
                }
                return $existing;
            }
            if (MarkDivision::where('active_markcode', $id)->exists()) {
                throw new MarkingException('Деление этой марки уже выполняется. Обновите состояние операции.');
            }
            if (!$this->outbox->enabled()) throw new MarkingException('Очередь отправки в ЧЗ выключена');
            $parent = $this->ledger->validateParent($id);
            $values = $this->rules->quantities($quantities, $parent->QUANTITY);
            $this->rules->chz($this->info->info(trim($parent->KI)), $parent->QUANTITY);
            return MarkDivision::create([
                'id' => $requestId, 'markcode' => $id, 'active_markcode' => $id,
                'parent_ki' => trim($parent->KI), 'gtin' => trim($parent->GTIN),
                'original_quantity' => $parent->QUANTITY, 'quantities' => $values,
                'stage' => 'emitting', 'created_by' => mb_substr('web:' . $actor, 0, 32),
            ]);
        });
    }

    public function resume(int $id, string $operationId): MarkDivision
    {
        return $this->locked('operation:' . $operationId, function () use ($id, $operationId) {
            $operation = MarkDivision::where('markcode', $id)->findOrFail($operationId);
            if ($operation->stage !== 'done') {
                $operation->paused = false;
                $operation->error = null;
                $operation->save();
            }
            return $operation;
        });
    }

    public function advance(string $id): void
    {
        $this->locked('operation:' . $id, function () use ($id) {
            $operation = MarkDivision::findOrFail($id);
            if ($operation->paused || $operation->stage === 'done') return;
            if (!$this->outbox->enabled()) return;
            try {
                $steps = ['emitting' => $this->emit, 'registering' => $this->register,
                    'reporting' => $this->observe, 'confirming' => $this->observe];
                $previous = null;
                while ($operation->stage !== 'done') {
                    $step = $steps[$operation->stage] ?? null;
                    if (!$step) throw new MarkingException('Неизвестный этап деления');
                    // Тот же обработчик продолжит со следующей проверкой внешнего состояния.
                    if ($step === $previous) break;
                    $step->execute($operation);
                    $previous = $step;
                }
            } catch (\Throwable $e) {
                $operation->paused = true;
                // Исключения SQL могут содержать полный КМ: технические детали в API не выводим.
                $operation->error = $e instanceof MarkingException ? $e->getMessage()
                    : 'Не удалось выполнить этап. Данные операции сохранены; проверьте состояние и повторите проверку.';
                $operation->save();
                if (!$e instanceof MarkingException) report($e);
            }
        });
    }

    private function locked(string $key, callable $callback)
    {
        // Сессионная блокировка MySQL переживает долгий HTTP-вызов без TTL,
        // но освобождается при падении процесса. Не держит открытую транзакцию.
        $db = DB::connection('mysql');
        $name = 'mark-division:' . substr(hash('sha256', $key), 0, 48);
        $lock = $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name]);
        if (!$lock || (int)$lock->acquired !== 1) throw new MarkingException('Операция уже обрабатывается; обновите состояние');
        try {
            return $callback();
        } finally {
            $db->selectOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
