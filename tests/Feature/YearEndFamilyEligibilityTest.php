<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\YearEndAdjustmentV2Controller;
use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use Illuminate\Support\Facades\DB;
use Mockery;
use setasign\Fpdi\Tcpdf\Fpdi;
use Tests\TestCase;

class YearEndFamilyEligibilityTest extends TestCase
{
    public function test_insurance_includes_child_claimed_by_other_parent_but_checks_age_and_income(): void
    {
        $connection=Mockery::mock(); $query=Mockery::mock();
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_fuyo')->andReturn($query);
        $query->shouldReceive('whereRaw')->with('LTRIM(RTRIM(staff_id)) = ?',['TEST'])->andReturnSelf();
        $query->shouldReceive('whereYear')->with('registration_date',2026)->andReturnSelf();
        $query->shouldNotReceive('where'); // deduction_target=1で除外してはいけない。
        $child=['fuyo_relationship'=>'子','fuyo_birthday'=>'2019-12-11','fuyo_shunyu'=>0,'deduction_target'=>0];
        $cases=[[$child,true], [array_replace($child,['fuyo_relationship'=>'配偶者']),false],
            [array_replace($child,['fuyo_birthday'=>null]),'error'], [array_replace($child,['fuyo_birthday'=>'2026-02-30']),'error'],
            [array_replace($child,['fuyo_birthday'=>'2027-01-01']),'error'], [array_replace($child,['fuyo_birthday'=>'2003-01-01']),false],
            [array_replace($child,['fuyo_birthday'=>'2003-01-02']),true], [array_replace($child,['fuyo_shunyu'=>3000000]),false],
            [array_replace($child,['fuyo_shunyu'=>null]),'error']];
        foreach($cases as [$row,$expected]) {
            $query->shouldReceive('get')->once()->with(['fuyo_birthday','fuyo_relationship','fuyo_shunyu'])->andReturn(collect([(object)$row]));
            try {
                $actual=(new YearEndCalculationService())->hasDependentUnder23('TEST',2026);
                self::assertNotSame('error',$expected);
                self::assertSame($expected,$actual);
            } catch(\Illuminate\Validation\ValidationException $e) {self::assertSame('error',$expected);}
        }
    }

    public function test_withholding_spouse_requires_election_and_both_income_limits(): void
    {
        DB::shouldReceive('connection')->never();
        $service=new YearEndCalculationService();
        $row=['fuyo_relationship'=>'配偶者','deduction_target'=>1,'fuyo_shunyu'=>0];
        $nen=['shotoku_deduction'=>9000000,'haigu_shotoku'=>950000];
        self::assertTrue($service->isWithholdingSpouse($row,$nen,2026));
        self::assertFalse($service->isWithholdingSpouse(array_replace($row,['deduction_target'=>0]),$nen,2026));
        self::assertFalse($service->isWithholdingSpouse($row,array_replace($nen,['shotoku_deduction'=>9000001]),2026));
        self::assertFalse($service->isWithholdingSpouse($row,array_replace($nen,['haigu_shotoku'=>950001]),2026));
        self::assertTrue($service->isWithholdingSpouse($row,array_replace($nen,['shotoku_deduction'=>9150000,'tyosei_koujyo'=>150000]),2026));
        self::assertFalse($service->isWithholdingSpouse($row,[],2026));
        self::assertFalse($service->isWithholdingSpouse(array_replace($row,['fuyo_shunyu'=>null]),['shotoku_deduction'=>1000000],2026));
    }

    public function test_spouse_panel_omits_ineligible_spouse_but_marital_status_is_preserved(): void
    {
        $insuranceQuery=Mockery::mock();
        $insuranceQuery->shouldReceive('where','whereYear','orderBy')->andReturnSelf();
        $insuranceQuery->shouldReceive('get')->andReturn(collect());
        $connection=Mockery::mock(); $query=Mockery::mock(); $schema=Mockery::mock();
        $connection->shouldReceive('table')->with('dbo.mx_hoken')->andReturn($insuranceQuery);
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_fuyo')->andReturn($query);
        $connection->shouldReceive('getSchemaBuilder')->andReturn($schema);
        $schema->shouldReceive('getColumnListing')->with('dbo.mx_fuyo')->andReturn(['registration_date']);
        $query->shouldReceive('where','whereYear','orderBy')->andReturnSelf();
        $reflection=new \ReflectionClass(YearEndAdjustmentV2Controller::class);
        $controller=$reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('calculationService')->setValue($controller,new YearEndCalculationService());
        foreach([0,1] as $target) {
            $familyRow=(object)['fuyo_name'=>'配偶者テスト','fuyo_name_furi'=>'ハイグウシャ テスト','fuyo_relationship'=>'配偶者','fuyo_birthday'=>'1989-02-16','fuyo_shunyu'=>0,'deduction_target'=>$target];
            $query->shouldReceive('get')->times(3)->andReturn(collect([$familyRow]));
            $pdf=Mockery::mock(new Fpdi('P','mm'))->makePartial(); $pdf->AddPage('L','A4'); $printed=[];
            $pdf->shouldReceive('Text')->andReturnUsing(function(...$args) use (&$printed):void {$printed[]=$args;});
            $reflection->getMethod('writeFuyoPreview')->invoke($controller,$pdf,'TEST',2026,['spouse'=>'1'],2026,['shotoku_deduction'=>1000000,'haigu_shotoku'=>0]);
            self::assertSame($target===1,in_array('配偶者テスト',array_column($printed,2),true));
            self::assertNotEmpty(array_filter($printed,fn($args)=>$args[0]===233.0 && $args[1]===33.0 && $args[2]==='〇'));
            $printed=[];
            $reflection->getMethod('writeKisoPreview')->invoke($controller,$pdf,['shotoku_deduction'=>1000000,'haigu_shotoku'=>0,'haigu_deduction'=>380000],'TEST',2026,[],2026);
            self::assertSame($target===1,in_array('配偶者テスト',array_column($printed,2),true));
            $kana=array_values(array_filter($printed,fn($args)=>$args[1]===53.0));
            self::assertSame($target===1?'ﾊｲｸﾞｳｼｬ ﾃｽﾄ':'',implode('',array_column($kana,2)));
            if($target===1) self::assertEqualsWithDelta(1.2,$kana[1][0]-$kana[0][0],.001);
            if($target===1) self::assertContains('②',array_column(array_filter($printed,fn($args)=>$args[1]===87.0),2));
            self::assertSame('ハイグウシャ テスト',$familyRow->fuyo_name_furi);
            $printed=[];
            $reflection->getMethod('writeGensenHyouPreview')->invoke($controller,$pdf,['staff_id'=>'TEST'],['application_status'=>'draft','tax_amount'=>'甲欄'],2026);
            self::assertSame($target===1,in_array('配偶者テスト',array_column($printed,2),true));
            $gensenKana=array_values(array_filter($printed,fn($args)=>$args[0]>=30.0 && $args[1]===109.0));
            self::assertSame($target===1?'ﾊｲｸﾞｳｼｬ ﾃｽﾄ':'',implode('',array_column($gensenKana,2)));
            self::assertSame('ハイグウシャ テスト',$familyRow->fuyo_name_furi);
        }
    }
}
