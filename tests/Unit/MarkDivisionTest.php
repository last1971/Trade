<?php

namespace Tests\Unit;

use App\ChzBatch;
use App\MarkCode;
use App\Events\DivisionBatchConfirmed;
use App\Listeners\ConfirmMarkDivision;
use App\Http\Controllers\Api\MarkDivisionController;
use App\MarkDivision;
use App\Services\Marking\ChzClient;
use App\Services\Marking\ChzOrderService;
use App\Services\Marking\ChzOutboxService;
use App\Services\Marking\MarkCodeChzService;
use App\Services\Marking\MarkingException;
use App\Services\Marking\Division\{DivisionRules, DivisionLedger, DivisionService, EmitDivisionCodes, RegisterDivisionCodes, ObserveDivisionReport};
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\TestCase;

class MarkDivisionTest extends TestCase
{
    private Capsule $db;
    private DivisionRules $rules;

    protected function setUp(): void
    {
        $this->db = new Capsule;
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'mysql');
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $container = $this->db->getContainer();
        $container->instance('db', $this->db->getDatabaseManager());
        $container->bind('db.schema', fn() => $this->db->getConnection('mysql')->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();
        $pdo = $this->db->getConnection('mysql')->getPdo();
        $pdo->sqliteCreateFunction('GET_LOCK', fn() => 1);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', fn() => 1);
        $migration = require __DIR__ . '/../../database/migrations/2026_11_15_000000_create_mark_divisions_table.php';
        $migration->up();
        $this->rules = new DivisionRules;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        $this->db->getDatabaseManager()->disconnect('mysql');
    }

    private function operation(array $values = []): MarkDivision
    {
        return MarkDivision::create($values + [
            'id' => 'c594e446-cb58-41de-87b6-d7c768b49f51', 'markcode' => 42, 'active_markcode' => 42,
            'parent_ki' => '0100400004553708215PARENT', 'gtin' => '00400004553708',
            'original_quantity' => 190, 'quantities' => [50, 30], 'stage' => 'emitting', 'created_by' => 'test',
        ]);
    }

    private function info(): array
    {
        return ['ok' => true, 'code' => ['known' => true, 'ours' => true, 'status' => 'INTRODUCED', 'quantity' => 190]];
    }

    public function invalidQuantities(): array
    {
        return [[[]], [[0]], [[-1]], [[1.2]], [['1.0']], [['1e2']], [['+1']], [['']], [[true]], [[190]], [[100, 90]], [['999999999999999999999999']], [array_fill(0, 501, 1)]];
    }

    /** @dataProvider invalidQuantities */
    public function testInvalidQuantitiesAreRejected(array $values): void
    {
        $this->expectException(MarkingException::class);
        $this->rules->quantities($values, 190);
    }

    public function testOneUnitMustRemainAndIntegerStringsAreAccepted(): void
    {
        $this->assertSame([100, 89], $this->rules->quantities(['100', 89], 190));
    }

    public function testUnknownChzQuantityIsNotOne(): void
    {
        $answer = $this->info();
        $answer['code']['quantity'] = null;
        $this->expectException(MarkingException::class);
        $this->rules->chz($answer, 190);
    }

    public function testDifferentOrAlienChzCodeCannotBeSplit(): void
    {
        $answer = $this->info();
        $answer['code']['ours'] = false;
        $this->expectException(MarkingException::class);
        $this->rules->chz($answer, 190);
    }

    public function testEmissionIntentSurvivesTimeoutAndNextAttemptOnlyReadsJob(): void
    {
        $operation = $this->operation();
        $orders = Mockery::mock(ChzOrderService::class);
        $client = Mockery::mock(ChzClient::class);
        $ledger = Mockery::mock(DivisionLedger::class);
        $info = Mockery::mock(MarkCodeChzService::class);
        $ledger->shouldReceive('validateOperation')->once()->with($operation)->andReturn(new MarkCode);
        $info->shouldReceive('info')->once()->andReturn($this->info());
        $orders->shouldReceive('order')->once()->with($operation->gtin, 2, $operation->requestId())
            ->andReturnUsing(function () use ($operation) {
                $this->assertTrue($operation->fresh()->emission_started);
                throw new MarkingException('timeout');
            });
        $command = new EmitDivisionCodes($orders, $client, $ledger, $this->rules, $info);
        try { $command->execute($operation); $this->fail('timeout expected'); } catch (MarkingException $e) {}
        $client->shouldReceive('get')->once()->with('jobs/' . rawurlencode($operation->requestId()))
            ->andReturn(['status' => 'DONE', 'response' => ['ok' => true, 'orderId' => 'order-1']]);
        $orders->shouldReceive('status')->once()->with('order-1')->andReturn(['status' => 'PENDING']);
        $command->execute($operation->fresh());
        $this->assertSame('order-1', $operation->fresh()->order_id);
    }

