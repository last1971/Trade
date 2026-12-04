<?php

namespace Tests\Feature;

use App\Services\Elkopro\PartnerWorkbook;
use App\Services\Elkopro\ProductCodes;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;

class ElkoproPriceTest extends TestCase
{
    public function test_removed_product_returns_with_original_code_and_text_id(): void
    {
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('mysql');
        $migration = require database_path('migrations/2026_11_20_000000_create_elkopro_price_codes.php');
        $migration->up();
        $source = tmpfile();
        $result = tmpfile();
        try {
            $a = stream_get_meta_data($source)['uri'];
            $b = stream_get_meta_data($result)['uri'];
            $book = new Spreadsheet();
            $sheet = $book->getActiveSheet()->setTitle('Sheet1');
            $sheet->fromArray(['code', 'ID', 'title', 'description', 'dc', 'brand', 'кратность', 'min',
                'available', 'price RUB (USD) с ндс', 'delivery']);
            $sheet->fromArray([ProductCodes::PREFIX . '1', null, 'G968B(S)', 'G968B(S)', '24+', 'Gainta',
                1, 1, 456, 760.95, 14], null, 'A2');
            $sheet->setCellValueExplicit('B2', '007', DataType::TYPE_STRING);
            $sheet->getStyle('J1')->getFont()->setBold(true);
            (new Xlsx($book))->save($a);
            $book->disconnectWorksheets();

            $new = ['code' => 9999999, 'description' => 'new part', 'title' => '00123', 'dc' => '26+',
                'brand' => '', 'available' => 2, 'price' => 1.12];
            $old = array_merge($new, ['code' => 532100, 'title' => 'G968B(S)', 'description' => 'G968B(S)']);
            $builder = new PartnerWorkbook();
            $codes = new ProductCodes(false);
            $this->assertSame(['total' => 1, 'changed' => 0, 'added' => 1, 'removed' => 1],
                $builder->build($a, $b, [$new], $codes));
            $codes->persist();
            $codes = new ProductCodes(false);
            $builder->build($b, $a, [$old, $new], $codes);
            $codes->persist();
            $this->assertSame(['total' => 2, 'changed' => 0, 'added' => 0, 'removed' => 0],
                $builder->build($a, $b, [$new, $old], new ProductCodes(false)));
            $sheet = IOFactory::load($b)->getActiveSheet();
            $this->assertSame('price RUB с ндс', $sheet->getCell('J1')->getValue());
            $this->assertTrue($sheet->getStyle('J1')->getFont()->getBold());
            $this->assertSame('00123', $sheet->getCell('C2')->getValue());
            $this->assertSame('N/A', $sheet->getCell('F2')->getValue());
            $this->assertSame(14, $sheet->getCell('K2')->getValue());
            $this->assertSame(ProductCodes::PREFIX . '1', $sheet->getCell('A3')->getValue());
            $this->assertSame('007', $sheet->getCell('B3')->getValue());
            // У существующей позиции меняется только год, цена и количество прежние.
            $old['dc'] = '25+';
            $this->assertSame(['total' => 2, 'changed' => 1, 'added' => 0, 'removed' => 0],
                $builder->build($b, $a, [$new, $old], new ProductCodes(false)));
            $updated = IOFactory::load($a)->getActiveSheet();
            $this->assertSame('price RUB с ндс', $updated->getCell('J1')->getValue());
            $this->assertSame('26+', $updated->getCell('E2')->getValue());
            $this->assertSame('25+', $updated->getCell('E3')->getValue());
            $this->assertSame('007', $updated->getCell('B3')->getValue());

            $this->expectException(RuntimeException::class);
            $codes->identify(ProductCodes::PREFIX . '1', 'reassigned product');
        } finally {
            fclose($source);
            fclose($result);
        }
    }
}
