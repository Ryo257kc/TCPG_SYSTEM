<?php

namespace App\Services\Admin\V2\YearEndAdjustment;

use setasign\Fpdi\Tcpdf\Fpdi;

/** 令和8年様式の源泉徴収簿。保存値の印字専用で、DB接続・税額再計算は行わない。 */
class YearEndGensenBo2026PdfService
{
    public function __construct(private readonly YearEndCalculationService $calculation) {}

    public function draw(Fpdi $pdf, string $staffId, int $year, array $staff, array $values, array $payroll, array $family): void
    {
        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetDrawColor(255, 0, 0);
        $pdf->SetLineWidth(.2);
        $pdf->SetFont('kozminproregular','',7);
        $pdf->MultiCell(26,3.3,(string)($staff['store_name']??''),0,'L',false,0,28,9.2,true,0,false,true,3.3,'T',true);
        $furi=mb_convert_kana((string)($staff['staff_name_furi']??''),'ks','UTF-8');
        foreach(mb_str_split(mb_substr(trim($furi),0,20)) as $i=>$character) $this->text($pdf,205+$i*1.2,8.1,$character,6);
        $this->text($pdf, 205, 11.4, $staff['staff_name'] ?? '', 9);
        $this->text($pdf, 270, 11.4, $staffId, 9);
        $birthday = $staff['birthday'] ?? null;
        if ($birthday) {
            $pdf->SetFillColor(255,255,255);
            $pdf->Rect(204,15.2,43,3.1,'F');
            $this->text($pdf,205,15.3,$staff['pdf_birthday']??substr((string)$birthday,0,10),7);
        }
        $post=preg_replace('/\D/','',(string)($staff['post_num']??''));
        if ($post!=='') $this->text($pdf,109,8.0,substr($post,0,3).'-'.substr($post,3),6);
        $pdf->SetFont('kozminproregular','',7);
        $pdf->MultiCell(86,5,(string)($staff['address']??''),0,'L',false,0,99,11.3,true,0,false,true,5,'T',true);

        $salary=array_values(array_filter($payroll,static fn($row)=>!$row['is_bonus']));
        $bonus=array_values(array_filter($payroll,static fn($row)=>$row['is_bonus']));
        // この様式の賞与欄は3行。超過時に黙って欠落させない。
        if (count($salary)>12 || count($bonus)>3) {
            throw \Illuminate\Validation\ValidationException::withMessages(['report'=>'源泉徴収簿の明細が用紙の行数（給与12行・賞与3行）を超えています。対象データを確認してください。']);
        }
        foreach($salary as $index=>$row) $this->payrollRow($pdf,$row,44.4+$index*10.035,false);
        foreach($bonus as $index=>$row) $this->payrollRow($pdf,$row,174.5+$index*7.5,true);
        $this->payrollTotal($pdf,$salary,166.0);
        $this->payrollTotal($pdf,$bonus,197.5);
        $tax=trim((string)($values['tax_amount']??''));
        if(in_array($tax,['甲欄','乙欄'],true)) $this->tick($pdf,5.8,$tax==='甲欄'?11.2:15.4);
        if(in_array((string)($values['fuyo_deduction_report']??''),['0','1'],true)) {
            $this->center($pdf,175.5,43.7,(int)$values['fuyo_deduction_report']===1?'有':'無',7);
        }

        $sourceSpouse=false;
        $specialCount=0;
        $disability=['general'=>['本人'=>false,'配'=>false,'扶'=>false],'special'=>['本人'=>false,'配'=>false,'扶'=>false],'same'=>['配'=>false,'扶'=>false]];
        $disability['general']['本人']=(int)($values['hon_shougai_ta']??0)===1;
        $disability['special']['本人']=(int)($values['hon_shougai_toku']??0)===1;
        foreach($family as $row) {
            $spouse=in_array(trim((string)($row['fuyo_relationship']??'')),['夫','妻','配偶者'],true);
            if($spouse && $this->calculation->isWithholdingSpouse($row,$values,$year)) $sourceSpouse=true;
            if((int)($row['deduction_target']??0)!==1) continue;
            $age=$this->calculation->ageAtYearEnd($row['fuyo_birthday']??null,$year);
            if(!$spouse && $age>=19 && $age<23 && isset($row['fuyo_shunyu'])) {
                $income=$this->calculation->salaryIncomeAfterDeduction($this->money($row['fuyo_shunyu']),$year);
                if($income<=1000000 && $this->calculation->tokuteiShinzokuTokubetsuKoujoAmount($income,$year)>0) $specialCount++;
            }
            $failure=trim((string)($row['failure_judgment']??''));
            if($failure!=='') {
                $special=in_array($failure,['A1','A2','1級','2級'],true);
                $kind=$special?(($row['kyojyu']??'')==='同居'?'same':'special'):'general';
                $disability[$kind][$spouse?'配':'扶']=true;
            }
        }
        $this->center($pdf,192.4,32.7,$sourceSpouse?'有':'無',7);
        // 新様式は各列に有無の文字がないため、保存状態を文字で記載する。
        $this->center($pdf,275.7,85.7,$this->money($values['tyosei_koujyo']??0)>0?'有':'無',6);
        // R8には旧様式右端の「配偶者の有無」欄はない。従たる給与の人数欄へ転用しない。
        foreach(['general'=>['本人'=>[232.68,27.36],'配'=>[238.61,27.36],'扶'=>[232.96,29.69]],
            'special'=>['本人'=>[242.84,27.36],'配'=>[248.84,27.36],'扶'=>[243.02,29.69]],
            'same'=>['配'=>[254.76,27.36],'扶'=>[253.21,29.69]]] as $kind=>$positions) {
            foreach($positions as $role=>[$x,$y]) if($disability[$kind][$role]) $this->tick($pdf,$x,$y);
        }
        $rates=$this->calculation->dependentDeductionRates();
        foreach(['fuyo_ta'=>200.7,'toku_fu'=>207.2,'rou_dou'=>221.3,'rou_dou_gai'=>228.9,
            'shougai_ta'=>236.5,'shougai_toku'=>246.5,'shougai_dou_toku'=>256.6] as $key=>$x) {
            $this->center($pdf,$x,32.7,$values[$key]??'',6);
            $amount=(int)($values[$key]??0)*$rates[$key];
            $this->center($pdf,$x,56.3,$amount>0?$this->number($amount/10000):'',7);
        }
        $this->center($pdf,213.6,32.7,$specialCount,6);
        // 特定親族欄の控除額セルは斜線。金額は年調⑱の専用欄へ記載する。
        $widow=(int)($values['kafu']??0)===1;
        $single=(int)($values['hitori_oya']??0)===1;
        $this->center($pdf,268,32.7,$single?'ひとり親':($widow?'寡婦':''),6);
        $this->center($pdf,268,56.3,$single?'35':($widow?'27':''),7);
        $student=(int)($values['student']??0)===1;
        $this->center($pdf,277.8,32.7,$student?'有':'無',6);
        $this->center($pdf,277.8,56.3,$student?'27':'',7);
        $this->panel($pdf,$values);
    }

