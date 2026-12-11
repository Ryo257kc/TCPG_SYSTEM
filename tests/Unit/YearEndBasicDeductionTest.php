<?php

namespace Tests\Unit;

use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class YearEndBasicDeductionTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_basic_deduction_uses_target_year_table(float $income, int $year, int $expected): void
    {
        $method = new \ReflectionMethod(YearEndCalculationService::class, 'basicDeductionAmount');
        self::assertSame($expected, $method->invoke(new YearEndCalculationService(), $income, $year));
    }

    public static function amounts(): array
    {
        return [
            'reported case 2026' => [475500, 2026, 1040000],
            'zero income' => [0, 2026, 1040000],
            '132 boundary' => [1320000, 2026, 1040000],
            'above 132' => [1320001, 2026, 1040000],
            '336 boundary' => [3360000, 2026, 1040000],
            'above 336' => [3360001, 2026, 1040000],
            '489 boundary' => [4890000, 2026, 1040000],
            'above 489' => [4890001, 2026, 670000],
            '655 boundary' => [6550000, 2026, 670000],
            'above 655' => [6550001, 2026, 620000],
            '2350 boundary' => [23500000, 2026, 620000],
            'above 2350' => [23500001, 2026, 480000],
            '2400 boundary' => [24000000, 2026, 480000],
            'above 2400' => [24000001, 2026, 320000],
            '2450 boundary' => [24500000, 2026, 320000],
            'above 2450' => [24500001, 2026, 160000],
            '2500 boundary' => [25000000, 2026, 160000],
            'above 2500' => [25000001, 2026, 0],
            'same official table 2027' => [475500, 2027, 1040000],
            '2025 preserved' => [475500, 2025, 950000],
            '2024 preserved' => [475500, 2024, 480000],
            '2028 branch preserved' => [475500, 2028, 990000],
        ];
    }
}