    public function testUnknownEmissionDoesNotIssueAgain(): void
    {
        $operation = $this->operation(['emission_started' => true]);
        $orders = Mockery::mock(ChzOrderService::class);
        $orders->shouldNotReceive('order');
        $client = Mockery::mock(ChzClient::class);
        $client->shouldReceive('get')->once()->andReturn(['status' => 'IN_PROGRESS']);
        $command = new EmitDivisionCodes($orders, $client, Mockery::mock(DivisionLedger::class),
            $this->rules, Mockery::mock(MarkCodeChzService::class));
        $this->expectException(MarkingException::class);
        $command->execute($operation);
    }

    public function testReadyCodesHaveStableMappingToQuantities(): void
    {
        $operation = $this->operation(['order_id' => 'o1', 'emission_started' => true]);
        $orders = Mockery::mock(ChzOrderService::class);
        $orders->shouldReceive('status')->once()->andReturn(['status' => 'READY']);
        $orders->shouldReceive('codes')->once()->andReturn([
            ['ki' => '010040000455370821B', 'km' => 'B-full'],
            ['ki' => '010040000455370821A', 'km' => 'A-full'],
        ]);
        (new EmitDivisionCodes($orders, Mockery::mock(ChzClient::class), Mockery::mock(DivisionLedger::class),
            $this->rules, Mockery::mock(MarkCodeChzService::class)))->execute($operation);
        $saved = $operation->fresh();
        $this->assertSame('registering', $saved->stage);
        $this->assertSame([50, 30], array_column($saved->children, 'quantity'));
        $this->assertSame('010040000455370821A', $saved->children[0]['ki']);
    }

    public function testCommittedFirebirdOperationIsRecoveredWithoutRepeatingSplit(): void
    {
        $operation = $this->operation(['stage' => 'registering', 'order_id' => 'o1', 'children' => [['ki' => 'A', 'quantity' => 50]]]);
        $ledger = Mockery::mock(DivisionLedger::class);
        $ledger->shouldReceive('recover')->once()->andReturn(['batch_id' => 75, 'children' => [['ki' => 'A', 'quantity' => 50, 'id' => 101]]]);
        $ledger->shouldNotReceive('register');
        (new RegisterDivisionCodes($ledger, Mockery::mock(ChzOrderService::class), Mockery::mock(MarkCodeChzService::class), $this->rules))->execute($operation);
        $saved = $operation->fresh();
        $this->assertSame('reporting', $saved->stage);
        $this->assertSame(75, $saved->batch_id);
        $this->assertSame(101, $saved->children[0]['id']);
    }

    public function testReportDoneRequiresExactQuantitiesAndAllCodes(): void
    {
        $operation = $this->operation(['stage' => 'confirming', 'batch_id' => 75,
            'children' => [['ki' => 'A', 'quantity' => 50, 'id' => 101], ['ki' => 'B', 'quantity' => 30, 'id' => 102]]]);
        $ledger = Mockery::mock(DivisionLedger::class);
        $ledger->shouldReceive('batch')->once()->andReturn(new ChzBatch(['STATUS' => 'DONE', 'REPORT_ID' => 'r1']));
        $ledger->shouldNotReceive('verifyQuantities');
        $client = Mockery::mock(ChzClient::class);
        $client->shouldReceive('inn')->andReturn('7700000001');
        $client->shouldReceive('post')->once()->andReturn(['ok' => true, 'codes' => [
            ['ki' => $operation->parent_ki, 'known' => true, 'quantity' => 110],
            ['ki' => 'A', 'known' => true, 'quantity' => 50],
            // B отсутствует: не выдаём ложный успех.
        ]]);
        try { (new ObserveDivisionReport($ledger, $client))->execute($operation); $this->fail('expected mismatch'); }
        catch (MarkingException $e) { $this->assertStringContainsString('B', $e->getMessage()); }
        $this->assertSame(42, $operation->fresh()->active_markcode);
        $this->assertSame('confirming', $operation->fresh()->stage);
    }

    public function testSuccessfulReportReleasesParentAndKeepsChildrenForPrinting(): void
    {
        $operation = $this->operation(['stage' => 'confirming', 'children' => [
            ['ki' => 'A', 'quantity' => 50, 'id' => 101], ['ki' => 'B', 'quantity' => 30, 'id' => 102]]]);
        $ledger = Mockery::mock(DivisionLedger::class);
        $ledger->shouldReceive('batch')->once()->andReturn(new ChzBatch(['STATUS' => 'DONE', 'REPORT_ID' => 'r1']));
        $ledger->shouldReceive('verifyQuantities')->once();
        $client = Mockery::mock(ChzClient::class);
        $client->shouldReceive('inn')->andReturn('7700000001');
        $client->shouldReceive('post')->andReturn(['ok' => true, 'codes' => [
            ['ki' => $operation->parent_ki, 'known' => true, 'quantity' => 110],
            ['ki' => 'A', 'known' => true, 'quantity' => 50], ['ki' => 'B', 'known' => true, 'quantity' => 30],
        ]]);
        (new ObserveDivisionReport($ledger, $client))->execute($operation);
        $saved = $operation->fresh();
        $this->assertSame('done', $saved->stage);
        $this->assertNull($saved->active_markcode);
        $this->assertSame([101, 102], array_column($saved->children, 'id'));
    }

