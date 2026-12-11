<?php

namespace Tests\Feature;

use App\Services\Admin\V2\Payroll\PayrollV2PersonalSalesService;
use App\Services\Admin\V2\Payroll\PayrollV2SalesImportService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class PersonalSalesRankingTest extends TestCase
{
    public function test_monthly_preserves_clinic_and_visit_totals_and_december_offset(): void
    {
        $connection = Mockery::mock(ConnectionInterface::class);
        $query = Mockery::mock(Builder::class);
        DB::shouldReceive('connection')->once()->with('sqlsrv_dailyreport')->andReturn($connection);
        $connection->shouldReceive('table')->once()->with('dbo.T_患者名日報 as p')->andReturn($query);
        $query->shouldReceive('join')->once()->with('dbo.T_先生別日報 as d', 'p.患者No', '=', 'd.患者No_t')->andReturnSelf();
        $query->shouldReceive('selectRaw')->once()->andReturnSelf();
        $query->shouldReceive('whereRaw')->once()->with('YEAR(p.[日付]) = ?', [2026])->andReturnSelf();
        $query->shouldReceive('whereRaw')->once()->with('MONTH(p.[日付]) = ?', [12])->andReturnSelf();
        $query->shouldReceive('groupByRaw')->once()->andReturnSelf();
        $query->shouldReceive('get')->once()->andReturn(collect([
            (object) ['staff_id' => '001', 'sakura_private' => '1,000', 'sakura_insurance' => 2000, 'hinata_private' => 3000, 'hinata_insurance' => 4000],
            (object) ['staff_id' => '002', 'sakura_insurance_count' => 1],
        ]));
        $visits = Mockery::mock(PayrollV2SalesImportService::class)->makePartial();
        $visits->shouldReceive('totalsByStaff')->once()->with(['001', '002', '003'], 2027, 1)->andReturn([
            ['staff_id' => '001', 'people_count' => 2, 'kitazaike_total' => 5000, 'private_fee_total' => 6000, 'uncollected_total' => -1000],
        ]);
        $result = (new PayrollV2PersonalSalesService($visits))->monthly(2026, 12, [
            ['staff_id' => '001', 'staff_name' => '甲'], ['staff_id' => '002', 'staff_name' => '乙'], ['staff_id' => '003', 'staff_name' => '丙'],
        ]);
        self::assertCount(2, $result['rows']);
        self::assertSame(10000.0, $result['rows'][0]['store_sales_total']);
        self::assertSame(10000.0, $result['rows'][0]['home_visit_sales']);
        self::assertSame(20000.0, $result['rows'][0]['sales_total']);
        self::assertSame(20000.0, $result['totals']['sales_total']);
    }

    public function test_second_half_crosses_year_and_uses_truncated_monthly_amounts_for_totals_and_order(): void
    {
        DB::shouldReceive('connection')->never();
        $service = Mockery::mock(PayrollV2PersonalSalesService::class)->makePartial();
        foreach ([[2026, 10], [2026, 11], [2026, 12], [2027, 1], [2027, 2], [2027, 3]] as $index => [$year, $month]) {
            $service->shouldReceive('monthly')->once()->with($year, $month, [])->andReturn(['rows' => $index === 0 ? [
                ['staff_id' => '001', 'staff_name' => '甲', 'sales_total' => 1001.0],
                ['staff_id' => '002', 'staff_name' => '乙', 'sales_total' => 1002.0],
            ] : ($index === 5 ? [['staff_id' => '003', 'staff_name' => '丙', 'sales_total' => 2000.0]] : [])]);
        }
        $result = $service->halfYear(2026, 'second', []);
        self::assertSame(['2026-10', '2026-11', '2026-12', '2027-01', '2027-02', '2027-03'], array_column($result['months'], 'key'));
        self::assertSame(['003', '001', '002'], array_column($result['rows'], 'staff_id'));
        self::assertSame(2000.0, $result['totals']['2026-10']);
        self::assertEquals(4000, $result['total']);
        $html = view('admin_v2.work.payroll.personal_sales_ranking', ['year' => 2026, 'half' => 'second', 'ranking' => $result])->render();
        self::assertStringContainsString('2026年10月〜2027年3月', $html);
        self::assertStringContainsString('単位：千円', $html);
        self::assertLessThan(strpos($html, '>乙<'), strpos($html, '>甲<'));
    }

    public function test_monthly_remainders_are_not_carried_into_half_year_or_grand_totals(): void
    {
        DB::shouldReceive('connection')->never();
        $service = Mockery::mock(PayrollV2PersonalSalesService::class)->makePartial();
        foreach (range(4, 9) as $month) {
            $service->shouldReceive('monthly')->once()->with(2026, $month, [])->andReturn(['rows' => $month < 6 ? [
                ['staff_id' => '001', 'staff_name' => '甲', 'sales_total' => 1900.0],
                ['staff_id' => '002', 'staff_name' => '乙', 'sales_total' => 1900.0],
            ] : []]);
        }
        $result = $service->halfYear(2026, 'first', []);
        self::assertEquals(2000, $result['rows'][0]['total']);
        self::assertEquals(2000, $result['totals']['2026-04']);
        self::assertEquals(4000, $result['total']);
        foreach ($result['rows'] as $row) self::assertEquals(array_sum($row['months']), $row['total']);
        self::assertEquals(array_sum($result['totals']), $result['total']);
    }

    public function test_first_half_and_empty_data(): void
    {
        DB::shouldReceive('connection')->never();
        $service = Mockery::mock(PayrollV2PersonalSalesService::class)->makePartial();
        foreach (range(4, 9) as $month) {
            $service->shouldReceive('monthly')->once()->with(2026, $month, [])->andReturn(['rows' => []]);
        }
        $result = $service->halfYear(2026, 'first', []);
        self::assertSame(['4月', '5月', '6月', '7月', '8月', '9月'], array_column($result['months'], 'label'));
        self::assertSame([], $result['rows']);
        self::assertEquals(0, $result['total']);
        self::assertStringContainsString('対象期間の売上データがありません。', view('admin_v2.work.payroll.personal_sales_ranking', ['year' => 2026, 'half' => 'first', 'ranking' => $result])->render());
    }

    public function test_ranking_requires_admin_login(): void
    {
        DB::shouldReceive('connection')->never();
        $route = app('router')->getRoutes()->getByName('admin.payroll.personal-sales-ranking');
        self::assertContains('admin.auth', $route->gatherMiddleware());
        $this->get('/admin/payroll/personal-sales-ranking')->assertRedirect('/admin/login');
    }

    public function test_division_is_shown_without_excluding_outsourced_or_part_time_staff(): void
    {
        DB::shouldReceive('connection')->never();
        $staffs = [
            ['staff_id' => '001', 'division' => '正社員'],
            ['staff_id' => '002', 'division' => '業務委託'],
            ['staff_id' => '003', 'division' => 'パート'],
        ];
        $service = Mockery::mock(PayrollV2PersonalSalesService::class)->makePartial();
        foreach (range(4, 9) as $month) {
            $service->shouldReceive('monthly')->once()->with(2026, $month, $staffs)->andReturn(['rows' => $month === 4 ? [
                ['staff_id' => '001', 'staff_name' => '甲', 'sales_total' => 1000],
                ['staff_id' => '002', 'staff_name' => '乙', 'sales_total' => 3000],
                ['staff_id' => '003', 'staff_name' => '丙', 'sales_total' => 2000],
            ] : []]);
        }
        $result = $service->halfYear(2026, 'first', $staffs);
        self::assertSame(['002', '003', '001'], array_column($result['rows'], 'staff_id'));
        self::assertSame(['業務委託', 'パート', '正社員'], array_column($result['rows'], 'division'));
        $html = view('admin_v2.work.payroll.personal_sales_ranking', ['year' => 2026, 'half' => 'first', 'ranking' => $result])->render();
        foreach (['社員', '委託', 'パート'] as $label) self::assertStringContainsString('class="division">'.$label.'</td>', $html);
        self::assertStringContainsString('font-size: 16px', $html);
        self::assertEquals(6000, $result['total']);
    }
}
