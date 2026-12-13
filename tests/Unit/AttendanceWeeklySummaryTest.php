<?php

namespace Tests\Unit;

use App\Services\Admin\V2\Attendance\AttendanceV2MonthlySummaryService;
use PHPUnit\Framework\TestCase;

class AttendanceWeeklySummaryTest extends TestCase
{
    public function test_weeks_include_adjacent_month_days_and_use_existing_time_resolution(): void
    {
        $service = new AttendanceV2MonthlySummaryService();
        $method = new \ReflectionMethod($service, 'weeklySummaryForRows');
        $rows = [];
        // 9/27〜10/3の7日間。保存値を優先し、残業欄の数値をさらに加算しない。
        foreach (['2026-09-27', '2026-09-28', '2026-09-29', '2026-09-30', '2026-10-01', '2026-10-02'] as $date) {
            $rows[] = (object) ['work_date' => $date, 'change_scheduled' => '7', 'overtime' => '2'];
        }
        // 次の週は変更時刻4時間、シフトへフォールバック8時間、全休0時間。
        $rows[] = (object) ['work_date' => '2026-10-04', 'change_start' => '09:00', 'change_end' => '13:00'];
        $rows[] = (object) ['work_date' => '2026-10-05', 'shift_start' => '09:00', 'shift_end' => '17:00'];
        $rows[] = (object) ['work_date' => '2026-10-06', 'work_type' => '有休', 'shift_start' => '09:00', 'shift_end' => '17:00'];
        $rows[] = (object) ['work_date' => '2026-09-26', 'change_scheduled' => 99];
        $rows[] = (object) ['work_date' => '2026-11-01', 'change_scheduled' => 99];
        $result = $method->invoke($service, $rows, new \DateTimeImmutable('2026-09-27'), new \DateTimeImmutable('2026-10-31'));
        self::assertCount(5, $result);
        self::assertSame(['start' => '2026-09-27', 'end' => '2026-10-03', 'hours' => 42.0, 'over_40' => 2.0], $result[0]);
        self::assertSame(12.0, $result[1]['hours']);
        self::assertSame(0.0, $result[1]['over_40']);
        self::assertSame(0.0, $result[4]['hours']);
    }

    public function test_exactly_forty_hours_has_no_excess_and_multiple_cards_are_added(): void
    {
        $service = new AttendanceV2MonthlySummaryService();
        $method = new \ReflectionMethod($service, 'weeklySummaryForRows');
        $result = $method->invoke($service, [
            (object) ['work_date' => '2026-10-04', 'change_scheduled' => 20],
            (object) ['work_date' => '2026-10-04', 'change_scheduled' => 20],
        ], new \DateTimeImmutable('2026-10-04'), new \DateTimeImmutable('2026-10-10'));
        self::assertSame(40.0, $result[0]['hours']);
        self::assertSame(0.0, $result[0]['over_40']);
        self::assertSame([], $service->weeklySummaryForTimeCardKeys([], 2026, 10));
    }

    public function test_shift_warning_uses_planned_hours_instead_of_actual_or_overtime(): void
    {
        $service = new AttendanceV2MonthlySummaryService();
        $method = new \ReflectionMethod($service, 'weeklySummaryForRows');
        $rows = [];
        foreach (range(4, 9) as $day) {
            $rows[] = (object) ['work_date' => sprintf('2026-10-%02d', $day), 'shift_start' => '09:00', 'shift_end' => '16:00', 'change_scheduled' => 4, 'overtime' => 3];
        }
        $start = new \DateTimeImmutable('2026-10-04');
        $end = new \DateTimeImmutable('2026-10-10');
        $actual = $method->invoke($service, $rows, $start, $end);
        $shift = $method->invoke($service, $rows, $start, $end, true);
        self::assertSame(24.0, $actual[0]['hours']);
        self::assertSame(42.0, $shift[0]['hours']);
        self::assertSame(2.0, $shift[0]['over_40']);
    }
}
