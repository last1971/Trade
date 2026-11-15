<?php

namespace App\Services\Marking\Division;

use App\MarkDivision;
use App\Services\Marking\ChzOrderService;
use App\Services\Marking\ChzClient;
use App\Services\Marking\ChzNotFoundException;
use App\Services\Marking\MarkCodeChzService;
use App\Services\Marking\MarkingException;

class EmitDivisionCodes implements DivisionStep
{
    public function __construct(private ChzOrderService $orders, private ChzClient $client,
        private DivisionLedger $ledger, private DivisionRules $rules, private MarkCodeChzService $info)
    {
    }

    public function execute(MarkDivision $operation): void
    {
        if (!$operation->order_id) {
            if ($operation->emission_started) {
                // Только чтение: повторная эмиссия при потерянном ответе недопустима.
                try {
                    $job = $this->client->get('jobs/' . rawurlencode($operation->requestId()));
                } catch (ChzNotFoundException $e) {
                    throw new MarkingException('Запрос выпуска не найден в сервисе. Автоматический повтор запрещён: сначала проверьте, был ли создан заказ.');
                }
                if (($job['status'] ?? '') !== 'DONE') {
                    throw new MarkingException('Результат выпуска ещё неизвестен. Проверьте результат запроса; повторный выпуск заблокирован.');
                }
                $answer = $job['response'] ?? [];
            } else {
                $this->ledger->validateOperation($operation);
                $this->rules->chz($this->info->info($operation->parent_ki), $operation->original_quantity);
                // Записываем намерение ДО внешнего вызова, вне транзакции запроса.
                $operation->emission_started = true;
                $operation->save();
                $answer = $this->orders->order($operation->gtin, count($operation->quantities), $operation->requestId());
            }
            if (empty($answer['ok']) || empty($answer['orderId'])) {
                throw new MarkingException($answer['failed'][0]['reason'] ?? 'Номер заказа не получен. Повторный выпуск заблокирован.');
            }
            $operation->order_id = $answer['orderId'];
            $operation->save();
        }
        $status = $this->orders->status($operation->order_id);
        if (($status['status'] ?? '') === 'REJECTED') {
            throw new MarkingException($status['gtins'][0]['rejectionReason'] ?? 'ЧЗ отклонил выпуск марок');
        }
        if (($status['status'] ?? '') !== 'READY') return;
        $codes = $this->orders->codes($operation->order_id);
        if (count($codes) !== count($operation->quantities)) {
            throw new MarkingException('Количество выпущенных марок не совпадает с операцией');
        }
        // Стабильное сопоставление: одна строка ввода = одна новая марка.
        usort($codes, fn($a, $b) => strcmp($a['ki'], $b['ki']));
        $children = [];
        foreach ($codes as $i => $code) {
            if (substr($code['ki'], 2, 14) !== $operation->gtin || empty($code['km'])) {
                throw new MarkingException('Получена марка другого товара или без полного КМ');
            }
            $children[] = ['ki' => $code['ki'], 'quantity' => $operation->quantities[$i]];
        }
        if (count(array_unique(array_column($children, 'ki'))) !== count($children)) {
            throw new MarkingException('В заказе повторяются коды');
        }
        $operation->children = $children;
        $operation->stage = 'registering';
        $operation->save();
    }
}
