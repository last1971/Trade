<?php

namespace App\Console\Commands;

use App\Services\Elkopro\PartnerFtp;
use App\Services\Elkopro\PartnerWorkbook;
use App\Services\Elkopro\ProductCodes;
use App\Services\Marking\StockClassifService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class PublishElkoproPrice extends Command
{
    protected $signature = 'elkopro:publish-price {--dry-run : Только собрать локальный файл}
        {--source= : Копия прайса с FTP для пробного запуска}
        {--output= : Путь к результату пробного запуска}';
    protected $description = 'Обновить партнёрский прайс оптовой установки ЭлкоПро';

    public function handle(StockClassifService $stock, PartnerWorkbook $workbook): int
    {
        $preview = (bool)$this->option('dry-run');
        if (config('marking.stock_mode') !== 'sklad'
            || strtolower(basename(config('database.connections.firebird.database'))) !== 'opt.fdb') {
            $this->error('Команда доступна только на опте ЭлкоПро (opt.fdb)');
            return self::FAILURE;
        }
        if (!$preview && (!config('elkopro.enabled') || $this->option('source') || $this->option('output'))) {
            $this->error('Публикация выключена или указаны параметры пробного запуска');
            return self::FAILURE;
        }
        $coef = config('elkopro.coefficient');
        if (!is_numeric($coef) || !is_finite((float)$coef) || (float)$coef <= 0) {
            throw new RuntimeException('ELKOPRO_PRICE_COEF должен быть положительным числом');
        }
        $lock = $preview ? null : Cache::lock('elkopro:publish-price', 3600);
        if ($lock && !$lock->get()) {
            $this->error('Уже идёт обновление прайса');
            return self::FAILURE;
        }
        $source = $result = null;
        try {
            $updated = Cache::get(StockClassifService::CACHE_UPDATED_AT);
            if (!$updated || now()->diffInMinutes($updated) > 120) {
                throw new RuntimeException('Отсутствует свежий расчёт stock:classif за последние два часа');
            }
            $source = tmpfile();
            $result = tmpfile();
            $input = $this->option('source');
            $ftp = null;
            if (!$input) {
                $ftp = new PartnerFtp();
                $input = stream_get_meta_data($source)['uri'];
                $ftp->download($input);
            }
            $output = stream_get_meta_data($result)['uri'];
            $originalHash = hash_file('sha256', $input);
            $codes = new ProductCodes($preview);
            $rows = $stock->priceList(new Request(), (float)$coef);
            if (empty($rows)) {
                throw new RuntimeException('Оптовая выборка пуста, публикация остановлена');
            }
            $report = $workbook->build($input, $output, $rows, $codes);

            if ($preview) {
                $dest = $this->option('output') ?: storage_path('app/' . PartnerWorkbook::NAME);
                if (!is_dir(dirname($dest)) || (file_exists($dest) && realpath($dest) === realpath($input))) {
                    throw new RuntimeException('Укажите существующий каталог и отдельный файл для результата');
                }
                $staging = tempnam(dirname($dest), '.elkopro-');
                try {
                    if (!copy($output, $staging) || !rename($staging, $dest)) {
                        throw new RuntimeException('Не удалось сохранить пробный прайс');
                    }
                } finally {
                    if (is_file($staging)) {
                        unlink($staging);
                    }
                }
                $this->info("Пробный файл: $dest");
            } else {
                // Закрепляем номера до публикации. После ошибки FTP повтор использует те же номера.
                $codes->persist();
                $ftp->publish($output, $originalHash);
                $this->info('SHA-256 опубликованного XLSX: ' . hash_file('sha256', $output));
            }
            $this->info("Снимок $updated; коэффициент $coef; строк {$report['total']}; " .
                "изменено {$report['changed']}; добавлено {$report['added']}; удалено {$report['removed']}");
            return self::SUCCESS;
        } finally {
            if ($source) {
                fclose($source);
            }
            if ($result) {
                fclose($result);
            }
            if ($lock) {
                $lock->release();
            }
        }
    }
}
