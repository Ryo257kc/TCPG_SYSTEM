<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\YearEndAdjustmentV2Controller;
use Illuminate\Support\Facades\DB;
use Mockery;
use setasign\Fpdi\Tcpdf\Fpdi;
use Tests\TestCase;

class YearEndPdfLayoutTest extends TestCase
{
    public function test_gensen_breakdowns_use_saved_detail_and_keep_payroll_and_declared_contributions_separate(): void
    {
        DB::shouldReceive('connection')->never();
        $cases=[
            [['koku_nenkin_fee'=>218200,'koku_nenkin'=>999,'kigyou_kyousai'=>24000,'shun_kigyou_fee_kou'=>50000,'kyu_songai_fee'=>12000,'haigu_deduction'=>380000,'haigu_shotoku'=>0],
                ['138.5'=>'218,200','125.5'=>'24,000','113'=>'12,000','103'=>'0']],
            [['koku_nenkin'=>90000,'haigu_toku_deduction'=>10000,'haigu_shotoku'=>1200000],
                ['103'=>'1,200,000']],
            [['koku_nenkin_fee'=>0,'koku_nenkin'=>999,'kigyou_kyousai'=>null,'kyu_songai_fee'=>0,'haigu_shotoku'=>0],[]],
            [['shun_kigyou_fee_kou'=>50000],[]],
        ];
        foreach($cases as [$values,$expected]) {
            $pdf=Mockery::mock(new Fpdi('P','mm'))->makePartial();$pdf->AddPage('L','A4');$printed=[];
            $pdf->shouldReceive('Text')->andReturnUsing(function(...$args)use(&$printed):void {$printed[]=$args;});
            $this->invoke('writeGensenBoNenTyoPanel',$pdf,$values);
            foreach([138.5,125.5,113,103] as $y) {
                $found=array_values(array_filter($printed,fn($args)=>$args[0]>260 && (float)$args[1]===(float)$y));
                self::assertSame(isset($expected[(string)$y])?[$expected[(string)$y]]:[],array_column($found,2));
            }
        }
    }

