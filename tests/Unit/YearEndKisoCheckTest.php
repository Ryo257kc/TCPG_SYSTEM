<?php

namespace Tests\Unit;

use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use App\Services\Admin\V2\YearEndAdjustment\YearEndKisoCheckService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class YearEndKisoCheckTest extends TestCase
{
    private function service(): YearEndKisoCheckService
    {
        DB::shouldReceive('connection')->never();
        return new YearEndKisoCheckService(new YearEndCalculationService());
    }

    public function test_saved_basic_income_labels_map_to_exactly_one_row_in_2026_table(): void
    {
        $service = $this->service();
        $cases = [
            '132万円以下' => 82.42, '132万円超336万円以下' => 82.42, '336万円超489万円以下' => 82.42,
            '489万円超655万円以下' => 87.00, '655万円超900万円以下' => 91.77,
            '900万円超950万円以下' => 96.62, '950万円超1000万円以下' => 101.38,
            '1000万円超2350万円以下' => 106.32, '2350万円超2400万円以下' => 110.82,
            '2400万円超2450万円以下' => 115.67, '2450万円超2500万円以下' => 120.43,
        ];
        foreach ($cases as $label => $y) {
            self::assertSame([['kind'=>'basic','x'=>30.12,'y'=>$y]], $service->marks(['kiso_bunrui'=>$label],null,2026,2026));
        }
    }

    public function test_unknown_uncomputed_past_and_future_templates_are_not_guessed(): void
    {
        $service=$this->service();
        self::assertSame([],$service->marks([],null,2026,2026));
        self::assertSame([],$service->marks(['kiso_bunrui'=>'不明'],null,2026,2026));
        self::assertSame([],$service->marks(['kiso_bunrui'=>'132万円以下'],null,2025,2025));
        self::assertSame([],$service->marks(['kiso_bunrui'=>'132万円以下'],null,2026,2025));
        self::assertSame([],$service->marks(['kiso_bunrui'=>'132万円以下'],null,2028,2026));
    }

    public function test_spouse_birth_date_cutoff_and_income_boundaries(): void
    {
        $service=$this->service();
        foreach ([
            [620000,'1957-01-01',72.76], [620000,'1957-01-02',81.64],
            [620001,null,88.22], [950000,null,88.22], [950001,null,93.99], [1330000,null,93.99],
        ] as [$income,$birthday,$y]) {
            $marks=$service->marks(['haigu_shotoku'=>$income,'haigu_deduction'=>380000],['deduction_target'=>1,'fuyo_birthday'=>$birthday],2026,2026);
            self::assertSame([['kind'=>'spouse','x'=>215.17,'y'=>$y]],$marks);
            self::assertSame(match($y) {72.76=>'①',81.64=>'②',88.22=>'③',93.99=>'④'}, $service->spouseCategorySymbol(['haigu_shotoku'=>$income,'haigu_deduction'=>380000],['deduction_target'=>1,'fuyo_birthday'=>$birthday],2026));
        }
        foreach ([null,'不明','2026-99-99','2027-01-01'] as $birthday) {
            self::assertSame([],$service->marks(['haigu_shotoku'=>0,'haigu_deduction'=>380000],['deduction_target'=>1,'fuyo_birthday'=>$birthday],2026,2026));
        }
        self::assertSame([],$service->marks(['haigu_shotoku'=>0,'haigu_deduction'=>0],['deduction_target'=>1,'fuyo_birthday'=>'1950-01-01'],2026,2026));
        self::assertSame([],$service->marks(['haigu_shotoku'=>0,'haigu_deduction'=>380000],['deduction_target'=>0,'fuyo_birthday'=>'1950-01-01'],2026,2026));
    }

    public function test_adjustment_marks_only_the_saved_reason_and_only_above_8500000(): void
    {
        $service=$this->service();
        foreach (['本人が特別障害者'=>183.44,'同一生計配偶者が特別障害者'=>188.09,'扶養親族が特別障害者'=>192.73,'扶養親族が23歳未満'=>197.38] as $reason=>$y) {
            $values=['bonus_kyuyo_sum'=>'8,500,001','tyosei_koujyo_select'=>$reason];
            self::assertSame([['kind'=>'adjustment','x'=>27.9,'y'=>$y]],$service->marks($values,null,2026,2026));
            $values['bonus_kyuyo_sum']=8500000;
            self::assertSame([],$service->marks($values,null,2026,2026));
        }
    }
}
