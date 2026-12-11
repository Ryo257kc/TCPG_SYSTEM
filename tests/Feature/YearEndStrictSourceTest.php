<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\YearEndAdjustmentV2Controller;
use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class YearEndStrictSourceTest extends TestCase
{
    public function test_missing_or_invalid_tax_prevents_calculation_before_any_database_access():void
    {
        DB::shouldReceive('connection')->never();
        foreach([null,'','不明'] as $tax) {
            try {
                (new YearEndCalculationService())->calculateYearEndPayload((object)['tax_amount'=>$tax,'fuyo_deduction_report'=>1],'TEST',2026);
                self::fail('Missing tax must not be treated as normal taxation.');
            }catch(ValidationException $e){self::assertArrayHasKey('tax_amount',$e->errors());}
        }
    }

    public function test_missing_report_flag_and_unsupported_year_do_not_use_defaults():void
    {
        DB::shouldReceive('connection')->never();
        foreach([['tax_amount'=>'甲欄'],['tax_amount'=>'甲欄','fuyo_deduction_report'=>1]] as $index=>$values) {
            try {
                (new YearEndCalculationService())->calculateYearEndPayload((object)$values,'TEST',$index===0?2026:2028);
                self::fail('Configuration must be explicit.');
            }catch(ValidationException $e){self::assertArrayHasKey($index===0?'fuyo_deduction_report':'target_year',$e->errors());}
        }
    }

    public function test_missing_birth_date_is_not_converted_to_zero_years_old():void
    {
        DB::shouldReceive('connection')->never();
        $this->expectException(ValidationException::class);
        (new YearEndCalculationService())->ageAtYearEnd(null,2026);
    }

    public function test_template_uses_latest_available_prior_year_and_errors_if_none_exists():void
    {
        DB::shouldReceive('connection')->never();
        $original=storage_path();$root=base_path('_tmp_codex/strict_source_storage');
        $directory=$root.'/app/templates/year_end/2025';$file=$directory.'/test.pdf';
        try {
            mkdir($directory,0777,true);file_put_contents($file,'test');$this->app->useStoragePath($root);
            $reflection=new \ReflectionClass(YearEndAdjustmentV2Controller::class);
            $method=$reflection->getMethod('yearEndPdfTemplatePath');$controller=$reflection->newInstanceWithoutConstructor();
            self::assertSame(realpath($file),realpath($method->invoke($controller,2025,'test')));
            self::assertSame(realpath($file),realpath($method->invoke($controller,2026,'test')));
            try {$method->invoke($controller,2026,'missing');self::fail('Missing template must fail.');}
            catch(HttpException $e){self::assertSame(404,$e->getStatusCode());}
        } finally {
            $this->app->useStoragePath($original);
            if(is_file($file))unlink($file);
            foreach([$directory,dirname($directory),dirname($directory,2),dirname($directory,3),$root] as $path)if(is_dir($path))rmdir($path);
        }
    }

    public function test_invalid_pdf_date_is_reported_instead_of_printing_original_string():void
    {
        DB::shouldReceive('connection')->never();
        $reflection=new \ReflectionClass(YearEndAdjustmentV2Controller::class);
        $this->expectException(ValidationException::class);
        $reflection->getMethod('pdfDateMonthDayLabel')->invoke($reflection->newInstanceWithoutConstructor(),'not-a-date');
    }
}
