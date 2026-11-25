<?php

namespace App\Services\Elkopro;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ProductCodes
{
    public const TABLE = 'elkopro_price_codes';
    public const PREFIX = 'ЭлкоПро#СКЛАД КЛИЕНТА#';

    // В первом прайсе партнёра уже использовались номера до 5018 включительно.
    private const HISTORICAL_MAX = 5018;
    private array $byGoods = [];
    private array $byNumber = [];
    private array $new = [];
    private array $updates = [];
    private int $last = self::HISTORICAL_MAX;

    public static function initialRows(): array
    {
        $file = fopen(__DIR__ . '/../../../resources/elkopro/product-codes.csv', 'rb');
        try {
            $header = fgetcsv($file);
            $rows = [];
            while (($values = fgetcsv($file)) !== false) {
                $rows[] = array_combine($header, $values);
            }
            return $rows;
        } finally {
            fclose($file);
        }
    }

    public function __construct(bool $preview)
    {
        $rows = $preview && !Schema::connection('mysql')->hasTable(self::TABLE)
            ? self::initialRows()
            : DB::connection('mysql')->table(self::TABLE)->get()->map(fn($r) => (array)$r);
        foreach ($rows as $row) {
            $this->register($row);
        }
    }

    private function register(array $row): void
    {
        $this->byGoods[$row['goodscode']] = $row;
        $this->byNumber[self::PREFIX . $row['number']] = $row;
        $this->last = max($this->last, (int)$row['number']);
    }

    public function identify(string $code, string $description): int
    {
        $row = $this->byNumber[$code] ?? null;
        if (!$row || !hash_equals($row['description_hash'], hash('sha256', $description))) {
            throw new RuntimeException("Требуется сверка привязки: $code");
        }
        return (int)$row['goodscode'];
    }

    public function rememberRemovedId(int $goods, $value, string $type): void
    {
        // Храним тип Excel: текстовый ID с ведущими нулями должен вернуться как текст.
        $encoded = $value === null ? null : json_encode([$value, $type], JSON_THROW_ON_ERROR);
        if ($encoded !== ($this->byGoods[$goods]['partner_id'] ?? null)) {
            $this->updates[$goods]['partner_id'] = $encoded;
        }
    }

    public function previousId(int $goods): array
    {
        $encoded = $this->byGoods[$goods]['partner_id'] ?? null;
        return $encoded === null ? [null, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NULL]
            : json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    }

    public function forAppend(int $goods, string $description): string
    {
        // При возврате товара описание в учётной базе могло измениться.
        $hash = hash('sha256', $description);
        $row = $this->byGoods[$goods] ?? [
            'goodscode' => $goods, 'number' => ++$this->last, 'description_hash' => $hash,
        ];
        if (isset($this->byGoods[$goods]) && $row['description_hash'] !== $hash) {
            $this->updates[$goods]['description_hash'] = $hash;
        }
        if (!isset($this->byGoods[$goods])) {
            $this->new[] = $row;
            $this->register($row);
        }
        return self::PREFIX . $row['number'];
    }

    public function persist(): void
    {
        DB::connection('mysql')->transaction(function () {
            foreach ($this->updates as $goods => $fields) {
                DB::connection('mysql')->table(self::TABLE)->where('goodscode', $goods)
                    ->update($fields);
            }
            foreach (array_chunk($this->new, 250) as $chunk) {
                DB::connection('mysql')->table(self::TABLE)->insert($chunk);
            }
        });
    }
}