    public function test_elderly_residence_marks_use_registration_and_target_year_without_writing(): void
    {
        DB::shouldReceive('connection')->never();
        $row=['fuyo_relationship'=>'父','fuyo_birthday'=>'1957-01-01','kyojyu'=>'同居'];
        self::assertSame(72.4,$this->invoke('fuyoElderlyResidenceCheck',$row,2026));
        self::assertNull($this->invoke('fuyoElderlyResidenceCheck',$row,2025));
        $row['kyojyu']='別居';
        self::assertSame(75.3,$this->invoke('fuyoElderlyResidenceCheck',$row,2026));
        $row['kyojyu']='同居'; $row['fuyo_relationship']='兄';
        self::assertSame(75.3,$this->invoke('fuyoElderlyResidenceCheck',$row,2026));
        $row['fuyo_relationship']='妻の母';
        self::assertSame(72.4,$this->invoke('fuyoElderlyResidenceCheck',$row,2026));
        foreach (['',null,'不明'] as $value) {
            $row['kyojyu']=$value;
            self::assertNull($this->invoke('fuyoElderlyResidenceCheck',$row,2026));
        }
        $row['kyojyu']='同居';
        foreach (['1957-01-02','2010-09-17','','1950-02-30'] as $birthday) {
            $row['fuyo_birthday']=$birthday;
            self::assertNull($this->invoke('fuyoElderlyResidenceCheck',$row,2026));
        }
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        $reflection = new \ReflectionClass(YearEndAdjustmentV2Controller::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('calculationService')->setValue($controller, new \App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService());
        return $reflection->getMethod($method)->invoke($controller, ...$arguments);
    }

    public function test_specified_dependent_check_uses_actual_template_position_for_each_row(): void
    {
        DB::shouldReceive('connection')->never();
        foreach ([2025=>80.95,2026=>82.36] as $template=>$baseY) {
            for ($index=0;$index<4;$index++) {
                $pdf=Mockery::mock(new Fpdi('P','mm'))->makePartial();
                $pdf->AddPage('L','A4');
                $y=$baseY+$index*14.1;
                $pdf->shouldReceive('Line')->once()->with(127.95-.65,$y,127.95-.15,$y+.55);
                $pdf->shouldReceive('Line')->once()->with(127.95-.15,$y+.55,127.95+.75,$y-.65);
                $this->invoke('writeFuyoPersonRow',$pdf,['fuyo_name'=>'テスト','fuyo_birthday'=>'2005-11-15','fuyo_shunyu'=>0,'fuyo_relationship'=>'子'],'dependent',$index,2026,$template);
            }
        }
    }

    public function test_specified_dependent_age_and_income_match_calculation(): void
    {
        DB::shouldReceive('connection')->never();
        $service=new \App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService();
        foreach (['2008-11-15'=>false,'2007-11-15'=>true,'2004-11-15'=>true,'2003-11-15'=>false] as $birthday=>$expected) {
            self::assertSame($expected,$service->isSpecifiedDependent((object)['fuyo_birthday'=>$birthday,'fuyo_shunyu'=>0],2026));
        }
        self::assertFalse($service->isSpecifiedDependent((object)['fuyo_birthday'=>'2005-11-15','fuyo_shunyu'=>3000000],2026));
    }

    public function test_page_capacity_uses_actual_template_year_and_shared_earthquake_slots(): void
    {
        DB::shouldReceive('connection')->never();
        self::assertSame(1, $this->invoke('hokenPageCount', ['nursing' => [[], [], []]], 2026));
        self::assertSame(2, $this->invoke('hokenPageCount', ['nursing' => [[], [], []]], 2025));
        self::assertSame(2, $this->invoke('hokenPageCount', ['social_insurance' => [[], [], []]], 2026));
        self::assertSame(1, $this->invoke('hokenPageCount', ['social_insurance' => [[], [], []]], 2025));
        self::assertSame(2, $this->invoke('hokenPageCount', ['earthquake' => [[], []], 'old_long_term' => [[]]], 2026));
        self::assertSame(1, $this->invoke('hokenPageCount', ['earthquake' => [[], []], 'old_long_term' => [[]]], 2025));
        self::assertSame(2, $this->invoke('hokenPageCount', ['general' => array_fill(0, 5, [])], 2026));
    }

    public function test_header_preserves_2025_position_and_uses_2026_position_separately(): void
    {
        DB::shouldReceive('connection')->never();
        foreach ([2025 => 22, 2026 => 16] as $templateYear => $expectedY) {
            $pdf = Mockery::mock(new Fpdi('P', 'mm'))->makePartial();
            $pdf->AddPage('L', 'A4');
            $positions = [];
            $pdf->shouldReceive('Text')->andReturnUsing(function (...$args) use (&$positions): void { $positions[$args[2]] = [$args[0], $args[1]]; });
            $this->invoke('writeHokenHeader', $pdf, 2026, ['company_name' => 'テスト会社'], $templateYear);
            self::assertEquals([55, $expectedY], $positions['テスト会社']);
        }
    }

    public function test_modern_life_insurance_rows_and_circles_stay_in_separate_row_slots(): void
    {
        DB::shouldReceive('connection')->never();
        $pdf = Mockery::mock(new Fpdi('P', 'mm'))->makePartial();
        $pdf->AddPage('L', 'A4');
        $positions = [];
        $pdf->shouldReceive('Text')->andReturnUsing(function (...$args) use (&$positions): void { $positions[$args[2]] = [$args[0], $args[1]]; });
        $this->invoke('writeHokenLifeInsuranceRow', $pdf, ['insurance_type' => '4行目'], 'general', 3, [], 2026, false, 2026);
        self::assertEqualsWithDelta(72.3, $positions['4行目'][1], .001);
        self::assertGreaterThan(71.13, $positions['4行目'][1]);
        self::assertLessThan(78.19, $positions['4行目'][1] + 3);
        $pdf->shouldReceive('Circle')->once()->with(125.5, Mockery::on(fn($y) => abs($y - 131.8) < .01), 1.8, 0, 360, 'D');
        $this->invoke('writeHokenLifeInsuranceRow', $pdf, ['applied_system' => '新制度'], 'pension', 0, [], 2026, false, 2026);
    }

    public function test_long_address_is_not_truncated_and_is_fitted_to_box_height(): void
    {
        DB::shouldReceive('connection')->never();
        foreach ([[142, 35, 60, 5, 7], [147, 28, 82, 4.7, 8], [108, 12, 78, 4.5, 8]] as [$x, $y, $width, $height, $font]) {
            $pdf = Mockery::mock(new Fpdi('P', 'mm'))->makePartial();
            $pdf->AddPage('L', 'A4');
            $padding = $pdf->getCellPaddings();
            $ratio = $pdf->getCellHeightRatio();
            $address = str_repeat('兵庫県明石市大久保町', 4).'テストマンション1203号室';
            $pdf->shouldReceive('MultiCell')->once()->andReturnUsing(function (...$args) use ($pdf, $address, $width, $height, $font): void {
                self::assertSame($address, $args[2]);
                self::assertEquals($width, $args[0]);
                self::assertLessThanOrEqual($height, $pdf->getStringHeight($width, $address, false, true, 0, 0));
                self::assertLessThan($font, $pdf->getFontSizePt());
                self::assertEquals($height, $args[13]);
            });
            $this->invoke('writePdfTextInBox', $pdf, $x, $y, $width, $height, $address, $font);
            self::assertSame($padding, $pdf->getCellPaddings());
            self::assertSame($ratio, $pdf->getCellHeightRatio());
        }
    }
}
