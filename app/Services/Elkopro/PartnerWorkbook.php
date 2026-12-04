<?php

namespace App\Services\Elkopro;

use App\Exports\StockPriceListExport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class PartnerWorkbook
{
    public const NAME = 'Prise_ElkoPro.xlsx';
    private const LEGACY_PRICE_HEADING = 'price RUB (USD) с ндс';

    public function build(string $source, string $target, array $stock, ProductCodes $codes): array
    {
        $goods = [];
        foreach ($stock as $row) {
            $id = (int)$row['code'];
            if ($id <= 0 || isset($goods[$id]) || $row['available'] <= 0 || $row['price'] <= 0) {
                throw new RuntimeException("Некорректная складская позиция $id");
            }
            $goods[$id] = $row;
        }
        if (!$goods) {
            throw new RuntimeException('Оптовый прайс пуст');
        }

        $book = IOFactory::createReader('Xlsx')->load($source);
        try {
            $sheet = $book->getSheetByName('Sheet1');
            // Старый шаблон допускаем только на входе. Остальные заголовки проверяем строго.
            if ($sheet && $sheet->getCell('J1')->getValue() === self::LEGACY_PRICE_HEADING) {
                $sheet->setCellValueExplicit('J1', StockPriceListExport::HEADINGS[9], DataType::TYPE_STRING);
            }
            if (!$sheet || $book->getSheetCount() !== 1 || $sheet->getHighestDataColumn() !== 'K'
                || $sheet->rangeToArray('A1:K1')[0] !== StockPriceListExport::HEADINGS) {
                throw new RuntimeException('Изменилась структура прайса партнёра');
            }

            $end = $sheet->getHighestDataRow();
            $styles = [];
            foreach (range('A', 'K') as $col) {
                $styles[$col] = $sheet->getCell($col . $end)->getXfIndex();
            }
            $seen = [];
            $next = 2;
            $changed = $removed = 0;
            for ($r = 2; $r <= $end; ++$r) {
                $code = (string)$sheet->getCell('A' . $r)->getValue();
                $id = $codes->identify($code, (string)$sheet->getCell('D' . $r)->getValue());
                if (isset($seen[$id])) {
                    throw new RuntimeException("Повтор кода партнёра $code");
                }
                $seen[$id] = true;
                if (!isset($goods[$id])) {
                    $partnerId = $sheet->getCell('B' . $r);
                    $codes->rememberRemovedId($id, $partnerId->getValue(), $partnerId->getDataType());
                    ++$removed;
                    continue;
                }
                $row = $goods[$id];
                unset($goods[$id]);
                if ((string)$sheet->getCell('E' . $r)->getValue() !== $row['dc']
                    || (float)$sheet->getCell('I' . $r)->getValue() !== (float)$row['available']
                    || round((float)$sheet->getCell('J' . $r)->getValue(), 2) !== (float)$row['price']) {
                    ++$changed;
                }
                if ($next !== $r) {
                    $this->copyRow($sheet, $r, $next);
                }
                $sheet->setCellValueExplicit('E' . $next, $row['dc'], DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('I' . $next, $row['available'], DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit('J' . $next, $row['price'], DataType::TYPE_NUMERIC);
                ++$next;
            }

            ksort($goods, SORT_NUMERIC);
            foreach ($goods as $id => $row) {
                $row['code'] = $codes->forAppend($id, $row['description']);
                $row['brand'] = $row['brand'] ?: 'N/A';
                [$partnerId, $idType] = $codes->previousId($id);
                $values = StockPriceListExport::formatRow($row, $partnerId, 14);
                foreach (array_combine(range('A', 'K'), $values) as $column => $value) {
                    $type = $column === 'B' ? $idType :
                        ($column >= 'G' ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                    $sheet->getCell($column . $next)->setValueExplicit($value, $type)->setXfIndex($styles[$column]);
                }
                ++$next;
            }
            if ($next <= $end) {
                $sheet->removeRow($next, $end - $next + 1);
            }
            $filter = $sheet->getAutoFilter()->getRange();
            if ($filter && preg_match('/^([A-K]1:[A-K])\d+$/', $filter, $matches)) {
                $sheet->setAutoFilter($matches[1] . ($next - 1));
            }
            (new Xlsx($book))->save($target);
            return ['total' => $next - 2, 'changed' => $changed, 'added' => count($goods), 'removed' => $removed];
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function copyRow(Worksheet $sheet, int $from, int $to): void
    {
        foreach (range('A', 'K') as $column) {
            $cell = $sheet->getCell($column . $from);
            $value = $cell->getValue();
            $type = $cell->getDataType();
            $style = $cell->getXfIndex();
            $sheet->getCell($column . $to)->setValueExplicit($value, $type)->setXfIndex($style);
        }
    }
}
