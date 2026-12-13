<?php

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Services\Admin\V2\Attendance\AttendanceV2StaffService;
use App\Services\Admin\V2\Attendance\AttendanceV2AttendanceStaffService;
use App\Services\Admin\V2\Attendance\AttendanceV2DailyTableItemBuilder;
use App\Services\Admin\V2\Attendance\AttendanceV2HolidayCategoryService;
use App\Services\Admin\V2\Attendance\AttendanceV2MonthlySummaryService;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

// 管理者向け勤怠票の読取専用プレビュー。勤怠・シフト・承認データは作成しない。
class AttendanceV2PrintController extends Controller
{
    public function index(Request $request, AttendanceV2StaffService $staffService,
        AttendanceV2AttendanceStaffService $attendanceStaffService,
        AttendanceV2DailyTableItemBuilder $builder,
        AttendanceV2HolidayCategoryService $holidayService,
        AttendanceV2MonthlySummaryService $summaryService): View
    {
        $input = $request->validate([
            'month' => ['nullable', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:2099-12'],
            'staff_id' => ['nullable', 'string', 'max:100'],
        ]);
        $month = $input['month'] ?? now()->format('Y-m');
        $start = new DateTimeImmutable($month.'-01');
        $year = (int) $start->format('Y');
        $monthNumber = (int) $start->format('n');
        $from = $start->format('Y-m-d');
        $to = $start->format('Y-m-t');
        $staffs = $staffService->staffs($from, $to, '');
        $staffId = trim($input['staff_id'] ?? '');
        $staff = collect($staffs)->firstWhere('staff_id', $staffId);
        abort_if($staffId !== '' && $staff === null, 404);
        $rows = [];
        $summary = $summaryService->emptySummary();
        $calendarOnly = false;
        if ($staff !== null) {
            $attendanceStaff = collect($attendanceStaffService->staffs($from, $to, ''))->firstWhere('staff_id', $staffId);
            $calendarOnly = $attendanceStaff === null;
            if (!$calendarOnly) {
                $rows = $builder->rows($attendanceStaff['time_card_keys'], $year, $monthNumber);
                $summary = $summaryService->summaryForTimeCardKeys($attendanceStaff['time_card_keys'], $year, $monthNumber);
            } else {
                $holidays = $holidayService->calendarHolidayMap($year, $monthNumber);
                for ($date = $start; $date->format('Y-m') === $month; $date = $date->modify('+1 day')) {
                    // 未作成月の帳票だけの区分。会社カレンダー優先、日曜は休日、それ以外は欠勤。
                    $category = $holidayService->resolve($date, $date->format('w') === '0' ? null : [
                        'source' => ['holiday_category' => AttendanceV2HolidayCategoryService::CATEGORY_WEEKDAY],
                    ], $holidays);
                    $isHoliday = in_array($category, ['休日', '祝日'], true);
                    $rows[] = [
                        'date_label' => $date->format('n/j').'('.['日', '月', '火', '水', '木', '金', '土'][(int) $date->format('w')].')',
                        'holiday_category' => $category, 'is_holiday' => $isHoliday ? '1' : '0',
                        'attendance_category' => $isHoliday ? '' : '欠勤',
                    ];
                    // 未作成月の帳票で表示した欠勤の件数のみ。給与用の集計・保存には渡さない。
                    if (!$isHoliday) {
                        $summary['absence_days'] += $category === AttendanceV2HolidayCategoryService::CATEGORY_HALF_DAY ? 0.5 : 1;
                    }
                }
            }
        }
        $shiftDays = count(array_filter($rows, static fn(array $row): bool => (float) ($row['shift_scheduled_hours'] ?? 0) > 0));
        $substituteDays = count(array_filter($rows, static fn(array $row): bool => ($row['attendance_category'] ?? '') === '振休'));
        return view('admin_v2.work.attendance.print', compact('month', 'staffId', 'staffs', 'staff', 'rows', 'calendarOnly', 'summary', 'shiftDays', 'substituteDays'));
    }
}
