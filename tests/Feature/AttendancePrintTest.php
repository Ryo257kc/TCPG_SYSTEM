<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\V2\AttendanceV2PrintController;
use App\Services\Admin\V2\Attendance\AttendanceV2StaffService;
use App\Services\Admin\V2\Attendance\AttendanceV2AttendanceStaffService;
use App\Services\Admin\V2\Attendance\AttendanceV2DailyTableItemBuilder;
use App\Services\Admin\V2\Attendance\AttendanceV2HolidayCategoryService;
use App\Services\Admin\V2\Attendance\AttendanceV2MonthlySummaryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class AttendancePrintTest extends TestCase
{
    private function preview(string $month, bool $existing): \Illuminate\View\View
    {
        DB::shouldReceive('connection')->never();
        $staff = ['staff_id' => 'TEST', 'staff_name' => 'テスト職員', 'company_name' => '会社', 'store_name' => '店舗'];
        $staffs = Mockery::mock(AttendanceV2StaffService::class);
        $staffs->shouldReceive('staffs')->once()->andReturn([$staff]);
        $attendance = Mockery::mock(AttendanceV2AttendanceStaffService::class);
        $attendance->shouldReceive('staffs')->once()->andReturn($existing ? [$staff + ['time_card_keys' => ['TEST', '旧名']]] : []);
        $builder = Mockery::mock(AttendanceV2DailyTableItemBuilder::class);
        $holidays = Mockery::mock(AttendanceV2HolidayCategoryService::class)->makePartial();
        $summary = Mockery::mock(AttendanceV2MonthlySummaryService::class)->makePartial();
        if ($existing) {
            $builder->shouldReceive('rows')->once()->with(['TEST', '旧名'], 2026, 10)->andReturn([
                ['date_label' => '10/1(木)', 'holiday_category' => '平日', 'attendance_category' => '有休', 'paid_leave_used' => '1', 'change_scheduled' => '', 'timecard_note' => '保存済の備考'],
            ]);
            $holidays->shouldNotReceive('calendarHolidayMap');
            $summary->shouldReceive('summaryForTimeCardKeys')->once()->with(['TEST', '旧名'], 2026, 10)->andReturn(array_replace($summary->emptySummary(), [
                'work_days' => 12, 'change_scheduled_total' => 96.5, 'paid_leave_days' => 1.5, 'absence_days' => 2.5,
                'shift_scheduled_total' => 100, 'overtime_total' => 3.5, 'late_early_time' => 0.5,
            ]));
        } else {
            $builder->shouldNotReceive('rows');
            $summary->shouldNotReceive('summaryForTimeCardKeys');
            $holidays->shouldReceive('calendarHolidayMap')->once()->andReturn([
                $month.'-12' => '祝日', $month.'-13' => '休日',
            ]);
        }
        return (new AttendanceV2PrintController())->index(
            Request::create('/admin/attendance/print', 'GET', ['month' => $month, 'staff_id' => 'TEST']),
            $staffs, $attendance, $builder, $holidays, $summary,
        );
    }

    public function test_uncreated_month_uses_calendar_without_creating_attendance(): void
    {
        $view = $this->preview('2026-10', false);
        $rows = $view->getData()['rows'];
        self::assertCount(31, $rows);
        self::assertSame('欠勤', $rows[0]['attendance_category']);
        self::assertSame('休日', $rows[3]['holiday_category']); // 日曜
        self::assertSame('祝日', $rows[11]['holiday_category']);
        self::assertSame('', $rows[11]['attendance_category']);
        self::assertSame('休日', $rows[12]['holiday_category']);
        self::assertTrue($view->getData()['calendarOnly']);
        self::assertSame(25.0, $view->getData()['summary']['absence_days']);
        self::assertSame(0.0, $view->getData()['summary']['work_days']);
        $html = $view->render();
        self::assertStringContainsString('印刷・PDF保存', $html);
        self::assertStringContainsString('A4 portrait', $html);
        self::assertStringContainsString('colspan="5">シフト', $html);
        self::assertStringContainsString('colspan="6">変更実績', $html);
        self::assertStringNotContainsString('>打刻<', $html);
        self::assertStringContainsString('class="holiday"', $html);
        self::assertStringNotContainsString('method="post"', $html);
    }

    public function test_existing_attendance_uses_shared_builder_without_absence_substitution(): void
    {
        $view = $this->preview('2026-10', true);
        self::assertFalse($view->getData()['calendarOnly']);
        self::assertCount(1, $view->getData()['rows']);
        $html = $view->render();
        self::assertStringNotContainsString('保存済の備考', $html);
        self::assertStringContainsString('有休', $html);
        self::assertStringContainsString('実働 96.5時間', $html);
        self::assertStringContainsString('時間外 3.5時間', $html);
        self::assertStringContainsString('>1.5日</td>', $html);
        self::assertStringContainsString('>2.5日</td>', $html);
        self::assertStringNotContainsString('<td>欠勤</td>', $html);
    }

    public function test_leap_month_generates_all_calendar_days(): void
    {
        self::assertCount(29, $this->preview('2028-02', false)->getData()['rows']);
    }

    public function test_print_route_requires_admin_authentication(): void
    {
        DB::shouldReceive('connection')->never();
        $route = app('router')->getRoutes()->getByName('admin.attendance.print');
        self::assertContains('admin.auth', $route->gatherMiddleware());
        $this->get('/admin/attendance/print')->assertRedirect('/admin/login');
    }
}