    public function testSecondChildFailureRollsBackTheEntireFirebirdTransaction(): void
    {
        $operation = $this->operation(['stage' => 'registering', 'children' => [
            ['ki' => 'A', 'quantity' => 50], ['ki' => 'B', 'quantity' => 30]]]);
        $pdo = Mockery::mock(\PDO::class);
        $pdo->shouldReceive('setAttribute')->once()->with(\PDO::ATTR_AUTOCOMMIT, 0)->ordered();
        $pdo->shouldReceive('setAttribute')->once()->with(\PDO::ATTR_AUTOCOMMIT, 1)->ordered();
        $db = Mockery::mock(\Illuminate\Database\Connection::class);
        $db->shouldReceive('getPdo')->andReturn($pdo);
        $db->shouldReceive('beginTransaction')->once();
        $db->shouldReceive('selectOne')->with('select MARKCODE from MARKCODES where MARKCODE = ? with lock', [42])
            ->once()->andReturn((object)['MARKCODE' => 42]);
        $db->shouldReceive('selectOne')->with('select NEW_MARKCODE from MARKCODE_SPLIT(?, ?, ?, ?)',
            [$operation->parent_ki, 'A', 50, "A\x1d91TEST"])->once()->andReturn((object)['NEW_MARKCODE' => 101]);
        $db->shouldReceive('selectOne')->with('select NEW_MARKCODE from MARKCODE_SPLIT(?, ?, ?, ?)',
            [$operation->parent_ki, 'B', 30, "B\x1d91TEST"])->once()->andThrow(new \RuntimeException('write failed'));
        $db->shouldReceive('rollBack')->once();
        $db->shouldNotReceive('commit');
        \Illuminate\Support\Facades\DB::shouldReceive('connection')->with('firebird')->andReturn($db);
        $ledger = Mockery::mock(DivisionLedger::class, [$this->rules])->makePartial();
        $ledger->shouldReceive('recover')->once()->andReturnNull();
        $ledger->shouldReceive('validateOperation')->once()->with($operation)->andReturn(new MarkCode);
        $this->expectException(\RuntimeException::class);
        $ledger->register($operation, [['ki' => 'A', 'km' => "A\x1d91TEST"], ['ki' => 'B', 'km' => "B\x1d91TEST"]]);
    }

    public function testWorkerPersistsFailedStepWithoutReleasingParent(): void
    {
        $operation = $this->operation(['stage' => 'registering']);
        $outbox = Mockery::mock(ChzOutboxService::class);
        $outbox->shouldReceive('enabled')->once()->andReturnTrue();
        $register = Mockery::mock(RegisterDivisionCodes::class);
        $register->shouldReceive('execute')->once()->andThrow(new MarkingException('Количество изменилось'));
        $service = new DivisionService($this->rules, Mockery::mock(DivisionLedger::class),
            Mockery::mock(MarkCodeChzService::class), $outbox,
            Mockery::mock(EmitDivisionCodes::class), $register, Mockery::mock(ObserveDivisionReport::class));
        $service->advance($operation->id);
        $saved = $operation->fresh();
        $this->assertTrue($saved->paused);
        $this->assertSame('Количество изменилось', $saved->error);
        $this->assertSame('registering', $saved->stage);
        $this->assertSame(42, $saved->active_markcode);
    }

    public function testReadyEmissionRegistersInSamePassAndWaitsForReport(): void
    {
        $op = $this->operation();
        $outbox = Mockery::mock(ChzOutboxService::class);
        $outbox->shouldReceive('enabled')->andReturnTrue();
        $emit = Mockery::mock(EmitDivisionCodes::class);
        $register = Mockery::mock(RegisterDivisionCodes::class);
        $observe = Mockery::mock(ObserveDivisionReport::class);
        foreach ([[$emit, 'registering'], [$register, 'reporting'], [$observe, 'confirming']] as [$step, $next]) {
            $step->shouldReceive('execute')->once()->ordered()->andReturnUsing(function ($op) use ($next) {
                $op->stage = $next;
                $op->save();
            });
        }
        $service = new DivisionService($this->rules, Mockery::mock(DivisionLedger::class),
            Mockery::mock(MarkCodeChzService::class), $outbox, $emit, $register, $observe);
        $service->advance($op->id);
        $this->assertSame('confirming', $op->fresh()->stage);
    }

