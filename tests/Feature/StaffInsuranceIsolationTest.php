<?php

namespace Tests\Feature;

use App\Services\Admin\V2\Master\StaffV2Service;
use App\Services\Admin\V2\Payroll\PayrollV2BonusSocialInsuranceService;
use App\Services\Admin\V2\Payroll\PayrollV2ShahoService;
use App\Services\Admin\V2\Payroll\PayrollV2SocialInsuranceAmountService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class StaffInsuranceIsolationTest extends TestCase
{
    public function test_grade_history_edit_and_delete_are_scoped_to_history_number_and_staff(): void
    {
        $connection = Mockery::mock();
        $schema = Mockery::mock();
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('getSchemaBuilder')->andReturn($schema);
        $schema->shouldReceive('hasColumn')->andReturn(true);
        $rows = [
            ['staff_shou_no' => '10', 'staff_id' => 'TEST', 'kenpo_toukyu' => 15],
            ['staff_shou_no' => '11', 'staff_id' => 'TEST', 'kenpo_toukyu' => 16],
            ['staff_shou_no' => '12', 'staff_id' => 'OTHER', 'kenpo_toukyu' => 17],
        ];
        $connection->shouldReceive('table')->with('dbo.mx_staff_shou')->andReturnUsing(function () use (&$rows) {
            $query = Mockery::mock(\Illuminate\Database\Query\Builder::class);
            $conditions = [];
            $query->shouldReceive('where')->andReturnUsing(function ($column, $value) use (&$conditions, $query) {
                $conditions[$column] = $value;
                return $query;
            });
            $matches = function ($row) use (&$conditions) {
                self::assertArrayHasKey('staff_shou_no', $conditions);
                self::assertArrayHasKey('staff_id', $conditions);
                return $row['staff_shou_no'] === $conditions['staff_shou_no'] && $row['staff_id'] === $conditions['staff_id'];
            };
            $query->shouldReceive('update')->andReturnUsing(function ($payload) use (&$rows, $matches) {
                foreach ($rows as &$row) if ($matches($row)) $row = array_replace($row, $payload);
                return 1;
            });
            $query->shouldReceive('delete')->andReturnUsing(function () use (&$rows, $matches) {
                $rows = array_values(array_filter($rows, fn ($row) => !$matches($row)));
                return 1;
            });
            return $query;
        });
        $service = app(StaffV2Service::class);
        $service->updateShaho(['staff_id' => 'TEST', 'staff_shou_id' => '11', 'kenpo_toukyu' => '20']);
        self::assertSame(15, $rows[0]['kenpo_toukyu']);
        self::assertEquals(20, $rows[1]['kenpo_toukyu']);
        self::assertSame(17, $rows[2]['kenpo_toukyu']);
        $service->deleteShaho(['staff_id' => 'TEST', 'staff_shou_id' => '12']);
        self::assertCount(3, $rows);
        $service->deleteShaho(['staff_id' => 'TEST', 'staff_shou_id' => '11']);
        self::assertSame(['10', '12'], array_column($rows, 'staff_shou_no'));
    }

    public function test_grade_history_without_identifier_is_rejected_before_database_access(): void
    {
        DB::shouldReceive('connection')->never();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(StaffV2Service::class)->deleteShaho(['staff_id' => 'TEST']);
    }

    private function masterConnection(string $table, callable $assertPayload): object
    {
        $connection=Mockery::mock();$query=Mockery::mock();$schema=Mockery::mock();
        DB::shouldReceive('connection')->andReturn($connection);
        $connection->shouldReceive('getSchemaBuilder')->andReturn($schema);
        $schema->shouldReceive('hasColumn')->andReturn(true);
        $connection->shouldReceive('table')->with($table)->andReturn($query);
        $query->shouldReceive('whereRaw','where')->andReturnSelf();
        $query->shouldReceive('update')->once()->andReturnUsing(function($payload)use($assertPayload){$assertPayload($payload);return 1;});
        return $connection;
    }

    public function test_basic_address_save_does_not_include_any_insurance_column(): void
    {
        $this->masterConnection('dbo.mx_staffs',function($payload){
            self::assertSame('住所訂正',$payload['address']);
            foreach(['syaho','koyou','syaho_date','koyou_date','syaho_num','koyou_num','syaho_seiri_num','kiso_nenkin_num'] as $key) self::assertArrayNotHasKey($key,$payload);
            self::assertSame(1,$payload['yukyu']);
        });
        app(StaffV2Service::class)->update(['staff_id'=>'TEST','address'=>'住所訂正','yukyu'=>'1','syaho'=>'0','koyou'=>'0']);
    }

    public function test_insurance_tab_can_explicitly_set_enrollment_without_touching_address_or_permissions(): void
    {
        $this->masterConnection('dbo.mx_staffs',function($payload){
            self::assertSame(1,$payload['syaho']);self::assertSame(0,$payload['koyou']);
            foreach(['address','staff_name','is_admin','spouse'] as $key) self::assertArrayNotHasKey($key,$payload);
        });
        app(StaffV2Service::class)->updateInsurance(['staff_id'=>'TEST','syaho'=>'1','address'=>'保存対象外']);
    }

    public function test_family_address_save_updates_only_family_table(): void
    {
        $this->masterConnection('dbo.mx_fuyo',function($payload){
            self::assertSame('扶養家族の住所',$payload['fuyo_address']);
            foreach(['syaho','koyou','address','is_admin'] as $key) self::assertArrayNotHasKey($key,$payload);
        });
        app(StaffV2Service::class)->updateFuyo(['fuyo_no'=>'9','staff_id'=>'TEST','fuyo_address'=>'扶養家族の住所','deduction_target'=>'1']);
    }

    public function test_uninsured_payroll_does_not_use_still_registered_grades_and_insured_amounts_are_unchanged(): void
    {
        DB::shouldReceive('connection')->never();
        $service=new PayrollV2SocialInsuranceAmountService();
        $grade=['kenpo_monthly_amo'=>240000,'kounen_monthly_amo'=>240000,'kenpo_rate'=>10.12,'kaigo_rate'=>11.76,'kounen_rate'=>18.3,'jidou_rate'=>.36,'kodomo_shien'=>.23];
        $birthday=new \DateTimeImmutable('1980-01-01');
        $normal=$service->payrollSummary($grade,$birthday,2026,11);
        self::assertGreaterThan(0,$normal['kenpo']);self::assertGreaterThan(0,$normal['kounen']);
        self::assertSame($normal,$service->payrollSummary($grade,$birthday,2026,11,true));
        self::assertSame(['kenpo'=>0,'kaigo'=>0,'kounen'=>0,'jidou_office'=>0,'child_support_funds'=>0],$service->payrollSummary($grade,$birthday,2026,11,false));
    }

    public function test_uninsured_bonus_clears_premiums_without_changing_bonus_amount(): void
    {
        $connection=Mockery::mock();$query=Mockery::mock();
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_kyuyo_shou')->andReturn($query);
        $query->shouldReceive('where','whereRaw','orderByDesc')->andReturnSelf();
        $query->shouldReceive('first')->once()->andReturn((object)['kyuyo_sho_no'=>1,'bonus_amo'=>300000,'section'=>'TEST','edit_lock'=>0]);
        $query->shouldReceive('update')->once()->with(['kenpo'=>0,'kaigo'=>0,'kounen'=>0,'jidou_office'=>0,'child_support_funds'=>0])->andReturn(1);
        $insurance=Mockery::mock(PayrollV2SocialInsuranceAmountService::class)->makePartial();
        $insurance->shouldReceive('isEnrolled')->once()->with('TEST')->andReturn(false);
        $this->app->instance(PayrollV2SocialInsuranceAmountService::class,$insurance);
        $grades=Mockery::mock(PayrollV2ShahoService::class);$grades->shouldNotReceive('map');
        self::assertSame(1,(new PayrollV2BonusSocialInsuranceService($grades))->recalculate('TEST','2026-12-10'));
    }

    public function test_enrollment_uses_staff_flag_and_missing_staff_is_an_error(): void
    {
        $connection=Mockery::mock();$query=Mockery::mock();
        DB::shouldReceive('connection')->with('sqlsrv')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_staffs')->andReturn($query);
        $query->shouldReceive('whereRaw')->with('LTRIM(RTRIM(staff_id)) = ?',['TEST'])->andReturnSelf();
        $query->shouldReceive('first')->with(['syaho'])->times(3)->andReturn((object)['syaho'=>1],(object)['syaho'=>0],null);
        $service=new PayrollV2SocialInsuranceAmountService();
        self::assertTrue($service->isEnrolled('TEST'));
        self::assertFalse($service->isEnrolled('TEST'));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->isEnrolled('TEST');
    }

    public function test_finalized_bonus_is_not_updated_or_reinterpreted_using_current_enrollment(): void
    {
        $connection=Mockery::mock();$query=Mockery::mock();
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_kyuyo_shou')->andReturn($query);
        $query->shouldReceive('where','whereRaw','orderByDesc')->andReturnSelf();
        $query->shouldReceive('first')->once()->andReturn((object)['kyuyo_sho_no'=>1,'edit_lock'=>1]);
        $query->shouldNotReceive('update');
        $grades=Mockery::mock(PayrollV2ShahoService::class);$grades->shouldNotReceive('map');
        self::assertSame(0,(new PayrollV2BonusSocialInsuranceService($grades))->recalculate('TEST','2026-12-10'));
    }
}
