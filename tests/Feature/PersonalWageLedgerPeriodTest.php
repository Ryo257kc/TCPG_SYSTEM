<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\PayrollV2Controller;
use App\Services\Admin\V2\Payroll\PayrollV2AllowanceLabelService;
use App\Services\Admin\V2\Payroll\PayrollV2MonthService;
use App\Services\Admin\V2\Payroll\PayrollV2StaffService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class PersonalWageLedgerPeriodTest extends TestCase
{
    private function controller(): PayrollV2Controller
    {
        $reflection=new \ReflectionClass(PayrollV2Controller::class);
        $controller=$reflection->newInstanceWithoutConstructor();
        $allowances=Mockery::mock(PayrollV2AllowanceLabelService::class);
        $allowances->shouldReceive('entries')->once()->andReturn([]);
        $staff=Mockery::mock(PayrollV2StaffService::class);
        $staff->shouldReceive('staffs')->once()->with('')->andReturn([]);
        $reflection->getProperty('allowanceLabelService')->setValue($controller,$allowances);
        $reflection->getProperty('staffService')->setValue($controller,$staff);
        return $controller;
    }

    private function expectQuery(string $start,string $end): void
    {
        $connection=Mockery::mock();$query=Mockery::mock();
        DB::shouldReceive('connection')->once()->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->once()->with('dbo.mx_kyuyo_shou')->andReturn($query);
        $query->shouldReceive('whereRaw')->once()->with('LTRIM(RTRIM(CAST(kyuyo_staff_id as nvarchar(50)))) = ?',['072'])->andReturnSelf();
        $query->shouldReceive('whereIn')->once()->with('bonus',[0,1])->andReturnSelf();
        $query->shouldReceive('where')->once()->with('edit_lock',1)->andReturnSelf();
        $query->shouldReceive('whereNotNull')->once()->with('supply_month')->andReturnSelf();
        $query->shouldReceive('whereRaw')->once()->with('CONVERT(date, [supply_month]) >= ?',[$start])->andReturnSelf();
        if($end!=='')$query->shouldReceive('whereRaw')->once()->with('CONVERT(date, [supply_month]) <= ?',[$end])->andReturnSelf();
        $query->shouldReceive('when')->once()->andReturnUsing(function($condition,$callback)use($query){if($condition)$callback($query);return $query;});
        $query->shouldReceive('orderByRaw','orderBy')->andReturnSelf();
        $query->shouldReceive('get')->once()->andReturn(collect());
    }

    public function test_explicit_period_is_independent_of_payroll_month_and_includes_both_end_dates(): void
    {
        $this->expectQuery('2025-10-15','2026-09-30');
        $data=$this->controller()->personalWageLedger(Request::create('/admin/payroll/personal-wage-ledger','GET',[
            'staff_id'=>'072','payment_date'=>'2026-08-20','date_from'=>'2025-10-15','date_to'=>'2026-09-30',
        ]))->getData();
        self::assertSame('2025/10/15 ～ 2026/09/30',$data['selectedPeriodText']);
        self::assertSame('2025-10-15',$data['selectedStartDate']);
        self::assertSame('2026-09-30',$data['selectedEndDate']);
        $this->view('admin_v2.work.wage_ledger.personal',$data+['errors'=>new \Illuminate\Support\ViewErrorBag()])
            ->assertSee('name="date_from" value="2025-10-15"',false)
            ->assertSee('name="date_to" value="2026-09-30"',false)->assertSee('賞与を表示');
    }

    public function test_existing_link_keeps_month_start_and_no_upper_limit(): void
    {
        $controller=$this->controller();$month=Mockery::mock(PayrollV2MonthService::class);
        $month->shouldReceive('availablePaymentDates')->once()->with(false)->andReturn(['2026-08-20']);
        $month->shouldReceive('normalizePaymentDate')->once()->with('2026-08-20',['2026-08-20'])->andReturn('2026-08-20');
        (new \ReflectionClass($controller))->getProperty('monthService')->setValue($controller,$month);
        $this->expectQuery('2026-08-01','');
        $data=$controller->personalWageLedger(Request::create('/','GET',['staff_id'=>'072','payment_date'=>'2026-08-20']))->getData();
        self::assertSame('2026/08/01 以降',$data['selectedPeriodText']);
    }

    public function test_invalid_or_reversed_period_stops_before_database_access(): void
    {
        DB::shouldReceive('connection')->never();
        $controller=(new \ReflectionClass(PayrollV2Controller::class))->newInstanceWithoutConstructor();
        foreach([
            ['date_from'=>'2026-02-30'],['date_from'=>''],
            ['date_from'=>'2026-11-01','date_to'=>'2026-10-31'],
        ] as $query){
            try{$controller->personalWageLedger(Request::create('/','GET',$query));self::fail('Invalid period must fail.');}
            catch(ValidationException $e){self::assertNotEmpty($e->errors());}
        }
    }
}