    public function testOnlyActiveOperationObservesItsBatchConfirmation(): void
    {
        $op = $this->operation(['stage' => 'reporting', 'batch_id' => 24]);
        $service = Mockery::mock(DivisionService::class);
        $advanced = [];
        $service->shouldReceive('advance')->andReturnUsing(function ($id) use (&$advanced) {
            $advanced[] = $id;
        });
        $listener = new ConfirmMarkDivision($service);
        $listener->handle(new DivisionBatchConfirmed(23));
        $listener->handle(new DivisionBatchConfirmed(24));
        $op->update(['paused' => true]);
        $listener->handle(new DivisionBatchConfirmed(24));
        $this->assertSame([$op->id], $advanced);
    }

    public function testOrderLabelsAvailableBeforeRegistrationWithoutRequestingNewCodes(): void
    {
        $op = $this->operation(['stage' => 'registering', 'order_id' => 'issued-order',
            'children' => [['ki' => 'A', 'quantity' => 50], ['ki' => 'B', 'quantity' => 30]]]);
        $orders = Mockery::mock(ChzOrderService::class);
        $orders->shouldReceive('pdfChunk')->once()->with('issued-order', 1, 0)
            ->andReturn(new \GuzzleHttp\Psr7\Response(200, [], '%PDF-test'));
        $this->assertTrue($op->progress()['issued_labels_ready']);
        $response = (new MarkDivisionController($this->service()))->labels(42, $op->id, $orders);
        $this->assertSame('%PDF-test', $response->getContent());
        $this->assertSame('registering', $op->fresh()->stage);
    }

    public function testOrderIdAloneDoesNotAllowPrinting(): void
    {
        $op = $this->operation(['order_id' => 'pending']);
        $orders = Mockery::mock(ChzOrderService::class);
        $orders->shouldNotReceive('pdfChunk');
        $this->assertFalse($op->progress()['issued_labels_ready']);
        $this->expectException(MarkingException::class);
        (new MarkDivisionController($this->service()))->labels(42, $op->id, $orders);
    }

    public function testRejectedReportDoesNotCompleteDivision(): void
    {
        $operation = $this->operation(['stage' => 'reporting']);
        $ledger = Mockery::mock(DivisionLedger::class);
        $ledger->shouldReceive('batch')->once()->andReturn(new ChzBatch(['STATUS' => 'ERROR', 'ERROR_TEXT' => 'отказ ЧЗ']));
        $client = Mockery::mock(ChzClient::class);
        $client->shouldNotReceive('post');
        $this->expectException(MarkingException::class);
        (new ObserveDivisionReport($ledger, $client))->execute($operation);
    }

    public function testQuantityChangedWhileCodesWereEmittedIsRejected(): void
    {
        $this->expectException(MarkingException::class);
        $this->rules->parent(['QUANTITY' => 189], 190);
    }

    private function service(): DivisionService
    {
        return new DivisionService($this->rules, Mockery::mock(DivisionLedger::class),
            Mockery::mock(MarkCodeChzService::class), Mockery::mock(ChzOutboxService::class),
            Mockery::mock(EmitDivisionCodes::class), Mockery::mock(RegisterDivisionCodes::class),
            Mockery::mock(ObserveDivisionReport::class));
    }

    public function testDuplicateStartReturnsSameOperationWithoutExternalCalls(): void
    {
        $operation = $this->operation();
        $this->assertSame($operation->id, $this->service()->start(42, $operation->id, [50, 30], 'user')->id);
        $this->assertSame(1, MarkDivision::count());
    }

    public function testSameRequestWithDifferentQuantitiesIsRejected(): void
    {
        $operation = $this->operation();
        $this->expectException(MarkingException::class);
        $this->service()->start(42, $operation->id, [60, 20], 'user');
    }

    public function testAnotherTabCannotStartSecondActiveOperation(): void
    {
        $this->operation();
        $this->expectException(MarkingException::class);
        $this->service()->start(42, '139d1fa9-c6c3-4343-9278-cdbf52d3713e', [1], 'user');
    }

    public function testBusyOperationDoesNotEnterItsStep(): void
    {
        $operation = $this->operation();
        $this->db->getConnection('mysql')->getPdo()->sqliteCreateFunction('GET_LOCK', fn() => 0);
        $this->expectException(MarkingException::class);
        $this->service()->advance($operation->id);
    }

    public function testResumePreservesRequestAndStage(): void
    {
        $operation = $this->operation(['paused' => true, 'error' => 'timeout', 'emission_started' => true]);
        $resumed = $this->service()->resume(42, $operation->id);
        $this->assertFalse($resumed->paused);
        $this->assertTrue($resumed->emission_started);
        $this->assertSame($operation->requestId(), $resumed->requestId());
    }
}
