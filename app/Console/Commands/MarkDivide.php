<?php

namespace App\Console\Commands;

use App\MarkDivision;
use App\Services\Marking\Division\DivisionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class MarkDivide extends Command
{
    protected $signature = 'chz:divide';
    protected $description = 'Продолжение сохранённых операций деления марок';

    public function handle(DivisionService $service): int
    {
        if (!Schema::connection('mysql')->hasTable('mark_divisions')) return 0;
        MarkDivision::whereNotNull('active_markcode')->where('paused', false)->orderBy('created_at')
            ->get()->each(function ($operation) use ($service) {
                try {
                    $service->advance($operation->id);
                } catch (\Throwable $e) {
                    report($e);
                    $this->error('Не удалось обработать операцию ' . $operation->id);
                }
            });
        return 0;
    }
}
