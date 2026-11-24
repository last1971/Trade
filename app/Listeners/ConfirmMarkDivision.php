<?php

namespace App\Listeners;

use App\Events\DivisionBatchConfirmed;
use App\MarkDivision;
use App\Services\Marking\Division\DivisionService;

class ConfirmMarkDivision
{
    public function __construct(private DivisionService $divisions)
    {
    }

    public function handle(DivisionBatchConfirmed $event): void
    {
        try {
            $id = MarkDivision::where('batch_id', $event->batchId)->whereNotNull('active_markcode')
                ->where('paused', false)->whereIn('stage', ['reporting', 'confirming'])->value('id');
            if ($id !== null) $this->divisions->advance($id);
        } catch (\Throwable $e) {
            // Пачка уже подтверждена. Незавершённое деление подхватит chz:divide.
            report($e);
        }
    }
}
