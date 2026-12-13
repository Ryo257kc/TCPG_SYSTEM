<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShiftWeeklyWarningDisplayTest extends TestCase
{
    private function renderShift(bool $excess): string
    {
        DB::shouldReceive('connection')->never();
        return view('staff_portal.office.attendance.index', [
            'displayName' => 'テスト', 'selectedMonth' => '2026-10',
            'selectedStaffId' => '069', 'selectedStaffName' => 'テスト',
            'staffOptions' => [], 'storeOptions' => [], 'rowCount' => 2,
            'showPunchColumns' => false, 'isSelfOnly' => true,
            'updateRouteName' => 'admin.shift.inline_update',
            'hasWeeklyShiftExcess' => $excess,
            'errors' => new \Illuminate\Support\ViewErrorBag(),
            'rows' => array_map(fn($id) => [
                'time_no' => $id, 'date_label' => '10/'.$id, 'holiday_category' => '',
                'shift_start' => '09:00', 'shift_exit' => '', 'shift_in_out' => '',
                'shift_end' => '17:00', 'shop_code' => '', 'shop_name' => '',
                'is_confirmed' => false, 'is_over_weekly_limit' => $excess && $id === 1,
            ], [1, 2]),
        ])->render();
    }

    public function test_only_exceeding_week_rows_are_colored_and_warning_is_short(): void
    {
        $html = $this->renderShift(true);
        self::assertStringContainsString('⚠ 週40h超の予定があります', $html);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        self::assertCount(1, $xpath->query('//tr[contains(@class,"shift-week-over-limit")]'));
        self::assertCount(2, $xpath->query('//form[contains(@class,"row-form")]'));
        self::assertStringNotContainsString('⚠ 週40h超の予定があります', $this->renderShift(false));
    }
}
