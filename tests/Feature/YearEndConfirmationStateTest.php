<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\YearEndAdjustmentV2Controller;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class YearEndConfirmationStateTest extends TestCase
{
    private function controller(): YearEndAdjustmentV2Controller
    {
        return (new \ReflectionClass(YearEndAdjustmentV2Controller::class))->newInstanceWithoutConstructor();
    }

    private function database(string $status, int $lock): array
    {
        $connection = Mockery::mock(ConnectionInterface::class);
        $query = Mockery::mock(Builder::class);
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_nen_tyo')->andReturn($query);
        $query->shouldReceive('where')->with('nen_tyo_no', 1)->andReturnSelf();
        $query->shouldReceive('first')->andReturn((object) [
            'nen_tyo_no' => 1, 'staff_id' => 'TEST', 'year_end' => '2026-12-31',
            'application_status' => $status, 'edit_lock' => $lock,
        ]);
        return [$connection, $query];
    }

    private function expectInsuranceFlags($connection, int $value): void
    {
        $query = Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->once()->with('dbo.mx_hoken')->andReturn($query);
        $query->shouldReceive('where')->once()->with('insurance_staff_no', 'TEST')->andReturnSelf();
        $query->shouldReceive('whereYear')->once()->with('insurance_year', 2026)->andReturnSelf();
        $query->shouldReceive('update')->once()->with(['checked_flag' => $value])->andReturn(1);
    }

    public function test_content_confirmation_does_not_lock_calculations(): void
    {
        [$connection, $query] = $this->database('submitted', 0);
        $connection->shouldReceive('transaction')->once()->andReturnUsing(fn($callback) => $callback());
        $this->expectInsuranceFlags($connection, 1);
        $query->shouldReceive('update')->once()->with(Mockery::on(fn($values) => $values['application_status'] === 'confirmed' && isset($values['confirmed_at']) && !array_key_exists('edit_lock', $values)))->andReturn(1);
        $this->controller()->confirmApplication(1);
    }

    public function test_finalizing_changes_only_calculation_lock(): void
    {
        [, $query] = $this->database('confirmed', 0);
        $query->shouldReceive('update')->once()->with(['edit_lock' => 1])->andReturn(1);
        self::assertSame(1, $this->controller()->toggleNenTyoLock(1)->getData(true)['edit_lock']);
    }

    public function test_unlock_preserves_confirmation_including_legacy_locked_rows(): void
    {
        [, $query] = $this->database('', 1);
        $query->shouldReceive('update')->once()->with(['edit_lock' => 0, 'application_status' => 'confirmed'])->andReturn(1);
        self::assertSame(0, $this->controller()->toggleNenTyoLock(1)->getData(true)['edit_lock']);
    }

    public function test_cannot_finalize_before_content_confirmation(): void
    {
        [, $query] = $this->database('submitted', 0);
        $query->shouldNotReceive('update');
        self::assertSame(422, $this->controller()->toggleNenTyoLock(1)->status());
    }

    public function test_unconfirm_returns_to_submitted_and_resets_only_content_flags(): void
    {
        [$connection, $query] = $this->database('confirmed', 0);
        $connection->shouldReceive('transaction')->once()->andReturnUsing(fn($callback) => $callback());
        $this->expectInsuranceFlags($connection, 0);
        $query->shouldReceive('update')->once()->with(['application_status' => 'submitted', 'confirmed_at' => null])->andReturn(1);
        $this->controller()->unconfirmApplication(1);
    }

    public static function lockedStates(): array { return [['confirmed', 0], ['confirmed', 1], ['', 1]]; }

    public static function lockedContentActions(): array
    {
        $cases = [];
        foreach (self::lockedStates() as [$status, $lock]) {
            foreach (['createHoken', 'updateHoken', 'deleteHoken', 'updateFuyoRow', 'updateHousingLoanNenTyo', 'updatePreviousJobNenTyo', 'updatePersonalInfoStaging'] as $action) {
                $cases[] = [$status, $lock, $action];
            }
        }
        return $cases;
    }

    #[DataProvider('lockedContentActions')]
    public function test_direct_content_edits_are_blocked_before_any_write(string $status, int $lock, string $action): void
    {
        [, $query] = $this->database($status, $lock);
        $query->shouldNotReceive('update');
        try {
            $args = [Request::create('/', 'POST', ['declared_amount' => 123]), 1];
            if (in_array($action, ['updateHoken', 'deleteHoken', 'updateFuyoRow'], true)) $args[] = 20;
            $this->controller()->{$action}(...$args);
            self::fail('Confirmed contents must be locked.');
        } catch (HttpException $e) { self::assertSame(409, $e->getStatusCode()); }
    }

    public function test_finalized_content_cannot_be_unconfirmed(): void
    {
        [, $query] = $this->database('confirmed', 1);
        $query->shouldNotReceive('update');
        try {
            $this->controller()->unconfirmApplication(1);
            self::fail('Unlock calculation first.');
        } catch (HttpException $e) { self::assertSame(409, $e->getStatusCode()); }
    }

    public function test_status_separates_content_confirmation_and_calculation_lock(): void
    {
        $controller = $this->controller();
        $method = new \ReflectionMethod($controller, 'resolveApplicationStatus');
        self::assertSame('confirmed', $method->invoke($controller, (object) ['application_status' => 'confirmed', 'edit_lock' => 0]));
        self::assertSame('finalized', $method->invoke($controller, (object) ['application_status' => 'confirmed', 'edit_lock' => 1]));
        self::assertSame('finalized', $method->invoke($controller, (object) ['application_status' => null, 'edit_lock' => 1]));
    }

    public function test_confirmed_application_can_be_recalculated_but_finalized_cannot(): void
    {
        [, $query] = $this->database('confirmed', 0);
        $controller = $this->controller();
        $calculation = Mockery::mock(\App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService::class);
        $calculation->shouldReceive('calculateYearEndPayload')->once()->with(Mockery::type('object'), 'TEST', 2026)->andReturn(['year_tax' => 123]);
        (new \ReflectionProperty($controller, 'calculationService'))->setValue($controller, $calculation);
        $query->shouldReceive('update')->once()->with(['year_tax' => 123])->andReturn(1);
        $controller->calculateSingle(Request::create('/'), 1);
    }

    public function test_finalized_application_cannot_be_recalculated(): void
    {
        [, $query] = $this->database('confirmed', 1);
        $query->shouldNotReceive('update');
        $response = $this->controller()->calculateSingle(Request::create('/'), 1);
        self::assertStringContainsString('/year-end-adjustments/1', $response->getTargetUrl());
    }

    public function test_list_status_change_cannot_bypass_confirmation_lock(): void
    {
        [, $query] = $this->database('confirmed', 0);
        $query->shouldReceive('whereYear')->with('year_end', 2026)->andReturnSelf();
        $query->shouldNotReceive('update');
        $this->controller()->updateStatus(Request::create('/', 'POST', ['application_id' => 1, 'target_year' => 2026, 'status' => 'submitted']));
    }
}
