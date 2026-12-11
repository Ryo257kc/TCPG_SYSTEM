<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\YearEndAdjustmentV2Controller;
use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use App\Services\Admin\V2\YearEndAdjustment\YearEndGensenBo2026PdfService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use setasign\Fpdi\Tcpdf\Fpdi;
use Tests\TestCase;

class YearEndGensenBo2026PdfTest extends TestCase
{
    public function test_tax_never_uses_staff_master_when_annual_value_is_missing_and_kana_keeps_legacy_pitch():void
    {
        DB::shouldReceive('connection')->never();
        foreach([[null,'甲欄',null],['甲欄','乙欄',11.2],['乙欄','甲欄',15.4]] as [$annual,$master,$y]) {
            $pdf=Mockery::mock(new Fpdi('L','mm','A4'))->makePartial();$pdf->AddPage();
            if ($y === null) $pdf->shouldNotReceive('Line');
            else {
                $pdf->shouldReceive('Line')->once()->with(5.8-.55,$y,5.8-.1,$y+.5);
                $pdf->shouldReceive('Line')->once()->with(5.8-.1,$y+.5,5.8+.65,$y-.6);
            }
            $kana=[];
            $pdf->shouldReceive('Text')->andReturnUsing(function(...$args)use(&$kana):void {if($args[1]===8.1)$kana[]=$args;});
            (new YearEndGensenBo2026PdfService(new YearEndCalculationService()))->draw($pdf,'TEST',2026,
                ['tax_amount'=>$master,'staff_name_furi'=>'ヤマシタ　リョウコ'],['tax_amount'=>$annual],[],[]);
            self::assertSame('ﾔﾏｼﾀ ﾘｮｳｺ',implode('',array_column($kana,2)));
            self::assertEqualsWithDelta(1.2,$kana[1][0]-$kana[0][0],.001);
        }
    }

    private function draw(array $values, array $family=[], array $payroll=[]): array
    {
        DB::shouldReceive('connection')->never();
        $pdf=Mockery::mock(new Fpdi('L','mm','A4'))->makePartial();
        $pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->AddPage();
        $cells=[];
        $pdf->shouldReceive('Cell')->andReturnUsing(function(...$args)use(&$cells,$pdf):void {
            $cells[]=['x'=>$pdf->GetX(),'y'=>$pdf->GetY(),'text'=>(string)($args[2]??'')];
        });
        (new YearEndGensenBo2026PdfService(new YearEndCalculationService()))->draw($pdf,'TEST',2026,[],$values,$payroll,$family);
        return $cells;
    }

    private function at(array $cells,float $x,float $y):array
    {
        return array_values(array_map(fn($cell)=>$cell['text'],array_filter($cells,fn($cell)=>abs($cell['x']-$x)<.01&&abs($cell['y']-$y)<.01)));
    }

    public function test_saved_amounts_go_to_modern_numbered_rows_and_breakdowns_without_recalculation():void
    {
        $cells=$this->draw(['tokutei_shinzoku_tokubetsu_koujo'=>410000,'deduction_sum'=>630000,'kiso_koujyo'=>620000,
            'shotoku_deduction'=>10050000,'tyosei_koujyo'=>150000,'haigu_deduction'=>380000,'haigu_shotoku'=>0,
            'koku_nenkin_fee'=>218200,'koku_nenkin'=>999,'kigyou_kyousai'=>24000,'shun_kigyou_fee_kou'=>60000]);
        self::assertSame(['410,000'],$this->at($cells,229,125)); // 新⑱
        self::assertSame(['630,000'],$this->at($cells,229,130)); // 新⑲
        self::assertSame(['620,000'],$this->at($cells,229,135)); // 新⑳
        self::assertSame(['9,900,000'],$this->at($cells,229,91.1));
        self::assertSame(['218,200'],$this->at($cells,257,137.3));
        self::assertSame(['24,000'],$this->at($cells,257,124.2));
        self::assertSame(['0'],$this->at($cells,257,101.7));
        self::assertSame(['60,000'],$this->at($cells,229,105.3));
        self::assertSame([], $this->at($cells,209.6,56.3)); // 特定親族の斜線セルには書かない。
    }

    public function test_elections_and_noneligible_family_are_not_confused_with_spouse_presence():void
    {
        $cells=$this->draw(['fuyo_deduction_report'=>1,'tax_amount'=>null,'shotoku_deduction'=>1000000],
            [['fuyo_relationship'=>'配偶者','deduction_target'=>0,'fuyo_birthday'=>'1989-02-16','fuyo_shunyu'=>0]]);
        self::assertSame(['有'],$this->at($cells,171.5,43.7));
        self::assertSame(['無'],$this->at($cells,188.4,32.7));
        self::assertSame([],$this->at($cells,282.3,32.7)); // 従たる給与の人数欄は配偶者有無ではない。
    }

    public function test_payroll_values_and_totals_are_kept_without_changing_amounts():void
    {
        $row=['is_bonus'=>false,'month'=>'1／20','taxation_sum'=>'345,678','syaho_sum'=>'12,345','syaho_deduction_sum'=>'333,333','fuyo_sum'=>'2','income_tax'=>'6,789','adjustment_year_end'=>'-12,345','bonus_tax'=>'3.063'];
        $cells=$this->draw([],[],[$row,array_replace($row,['month'=>'2／20'])]);
        self::assertSame(['345,678'],$this->at($cells,35,44.4));
        self::assertSame(['691,356'],$this->at($cells,35,166));
        self::assertSame(['13,578'],$this->at($cells,103,166));
    }

    public function test_bonus_overflow_is_reported_instead_of_silently_losing_rows():void
    {
        $this->expectException(ValidationException::class);
        $this->draw([],[],array_fill(0,4,['is_bonus'=>true]));
    }

    public function test_refund_due_is_positive_without_offsets_and_collection_has_no_refund():void
    {
        foreach ([-132995,132995,0,null] as $amount) {
            $cells=$this->draw(['sa_excess'=>$amount]);
            self::assertSame($amount === -132995 ? ['132,995'] : [],$this->at($cells,260,181.1));
            self::assertSame($amount === null ? [] : [number_format($amount)],$this->at($cells,260,167.6));
            self::assertSame([],$this->at($cells,260,185.6)); // 還付済みの31とは別。
        }
    }

    public function test_first_page_limit_prevents_instruction_page_from_being_printed():void
    {
        DB::shouldReceive('connection')->never();
        $source=base_path('_tmp_codex/test_bo_source.pdf');$output=base_path('_tmp_codex/test_bo_output.pdf');
        try {
            $pdf=new Fpdi('L','mm','A4');$pdf->setPrintHeader(false);$pdf->setPrintFooter(false);$pdf->AddPage();$pdf->AddPage();$pdf->Output($source,'F');
            $reflection=new \ReflectionClass(YearEndAdjustmentV2Controller::class);
            $reflection->getMethod('copyPdfTemplateToPreview')->invoke($reflection->newInstanceWithoutConstructor(),$source,$output,null,1);
            self::assertSame(1,(new Fpdi())->setSourceFile($output));
        } finally { foreach([$source,$output] as $path) if(is_file($path)) unlink($path); }
    }
}
