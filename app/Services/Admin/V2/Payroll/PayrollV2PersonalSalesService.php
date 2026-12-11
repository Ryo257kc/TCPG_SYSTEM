<?php

namespace App\Services\Admin\V2\Payroll;

use Illuminate\Support\Facades\DB;

/** 個人別売上一覧と半期ランキングの共通集計。読取専用で給与への取込は実行しない。 */
class PayrollV2PersonalSalesService
{
    public function __construct(private readonly PayrollV2SalesImportService $salesImportService) {}

    public function monthly(int $salesYear, int $salesMonth, array $staffOptions): array
    {
        $payrollDate = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $salesYear, $salesMonth)))->modify('+1 month');
        $payrollYear = (int) $payrollDate->format('Y');
        $payrollMonth = (int) $payrollDate->format('n');
        $staffMap = [];
        foreach ($staffOptions as $staff) {
            $staffId = str_pad(trim((string) ($staff['staff_id'] ?? '')), 3, '0', STR_PAD_LEFT);
            if ($staffId === '') {
                continue;
            }

            $staffMap[$staffId] = [
                'staff_id' => $staffId,
                'staff_name' => trim((string) (($staff['staff_name'] ?? '') ?: ($staff['display_name_ja'] ?? ''))),
                'sakura_private' => 0.0,
                'sakura_insurance' => 0.0,
                'sakura_insurance_count' => 0,
                'sakura_private_count' => 0,
                'hinata_private' => 0.0,
                'hinata_insurance' => 0.0,
                'hinata_insurance_count' => 0,
                'hinata_private_count' => 0,
                'home_visit_count' => 0,
                'home_visit_sales' => 0.0,
            ];
        }

        $clinicRows = DB::connection('sqlsrv_dailyreport')
            ->table('dbo.T_患者名日報 as p')
            ->join('dbo.T_先生別日報 as d', 'p.患者No', '=', 'd.患者No_t')
            ->selectRaw("
            RIGHT('000' + LTRIM(RTRIM(CAST(d.[担当者ID] as nvarchar(20)))), 3) as staff_id,
            SUM(CASE WHEN d.[先生別外] = 0 AND p.[店舗] = N'さくら鍼灸整骨院' THEN ISNULL(d.[自費], 0) ELSE 0 END) as sakura_private,
            SUM(CASE WHEN d.[先生別外] = 0 AND p.[店舗] = N'さくら鍼灸整骨院' THEN ISNULL(d.[請求金額], 0) ELSE 0 END) as sakura_insurance,
            SUM(CASE WHEN (ISNULL(d.[請求金額], 0) + ISNULL(d.[保険負担], 0)) <> 0 AND p.[店舗] = N'さくら鍼灸整骨院' THEN 1 ELSE 0 END) as sakura_insurance_count,
            SUM(CASE WHEN p.[割合] = N'自' AND p.[店舗] = N'さくら鍼灸整骨院' THEN 1 ELSE 0 END) as sakura_private_count,
            SUM(CASE WHEN d.[先生別外] = 0 AND p.[店舗] = N'ひなた鍼灸整骨院' THEN ISNULL(d.[自費], 0) ELSE 0 END) as hinata_private,
            SUM(CASE WHEN d.[先生別外] = 0 AND p.[店舗] = N'ひなた鍼灸整骨院' THEN ISNULL(d.[請求金額], 0) ELSE 0 END) as hinata_insurance,
            SUM(CASE WHEN (ISNULL(d.[請求金額], 0) + ISNULL(d.[保険負担], 0)) <> 0 AND p.[店舗] = N'ひなた鍼灸整骨院' THEN 1 ELSE 0 END) as hinata_insurance_count,
            SUM(CASE WHEN p.[割合] = N'自' AND p.[店舗] = N'ひなた鍼灸整骨院' THEN 1 ELSE 0 END) as hinata_private_count
        ")
            ->whereRaw('YEAR(p.[日付]) = ?', [$salesYear])
            ->whereRaw('MONTH(p.[日付]) = ?', [$salesMonth])
            ->groupByRaw("RIGHT('000' + LTRIM(RTRIM(CAST(d.[担当者ID] as nvarchar(20)))), 3)")
            ->get();

        foreach ($clinicRows as $clinicRow) {
            $staffId = trim((string) ($clinicRow->staff_id ?? ''));
            if ($staffId === '') {
                continue;
            }

            if (!isset($staffMap[$staffId])) {
                $staffMap[$staffId] = [
                    'staff_id' => $staffId,
                    'staff_name' => '',
                    'sakura_private' => 0.0,
                    'sakura_insurance' => 0.0,
                    'sakura_insurance_count' => 0,
                    'sakura_private_count' => 0,
                    'hinata_private' => 0.0,
                    'hinata_insurance' => 0.0,
                    'hinata_insurance_count' => 0,
                    'hinata_private_count' => 0,
                    'home_visit_count' => 0,
                    'home_visit_sales' => 0.0,
                ];
            }

            $staffMap[$staffId]['sakura_private'] = $this->num($clinicRow->sakura_private ?? 0);
            $staffMap[$staffId]['sakura_insurance'] = $this->num($clinicRow->sakura_insurance ?? 0);
            $staffMap[$staffId]['sakura_insurance_count'] = (int) $this->num($clinicRow->sakura_insurance_count ?? 0);
            $staffMap[$staffId]['sakura_private_count'] = (int) $this->num($clinicRow->sakura_private_count ?? 0);
            $staffMap[$staffId]['hinata_private'] = $this->num($clinicRow->hinata_private ?? 0);
            $staffMap[$staffId]['hinata_insurance'] = $this->num($clinicRow->hinata_insurance ?? 0);
            $staffMap[$staffId]['hinata_insurance_count'] = (int) $this->num($clinicRow->hinata_insurance_count ?? 0);
            $staffMap[$staffId]['hinata_private_count'] = (int) $this->num($clinicRow->hinata_private_count ?? 0);
        }

        foreach ($this->salesImportService->totalsByStaff(array_keys($staffMap), $payrollYear, $payrollMonth) as $homeVisitRow) {
            $staffId = str_pad(trim((string) ($homeVisitRow['staff_id'] ?? '')), 3, '0', STR_PAD_LEFT);
            if ($staffId === '' || !isset($staffMap[$staffId])) {
                continue;
            }

            $staffMap[$staffId]['home_visit_count'] = (int) ($homeVisitRow['people_count'] ?? 0);
            $staffMap[$staffId]['home_visit_sales'] = $this->salesImportService->homeVisitSalesTotal($homeVisitRow);
        }

        $rows = [];
        foreach ($staffMap as $row) {
            $storeInsuranceTotal = $row['sakura_insurance'] + $row['hinata_insurance'];
            $storePrivateTotal = $row['sakura_private'] + $row['hinata_private'];
            $storeSalesTotal = $storeInsuranceTotal + $storePrivateTotal;
            $salesTotal = $storeSalesTotal + $row['home_visit_sales'];

            if (
                abs($salesTotal) < 0.0000001
                && $row['sakura_insurance_count'] === 0
                && $row['sakura_private_count'] === 0
                && $row['hinata_insurance_count'] === 0
                && $row['hinata_private_count'] === 0
            ) {
                continue;
            }

            $row['store_insurance_total'] = $storeInsuranceTotal;
            $row['store_private_total'] = $storePrivateTotal;
            $row['store_sales_total'] = $storeSalesTotal;
            $row['sales_total'] = $salesTotal;
            $rows[] = $row;
        }

        usort($rows, static fn(array $a, array $b): int => $b['sales_total'] <=> $a['sales_total']);

        $totals = [];
        foreach (['sakura_private', 'sakura_insurance', 'sakura_insurance_count', 'sakura_private_count', 'hinata_private', 'hinata_insurance', 'hinata_insurance_count', 'hinata_private_count', 'store_insurance_total', 'store_private_total', 'home_visit_count', 'home_visit_sales', 'sales_total'] as $key) {
            $totals[$key] = array_sum(array_map(static fn(array $row): float|int => $row[$key], $rows));
        }

        return compact('rows', 'totals');
    }

    public function halfYear(int $year, string $half, array $staffOptions): array
    {
        $start = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $half === 'first' ? 4 : 10));
        $months = [];
        $staffs = [];
        $divisions = [];
        foreach ($staffOptions as $staff) {
            $id = str_pad(trim((string) ($staff['staff_id'] ?? '')), 3, '0', STR_PAD_LEFT);
            $divisions[$id] = trim((string) ($staff['division'] ?? ''));
        }
        for ($index = 0; $index < 6; $index++) {
            $date = $start->modify('+'.$index.' months');
            $key = $date->format('Y-m');
            $months[] = ['key' => $key, 'label' => $date->format('n').'月'];
            foreach ($this->monthly((int) $date->format('Y'), (int) $date->format('n'), $staffOptions)['rows'] as $row) {
                $id = $row['staff_id'];
                $staffs[$id] ??= ['staff_id' => $id, 'staff_name' => $row['staff_name'], 'division' => $divisions[$id] ?? '', 'months' => [], 'total' => 0.0];
                // ランキングは各人・各月で千円未満を切り捨ててから合算する。
                // 月次個人別売上一覧の円単位の値は変更しない。
                $amount = (int) ((float) $row['sales_total'] / 1000) * 1000;
                $staffs[$id]['months'][$key] = $amount;
                $staffs[$id]['total'] += $amount;
            }
        }
        $rows = array_values($staffs);
        usort($rows, static fn(array $a, array $b): int => ($b['total'] <=> $a['total']) ?: strcmp((string) $a['staff_id'], (string) $b['staff_id']));
        $totals = [];
        foreach ($months as $month) {
            $totals[$month['key']] = array_sum(array_map(static fn(array $row): float => $row['months'][$month['key']] ?? 0.0, $rows));
        }
        return ['rows' => $rows, 'months' => $months, 'totals' => $totals, 'total' => array_sum(array_column($rows, 'total'))];
    }

    private function num(mixed $value): float
    {
        if ($value === null) {
            return 0.0;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return 0.0;
        }

        $text = str_replace([',', ' '], '', $text);
        return is_numeric($text) ? (float) $text : 0.0;
    }
}
