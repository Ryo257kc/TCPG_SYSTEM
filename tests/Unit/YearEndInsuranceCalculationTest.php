<?php

namespace Tests\Unit;

use App\Services\Admin\V2\YearEndAdjustment\YearEndInsuranceCalculationService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class YearEndInsuranceCalculationTest extends TestCase
{
    public function test_standard_and_old_formula_boundaries_and_rounding(): void
    {
        $service = new YearEndInsuranceCalculationService();
        foreach ([0=>0,20000=>20000,20001=>20001,40000=>30000,40001=>30001,80000=>40000,80001=>40000] as $amount=>$expected) self::assertEquals($expected,$service->newLife($amount));
        foreach ([0=>0,25000=>25000,25001=>25001,50000=>37500,50001=>37501,100000=>50000,100001=>50000] as $amount=>$expected) self::assertEquals($expected,$service->oldLife($amount));
        foreach ([0=>0,30000=>30000,30001=>30001,60000=>45000,60001=>45001,120000=>60000,120001=>60000] as $amount=>$expected) self::assertEquals($expected,$service->newLifeUnder23($amount));
    }

    public function test_1337_fixture_matches_official_form_calculation_without_writes(): void
    {
        $rows = [
            ['category'=>'一般保険','applied_system'=>'旧制度','declared_amount'=>62820],
            ['category'=>'一般保険','applied_system'=>'新制度','declared_amount'=>12792],
            ['category'=>'一般保険','applied_system'=>'新制度','declared_amount'=>129648],
            ['category'=>'介護保険','declared_amount'=>20376],
            ['category'=>'地震保険','declared_amount'=>2970],
            ['category'=>'社会保険','insurance_type'=>'国民年金','declared_amount'=>218200],
        ];
        $service=new YearEndInsuranceCalculationService();
        $result=$service->calculate($rows,2026,false);
        self::assertEquals(142440,$result['detail']['shin_seimei_fee']);
        self::assertEquals(62820,$result['detail']['kyu_seimei_fee']);
        self::assertEquals(218200,$result['detail']['koku_nenkin_fee']);
        self::assertEquals(['seimei_fee_kou'=>60893,'jishun_fee_kou'=>2970,'shin_syaho_fee_kou'=>218200,'shun_kigyou_fee_kou'=>0],$result['deductions']);
        self::assertEquals(80188,$service->calculate($rows,2026,true)['deductions']['seimei_fee_kou']);
        self::assertEquals(60893,$service->calculate($rows,2025,true)['deductions']['seimei_fee_kou']);
    }

    public function test_life_cap_old_contract_advantage_and_earthquake_caps(): void
    {
        $service=new YearEndInsuranceCalculationService();
        $rows=[];
        foreach ([['一般保険','新制度'],['一般保険','旧制度'],['介護保険',''],['年金保険','新制度'],['年金保険','旧制度'],['地震保険',''],['旧長期損害','']] as [$category,$system]) $rows[]=['category'=>$category,'applied_system'=>$system,'declared_amount'=>200000];
        $result=$service->calculate($rows,2026,true);
        self::assertEquals(120000,$result['deductions']['seimei_fee_kou']);
        self::assertEquals(50000,$result['deductions']['jishun_fee_kou']);
        $oldOnly=$service->calculate([['category'=>'一般保険','applied_system'=>'旧制度','declared_amount'=>200000]],2026,false);
        self::assertEquals(50000,$oldOnly['deductions']['seimei_fee_kou']);
        foreach([10000=>10000,10001=>10001,20000=>15000,20001=>15000] as $amount=>$expected) self::assertEquals($expected,$service->calculate([['category'=>'旧長期損害','declared_amount'=>$amount]],2026,false)['deductions']['jishun_fee_kou']);
    }

    public function test_small_business_categories_are_not_misclassified_as_personal_pension(): void
    {
        $service=new YearEndInsuranceCalculationService();
        $rows=[];
        foreach(['小規模企業共済（機構）','企業型年金（DC）','個人型年金（iDeCo）','心身障害者扶養共済'] as $category) $rows[]=['category'=>$category,'declared_amount'=>10000];
        $result=$service->calculate($rows,2026,false);
        self::assertEquals(40000,$result['deductions']['shun_kigyou_fee_kou']);
        self::assertEquals(0,$result['detail']['shin_nenkin_fee']);
        self::assertEquals(0,$result['deductions']['seimei_fee_kou']);
    }

    public function test_ambiguous_system_unknown_category_and_invalid_amount_are_rejected(): void
    {
        $service=new YearEndInsuranceCalculationService();
        foreach ([['category'=>'一般保険','declared_amount'=>100],['category'=>'不明','declared_amount'=>100],['category'=>'社会保険','declared_amount'=>-1]] as $row) {
            try {$service->calculate([$row],2026,false);self::fail('不正な明細を計算してはいけません');}
            catch(ValidationException $e){self::assertNotEmpty($e->errors());}
        }
    }
}
