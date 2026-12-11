<?php

namespace App\Services\Admin\V2\YearEndAdjustment;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 明示的な再計算操作の保存処理。保険内訳と年調結果を同じトランザクションで確定する。 */
class YearEndRecalculationService
{
    public function __construct(
        private readonly YearEndCalculationService $calculation,
        private readonly YearEndInsuranceCalculationService $insurance,
    ) {}

    public function recalculate(int $applicationId): bool
    {
        return DB::connection('sqlsrv_payroll')->transaction(function () use ($applicationId): bool {
            $row = DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')
                ->where('nen_tyo_no', $applicationId)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ((int) ($row->edit_lock ?? 0) === 1) return false;
            $staffId = trim((string) ($row->staff_id ?? ''));
            $year = (int) \Carbon\Carbon::parse($row->year_end)->format('Y');
            abort_if($staffId === '' || $year < 2000 || $year > 2100, 404);
            $insurance = null;
            $spouseIncome = [];
            // Accessで確定した過年度の保険内訳・控除額は再作成しない。
            if ($year >= 2026) {
                $spouses = DB::connection('sqlsrv_payroll')->table('dbo.mx_fuyo')
                    ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
                    ->whereYear('registration_date', $year)
                    ->whereIn('fuyo_relationship', ['夫', '妻', '配偶者'])
                    ->lockForUpdate()->get(['fuyo_shunyu', 'deduction_target']);
                if ($spouses->count() > 1) {
                    throw ValidationException::withMessages(['spouse' => '対象年の配偶者が複数登録されています。扶養情報を確認してください。']);
                }
                $spouse = $spouses->first();
                if ($spouse !== null && (string) $spouse->deduction_target === '1') {
                    $income = str_replace(',', '', (string) ($spouse->fuyo_shunyu ?? ''));
                    if ($income === '' || !is_numeric($income) || (float) $income < 0) {
                        throw ValidationException::withMessages(['fuyo_shunyu' => '控除対象配偶者の給与年収が未設定または不正です。扶養情報の年間収入見込みを確認してください。']);
                    }
                    $spouseIncome = ['haigu_shotoku' => $this->calculation->salaryIncomeAfterDeduction((float) $income, $year)];
                    $row = (object) array_replace((array) $row, $spouseIncome);
                }
                $rows = DB::connection('sqlsrv_payroll')->table('dbo.mx_hoken')
                    ->whereRaw('LTRIM(RTRIM(insurance_staff_no)) = ?', [$staffId])
                    ->whereYear('insurance_year', $year)->lockForUpdate()->get()->map(static fn($item): array => (array) $item)->all();
                $insurance = $this->insurance->calculate($rows, $year, $this->calculation->hasDependentUnder23($staffId, $year));
                $row = (object) array_replace((array) $row, $insurance['deductions']);
            }
            $payload = $this->calculation->calculateYearEndPayload($row, $staffId, $year);
            $payload = array_replace($payload, $spouseIncome);
            if ($insurance !== null) {
                $existing = DB::connection('sqlsrv_payroll')->table('dbo.mx_deduction_shou')
                    ->where('nen_tyo_no', $applicationId)->lockForUpdate()->get();
                if ($existing->count() > 1) {
                    throw ValidationException::withMessages(['insurance' => '保険料内訳が複数登録されています。内訳を確認してから再計算してください。']);
                }
                if ($existing->isEmpty()) {
                    DB::connection('sqlsrv_payroll')->table('dbo.mx_deduction_shou')->insert(['nen_tyo_no' => $applicationId] + $insurance['detail']);
                } else {
                    DB::connection('sqlsrv_payroll')->table('dbo.mx_deduction_shou')
                        ->where('deduction_shou_no', $existing->first()->deduction_shou_no)->update($insurance['detail']);
                }
                $payload = array_replace($payload, $insurance['deductions']);
            }
            DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')->where('nen_tyo_no', $applicationId)->update($payload);
            return true;
        }, 3);
    }
}
