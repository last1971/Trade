<?php

namespace App\Services\Marking\Division;

use App\MarkDivision;
use App\Services\Marking\ChzOrderService;
use App\Services\Marking\MarkCodeChzService;

class RegisterDivisionCodes implements DivisionStep
{
    public function __construct(private DivisionLedger $ledger, private ChzOrderService $orders,
        private MarkCodeChzService $info, private DivisionRules $rules)
    {
    }

    public function execute(MarkDivision $operation): void
    {
        // Firebird мог закоммититься до сбоя записи состояния в MySQL.
        $result = $this->ledger->recover($operation);
        if (!$result) {
            $this->rules->chz($this->info->info($operation->parent_ki), $operation->original_quantity);
            $result = $this->ledger->register($operation, $this->orders->codes($operation->order_id));
        }
        $operation->batch_id = $result['batch_id'];
        $operation->children = $result['children'];
        $operation->stage = 'reporting';
        $operation->save();
    }
}