    private function payrollRow(Fpdi $pdf,array $row,float $y,bool $bonus): void
    {
        $this->right($pdf,36,$y,$row['month']);
        foreach(['taxation_sum'=>64,'syaho_sum'=>80,'syaho_deduction_sum'=>101,'fuyo_sum'=>111,'income_tax'=>132] as $key=>$x) {
            $this->right($pdf,$x,$y+($bonus&&$key==='income_tax'?2:0),$row[$key]);
        }
        $this->right($pdf,165,$y,$row['income_tax']);
        $this->right($pdf,146,$y+($bonus?2:5),$row['adjustment_year_end'],6);
        if($bonus) $this->right($pdf,130,$y-1.6,$row['bonus_tax'],5);
    }

    private function payrollTotal(Fpdi $pdf,array $rows,float $y): void
    {
        foreach(['taxation_sum'=>64,'syaho_sum'=>80,'syaho_deduction_sum'=>101,'income_tax'=>132] as $key=>$x) {
            $amount=array_sum(array_map(fn($row)=>$this->money($row[$key]),$rows));
            $this->right($pdf,$x,$y,$this->number($amount));
            if($key==='income_tax') $this->right($pdf,165,$y,$this->number($amount));
        }
    }

    private function panel(Fpdi $pdf,array $v): void
    {
        $fields=[
            'kyuyo_teate_sum'=>[258,66.3], 'kyuyo_teate_tax'=>[289,66.3],
            'bonus_etc'=>[258,70.8], 'bonus_tax'=>[289,70.8],
            'bonus_kyuyo_sum'=>[258,75.3], 'siharai_shotoku'=>[289,75.3],
            'shotoku_deduction'=>[258,79.8], 'tyosei_koujyo'=>[258,85.4],
            'kyu_syaho_fee_kou'=>[258,95.3], 'shin_syaho_fee_kou'=>[258,100.3], 'shun_kigyou_fee_kou'=>[258,105.3],
            'seimei_fee_kou'=>[258,110.3], 'jishun_fee_kou'=>[258,115.3],
            'tokutei_shinzoku_tokubetsu_koujo'=>[258,125.0], 'deduction_sum'=>[258,130.0],
            'kiso_koujyo'=>[258,135.0], 'shotoku_deduction_sum'=>[258,140.6],
            'sa_kazei_shotoku'=>[258,146.1], 'sanshutu_shotoku'=>[289,146.1],
            'jyu_kari_kou'=>[289,151.7], 'nentyo_shotoku_amo'=>[289,156.2], 'nentyo_nen_tax'=>[289,162.0],
        ];
        foreach($fields as $key=>[$x,$y]) {
            $font=7;
            if(in_array($key,['kyuyo_teate_sum','kyuyo_teate_tax'],true) && $this->money($v[$key==='kyuyo_teate_sum'?'zen_shotoku':'zen_kyuyo_tax']??0)>0) {$y=65.5;$font=6;}
            if($key==='bonus_tax' && $this->money($v['zen_bonus_tax']??0)>0) {$y=70.0;$font=6;}
            $this->right($pdf,$x,$y,isset($v[$key])?$this->number($this->money($v[$key])):'',$font);
        }
        $this->right($pdf,258,91.1,isset($v['shotoku_deduction'])?$this->number($this->money($v['shotoku_deduction'])-$this->money($v['tyosei_koujyo']??0)):'');
        $spousal=$this->money($v['haigu_deduction']??0)+$this->money($v['haigu_toku_deduction']??0);
        $this->right($pdf,258,120.2,isset($v['haigu_deduction'])||isset($v['haigu_toku_deduction'])?$this->number($spousal):'');
        $this->right($pdf,289,167.6,isset($v['sa_excess'])?$this->number($this->money($v['sa_excess'])):'');
        // 充当（28・29）を行わない運用。還付予定額30は還付時のみ正の金額で表示する。
        if (isset($v['sa_excess']) && $this->money($v['sa_excess']) < 0) {
            $this->right($pdf,289,181.1,$this->number(-$this->money($v['sa_excess'])));
        }
        foreach([
            [$spousal>0?($v['haigu_shotoku']??null):null,101.7,true],
            [$v['kyu_songai_fee']??null,111.8,false],
            [$v['kigyou_kyousai']??null,124.2,false],
            [$v['koku_nenkin_fee']??null,137.3,false],
        ] as [$amount,$y,$zero]) $this->right($pdf,286,$y,$amount!==null&&($zero||$this->money($amount)!=0)?$this->number($this->money($amount)):'');
        // 前職分は保存済みの内訳を給与／賞与の「内」枠へ転記する。合計に再加算しない。
        $this->right($pdf,258,67.9,$this->money($v['zen_shotoku']??0)>0?$this->number($this->money($v['zen_shotoku'])):'',4);
        $this->right($pdf,289,67.9,$this->money($v['zen_kyuyo_tax']??0)>0?$this->number($this->money($v['zen_kyuyo_tax'])):'',4);
        $this->right($pdf,289,72.5,$this->money($v['zen_bonus_tax']??0)>0?$this->number($this->money($v['zen_bonus_tax'])):'',4);
        // 28・29は充当なし。実際の還付・徴収履歴（31～34）は推定して記入しない。
    }

    private function money(mixed $v):float {return (float)str_replace(',','',(string)$v);}
    private function number(float $v):string {return number_format($v, floor($v)===$v?0:1);}
    private function text(Fpdi $pdf,float $x,float $y,mixed $v,float $font=7):void
    {if((string)$v==='')return;$pdf->SetFont('kozminproregular','',$font);$pdf->Text($x,$y,(string)$v);}
    private function right(Fpdi $pdf,float $x,float $y,mixed $v,float $font=7):void
    {if((string)$v==='')return;$pdf->SetFont('kozminproregular','',$font);$pdf->SetXY($x-29,$y);$pdf->Cell(29,0,(string)$v,0,0,'R');}
    private function center(Fpdi $pdf,float $x,float $y,mixed $v,float $font=7):void
    {if((string)$v==='')return;$pdf->SetFont('kozminproregular','',$font);$pdf->SetXY($x-4,$y);$pdf->Cell(8,0,(string)$v,0,0,'C');}
    private function tick(Fpdi $pdf,float $x,float $y):void
    {$pdf->Line($x-.55,$y,$x-.1,$y+.5);$pdf->Line($x-.1,$y+.5,$x+.65,$y-.6);}
}
