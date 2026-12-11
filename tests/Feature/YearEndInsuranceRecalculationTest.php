<?php

namespace Tests\Feature;

use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use App\Services\Admin\V2\YearEndAdjustment\YearEndInsuranceCalculationService;
use App\Services\Admin\V2\YearEndAdjustment\YearEndRecalculationService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class YearEndInsuranceRecalculationTest extends TestCase
{
    private function flow(int $year=2026,int $lock=0,array $existing=[],array $spouses=[]): array
    {
        $connection=Mockery::mock(ConnectionInterface::class);
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('transaction')->once()->with(Mockery::type('callable'),3)->andReturnUsing(fn($callback)=>$callback());
        $nen=Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->with('dbo.mx_nen_tyo')->andReturn($nen);
        $nen->shouldReceive('where')->with('nen_tyo_no',1)->andReturnSelf();
        $nen->shouldReceive('lockForUpdate')->once()->andReturnSelf();
        $nen->shouldReceive('first')->once()->andReturn((object)['staff_id'=>'TEST','year_end'=>$year.'-12-31','edit_lock'=>$lock,'seimei_fee_kou'=>999]);
        $calculation=Mockery::mock(YearEndCalculationService::class);
        if ($lock===1) {
            $nen->shouldNotReceive('update');
            $calculation->shouldNotReceive('calculateYearEndPayload');
            return [new YearEndRecalculationService($calculation,new YearEndInsuranceCalculationService()),$nen,null];
        }
        if($year>=2026){
            $family=Mockery::mock(Builder::class);
            $connection->shouldReceive('table')->with('dbo.mx_fuyo')->andReturn($family);
            $family->shouldReceive('whereRaw','whereYear','whereIn','lockForUpdate')->andReturnSelf();
            $family->shouldReceive('get')->once()->andReturn(collect($spouses));
            if (count($spouses) === 1 && (string) $spouses[0]->deduction_target === '1') {
                $calculation->shouldReceive('salaryIncomeAfterDeduction')->once()->with((float)$spouses[0]->fuyo_shunyu,$year)->andReturn(0);
            }
            $hoken=Mockery::mock(Builder::class);
            $connection->shouldReceive('table')->with('dbo.mx_hoken')->andReturn($hoken);
            $hoken->shouldReceive('whereRaw')->with('LTRIM(RTRIM(insurance_staff_no)) = ?',['TEST'])->andReturnSelf();
            $hoken->shouldReceive('whereYear')->with('insurance_year',$year)->andReturnSelf();
            $hoken->shouldReceive('lockForUpdate')->once()->andReturnSelf();
            $hoken->shouldReceive('get')->once()->andReturn(collect([(object)['category'=>'一般保険','applied_system'=>'新制度','declared_amount'=>80000]]));
            $calculation->shouldReceive('hasDependentUnder23')->once()->with('TEST',$year)->andReturnFalse();
            $detail=Mockery::mock(Builder::class);
            $connection->shouldReceive('table')->with('dbo.mx_deduction_shou')->andReturn($detail);
            $detail->shouldReceive('where')->with('nen_tyo_no',1)->andReturnSelf();
            $detail->shouldReceive('lockForUpdate')->once()->andReturnSelf();
            $detail->shouldReceive('get')->once()->andReturn(collect($existing));
        } else {$detail=null;}
        $calculation->shouldReceive('calculateYearEndPayload')->once()->with(Mockery::on(fn($row)=>$row->seimei_fee_kou===($year>=2026?40000.0:999) && ($spouses===[] || $row->haigu_shotoku===0)),'TEST',$year)->andReturn(['nentyo_nen_tax'=>123]);
        return [new YearEndRecalculationService($calculation,new YearEndInsuranceCalculationService()),$nen,$detail];
    }

    public function test_new_insurance_details_and_deductions_are_saved_and_fed_into_year_end_tax(): void
    {
        [$service,$nen,$detail]=$this->flow();
        $detail->shouldReceive('insert')->once()->with(Mockery::on(fn($data)=>$data['nen_tyo_no']===1 && $data['shin_seimei_fee']===80000.0 && !array_key_exists('jyu_toku_deduction',$data)))->andReturnTrue();
        $nen->shouldReceive('update')->once()->with(['nentyo_nen_tax'=>123,'seimei_fee_kou'=>40000.0,'jishun_fee_kou'=>0.0,'shin_syaho_fee_kou'=>0.0,'shun_kigyou_fee_kou'=>0.0])->andReturn(1);
        self::assertTrue($service->recalculate(1));
    }

    public function test_existing_detail_is_updated_without_inserting_or_overwriting_housing_columns(): void
    {
        [$service,$nen,$detail]=$this->flow(2026,0,[(object)['deduction_shou_no'=>10,'jyu_toku_deduction'=>12345]]);
        $detail->shouldReceive('where')->once()->with('deduction_shou_no',10)->andReturnSelf();
        $detail->shouldReceive('update')->once()->with(Mockery::on(fn($data)=>$data['shin_seimei_fee']===80000.0 && !array_key_exists('jyu_toku_deduction',$data)))->andReturn(1);
        $detail->shouldNotReceive('insert');
        $nen->shouldReceive('update')->once()->andReturn(1);
        self::assertTrue($service->recalculate(1));
    }

    public function test_finalized_application_does_not_calculate_or_write(): void
    {
        [$service]=$this->flow(2026,1);
        self::assertFalse($service->recalculate(1));
    }

    public function test_spouse_salary_income_is_computed_and_saved_even_when_annual_income_was_missing(): void
    {
        [$service,$nen,$detail]=$this->flow(2026,0,[],[(object)['fuyo_shunyu'=>0,'deduction_target'=>1]]);
        $detail->shouldReceive('insert')->once()->andReturnTrue();
        $nen->shouldReceive('update')->once()->with(Mockery::on(fn($data)=>$data['haigu_shotoku']===0))->andReturn(1);
        self::assertTrue($service->recalculate(1));
    }

    public function test_access_year_insurance_values_are_preserved(): void
    {
        [$service,$nen]=$this->flow(2025);
        $nen->shouldReceive('update')->once()->with(['nentyo_nen_tax'=>123])->andReturn(1);
        self::assertTrue($service->recalculate(1));
    }

    public function test_missing_spouse_salary_stops_before_any_write_or_income_conversion(): void
    {
        $connection=Mockery::mock(ConnectionInterface::class);
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('transaction')->once()->andReturnUsing(fn($callback)=>$callback());
        $nen=Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->with('dbo.mx_nen_tyo')->andReturn($nen);
        $nen->shouldReceive('where','lockForUpdate')->andReturnSelf();
        $nen->shouldReceive('first')->once()->andReturn((object)['staff_id'=>'TEST','year_end'=>'2026-12-31','edit_lock'=>0]);
        $nen->shouldNotReceive('update');
        $family=Mockery::mock(Builder::class);
        $connection->shouldReceive('table')->with('dbo.mx_fuyo')->andReturn($family);
        $family->shouldReceive('whereRaw','whereYear','whereIn','lockForUpdate')->andReturnSelf();
        $family->shouldReceive('get')->once()->andReturn(collect([(object)['deduction_target'=>1,'fuyo_shunyu'=>null]]));
        $calculation=Mockery::mock(YearEndCalculationService::class);
        $calculation->shouldNotReceive('salaryIncomeAfterDeduction','calculateYearEndPayload');
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new YearEndRecalculationService($calculation,new YearEndInsuranceCalculationService()))->recalculate(1);
    }

    public function test_missing_birth_date_is_not_treated_as_a_child_under23(): void
    {
        $connection=Mockery::mock(ConnectionInterface::class);$query=Mockery::mock(Builder::class);
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($connection);
        $connection->shouldReceive('table')->with('dbo.mx_fuyo')->andReturn($query);
        $query->shouldReceive('whereRaw','whereYear','where')->andReturnSelf();
        $query->shouldReceive('get')->andReturn(collect([(object)['fuyo_birthday'=>null,'fuyo_relationship'=>'子']]));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new YearEndCalculationService())->hasDependentUnder23('TEST',2026);
    }
}
