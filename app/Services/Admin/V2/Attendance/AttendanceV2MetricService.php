<?php

namespace App\Services\Admin\V2\Attendance;

use Illuminate\Support\Facades\DB;

class AttendanceV2MetricService
{
    // 勤怠一覧の行へ月次集計を載せる表示用サービス。
    // 計算式は持たず、AttendanceV2MonthlySummaryService の結果をスタッフ単位にまとめるだけ。
    public function __construct(
        private readonly AttendanceV2PayrollTargetService $payrollTargetService,
        private readonly AttendanceV2MonthlySummaryService $monthlySummaryService,
    ) {}

    public function metricMap(int $year, int $month): array
    {
        // 勤怠一覧の数値は月次集計サービスを正とする。
        return $this->monthlySummaryService->summaryMapByTimeCardKey($year, $month);
    }

    public function categoryTimeMap(int $year, int $month): array
    {
        return [];
    }

    /** スタッフ側承認一覧と同じく、対象月の承認日時の有無をタイムカードキー単位で取得。 */
    public function managerApprovalMap(int $year, int $month): array
    {
        $rows = DB::connection('sqlsrv')->table('dbo.mx_time_cards')
            ->selectRaw('LTRIM(RTRIM(staff_name)) as time_card_key, MAX(CONVERT(varchar(19), manager_approval, 120)) as approved_at')
            ->whereYear('work_date', $year)->whereMonth('work_date', $month)
            ->groupByRaw('LTRIM(RTRIM(staff_name))')->get();
        $map = [];
        foreach ($rows as $row) {
            $map[trim((string) $row->time_card_key)] = trim((string) $row->approved_at) !== '';
        }
        return $map;
    }

    public function mergeRows(array $staffRows, array $metricMap, array $categoryTimeMap, string $selectedStaffId): array
    {
        $rows = [];

        foreach ($staffRows as $staff) {
            if ($selectedStaffId !== '' && $selectedStaffId !== $staff['staff_id']) {
                continue;
            }

            $metric = $this->emptyMetric();

            foreach ((array) ($staff['time_card_keys'] ?? []) as $timeCardKey) {
                $timeCardKey = trim((string) $timeCardKey);
                if ($timeCardKey === '' || !isset($metricMap[$timeCardKey])) {
                    continue;
                }

                $metric = $this->addMetric($metric, $metricMap[$timeCardKey]);
            }

            // 検算アラート：シフト-休み+残業+休出 が実働時間(change_scheduled_total)と
            // 一致するかどうか。本人申請の変更実績の入力ミスを見つけるための表示用（2026-08-17）。
            // 以前は「業務委託は残業が付かず、シフトも他スタッフと同じ意味を持たないため」と
            // 対象外にしていたが、それだと本物の入力ミス（staff035・2026年8月、-17.5時間の
            // 食い違い）まで見逃してしまっていた（2026-09-14発覚）。業務委託だけ実際に月ごとの
            // 差分を確認したところ、多くの月・多くのスタッフで0付近に収まっており
            // （2026年6月:2名2.5h/4h、7月:2名2h/2h、8月:1名-17.5h）、対象外にしたままだと
            // 逆に見逃しの方が実害として大きいと判断し、業務委託も対象に含める（2026-09-14）。
            $reconciliationDiff = $this->monthlySummaryService->reconciliationDiff($metric);

            $rows[] = [
                'staff_id' => $staff['staff_id'],
                'staff_name' => $staff['staff_name'],
                'division' => $staff['division'],
                'store_name' => $staff['store_name'],
                'company_name' => $staff['company_name'],
                'metrics' => $metric,
                'reconciliation_diff' => $reconciliationDiff,
                'reconciliation_mismatch' => abs($reconciliationDiff) > 0.05,
            ];
        }

        return $rows;
    }

    private function emptyMetric(): array
    {
        return $this->monthlySummaryService->emptySummary();
    }

    private function addMetric(array $base, array $add): array
    {
        // 複数タイムカードキーの合算も月次集計サービスの合算ルールを使う。
        return $this->monthlySummaryService->addSummaries($base, $add);
    }
}
