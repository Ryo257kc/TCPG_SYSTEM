<?php

namespace Tests\Unit;

use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class YearEndIncomeAdjustmentTest extends TestCase
{
    public function test_threshold_cap_and_birth_date_boundaries_without_database(): void
    {
        DB::shouldReceive('connection')->never();
        $service = new YearEndCalculationService();
        $child = ['fuyo_relationship'=>'子','fuyo_birthday'=>'2005-11-15','fuyo_shunyu'=>0,'deduction_target'=>0];
        foreach ([8500000=>0,8500001=>1,8970000=>47000,10000000=>150000,12000000=>150000] as $salary=>$expected) {
            self::assertSame($expected,$service->incomeAdjustment($salary,(object)[],[$child],2026)['amount']);
        }
        foreach (['2003-01-01'=>0,'2003-01-02'=>150000,''=>0,'2026-02-30'=>0,'2027-01-01'=>0] as $birthday=>$expected) {
            $child['fuyo_birthday']=$birthday;
            self::assertSame($expected,$service->incomeAdjustment(12000000,(object)[],[$child],2026)['amount']);
        }
    }

    public function test_income_limit_missing_income_and_special_disability_reasons(): void
    {
        DB::shouldReceive('connection')->never();
        $service=new YearEndCalculationService();
        self::assertSame('本人が特別障害者',$service->incomeAdjustment(12000000,(object)['hon_shougai_toku'=>1],[],2026)['reason']);
        foreach (['妻'=>'同一生計配偶者が特別障害者','父'=>'扶養親族が特別障害者'] as $relationship=>$reason) {
            self::assertSame($reason,$service->incomeAdjustment(12000000,(object)['haigu_shotoku'=>620000],[['fuyo_relationship'=>$relationship,'failure_judgment'=>'A1','fuyo_shunyu'=>0]],2026)['reason']);
        }
        foreach ([null,3000000] as $income) {
            self::assertSame(0,$service->incomeAdjustment(12000000,(object)[],[['fuyo_relationship'=>'子','fuyo_birthday'=>'2010-09-17','fuyo_shunyu'=>$income]],2026)['amount']);
        }
    }

    public function test_recalculation_payload_includes_adjustment_and_uses_adjusted_income_for_brackets(): void
    {
        $connection=Mockery::mock();
        DB::shouldReceive('connection')->andReturn($connection);
        $payroll=Mockery::mock(); $family=Mockery::mock(); $staff=Mockery::mock();
        $connection->shouldReceive('table')->with('dbo.mx_kyuyo_shou')->andReturn($payroll);
        $connection->shouldReceive('table')->with('dbo.mx_fuyo')->andReturn($family);
        $connection->shouldReceive('table')->with('dbo.mx_staffs')->andReturn($staff);
        foreach ([$payroll,$family] as $query) $query->shouldReceive('whereRaw','whereYear')->andReturnSelf();
        $staff->shouldReceive('whereRaw')->andReturnSelf(); $staff->shouldReceive('value')->andReturn(null);
        $payroll->shouldReceive('get')->andReturn(collect([(object)['bonus'=>0,'taxation_sum'=>12000000,'income_tax'=>0,'syaho_sum'=>0]]));
        $family->shouldReceive('get')->andReturn(collect([(object)['fuyo_relationship'=>'子','fuyo_birthday'=>'2005-11-15','fuyo_shunyu'=>0,'deduction_target'=>1]]));
        $service=new YearEndCalculationService();
        $result=$service->calculateYearEndPayload((object)['tax_amount'=>'甲欄','fuyo_deduction_report'=>1],'TEST',2026);
        self::assertSame(150000,$result['tyosei_koujyo']);
        self::assertSame('扶養親族が23歳未満',$result['tyosei_koujyo_select']);
        self::assertSame('950万円超1000万円以下',$result['kiso_bunrui']);
        self::assertSame((int) floor(($result['shotoku_deduction']-150000-$result['shotoku_deduction_sum'])/1000)*1000,$result['sa_kazei_shotoku']);
        $result=$service->calculateYearEndPayload((object)['tax_amount'=>'乙欄','fuyo_deduction_report'=>1],'TEST',2026);
        self::assertSame(0,$result['tyosei_koujyo']);
        self::assertNull($result['tyosei_koujyo_select']);
        $result=$service->calculateYearEndPayload((object)['tax_amount'=>'甲欄','fuyo_deduction_report'=>1,'tyosei_koujyo'=>12345],'TEST',2025);
        self::assertArrayNotHasKey('tyosei_koujyo',$result);
    }
}
