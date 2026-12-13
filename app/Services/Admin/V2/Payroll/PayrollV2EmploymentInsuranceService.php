<?php

namespace App\Services\Admin\V2\Payroll;

use App\Support\InsuranceAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PayrollV2EmploymentInsuranceService
{
    public function __construct(
        private readonly PayrollV2BonusSocialInsuranceService $bonusSocialInsuranceService,
    ) {}

    /**
     * 月給の雇用保険・会社負担分を計算する正本。
     *
     * このサービスは雇用保険系の項目だけを更新する。
     * 呼び出し元は更新後に PayrollV2UpdateService::refreshTotals() を通して控除合計を作り直す。
     */
    public function recalculate(string $staffId, int $year, int $month): int
    {
        $staffId = trim($staffId);
        if ($staffId === '' || $year < 2000 || $month < 1 || $month > 12) {
            return 0;
        }

        $conn = DB::connection('sqlsrv_payroll');

        $current = $conn->table('dbo.mx_kyuyo_shou')
            ->where('bonus', 0)
            ->whereRaw('YEAR([supply_month]) = ?', [$year])
            ->whereRaw('MONTH([supply_month]) = ?', [$month])
            ->whereRaw('LTRIM(RTRIM([kyuyo_staff_id])) = ?', [$staffId])
            ->orderByDesc('kyuyo_sho_no')
            ->first();

        if (!$current || !isset($current->kyuyo_sho_no)) {
            return 0;
        }

        $firstDay = sprintf('%04d-%02d-01 00:00:00', $year, $month);
        $staff = DB::connection('sqlsrv')
            ->table('dbo.mx_staffs')
            ->whereRaw('LTRIM(RTRIM([staff_id])) = ?', [$staffId])
            ->first(['staff_division', 'koyou', 'syaho', 'section']);

        $companyId = $this->resolveCompanyId(trim((string) ($current->section ?? '')));

        $rouhoQuery = $conn->table('dbo.mx_rouho')
            ->whereNotNull('rou_apply_date')
            ->where('rou_apply_date', '<=', $firstDay);
        if ($companyId !== '' && $this->hasPayrollColumn('mx_rouho', 'office_no')) {
            $rouhoQuery->whereRaw('LTRIM(RTRIM(CAST(office_no AS nvarchar(50)))) = ?', [$companyId]);
        }
        $rouho = $rouhoQuery
            ->orderByDesc('rou_apply_date')
            ->first();

        $syahoQuery = $conn->table('dbo.mx_syaho')
            ->whereNotNull('jidou_apply_date')
            ->where('jidou_apply_date', '<=', $firstDay);
        if ($companyId !== '' && $this->hasPayrollColumn('mx_syaho', 'office_no')) {
            $syahoQuery->whereRaw('LTRIM(RTRIM(CAST(office_no AS nvarchar(50)))) = ?', [$companyId]);
        }
        $syaho = $syahoQuery
            ->orderByDesc('jidou_apply_date')
            ->first(['jidou_rate']);

        $rouhoRow = (array) ($rouho ?? []);
        $generalSt = (float) ($rouhoRow['general_st'] ?? 0);
        $generalOf = (float) ($rouhoRow['general_of'] ?? 0);
        $rousaiRitu = $this->pickFirstNumericValue($rouhoRow, [
            'rousai_ritu',
            'rousai_rate',
            'rousai',
            'rousai_general',
            'general_rousai',
        ]);
        $jidouRitu = (float) ($syaho->jidou_rate ?? 0);
        $target = (float) ($current->rouho_target_sum ?? 0);

        $staffShahoRows = $conn->table('dbo.mx_staff_shou')
            ->whereRaw('LTRIM(RTRIM([staff_id])) = ?', [$staffId])
            ->orderByDesc('raise_year')
            ->get()
            ->map(static fn($row): array => (array) $row)
            ->all();
        $staffShaho = $this->pickStaffShahoByMonth($staffShahoRows, $year, $month);

        $division = trim((string) ($staff->staff_division ?? ''));
        $hasKoyou = ((int) ($staff->koyou ?? 0)) === 1;
        if (str_contains($division, '業務委託')) {
            return $conn->table('dbo.mx_kyuyo_shou')
                ->where('kyuyo_sho_no', (int) $current->kyuyo_sho_no)
                ->update([
                    'koyou' => 0,
                    'koyou_office' => 0,
                    'jidou_office' => 0,
                    'rousai_office' => 0,
                ]);
        }

        // 要確認：以前はstaffId==='001'も決め打ちで除外していたが、koyouフラグで
        // 既に正しく除外されている（001は役員でkoyou=0）ため冗長と判明し、
        // ユーザー承認済みで削除（2026-08-15）。
        // 「保育事業部」「鍼灸整骨院」を含むdivisionの除外も同様に根拠不明のハードコードと判明
        // （実在するstaff_divisionの値に一致するものが無く、ユーザーも使った覚えが無いとのこと）。
        // ユーザー承認済みで削除（2026-08-23）。
        $isExcluded = !$hasKoyou;

        $koyou = 0;
        $koyouOffice = 0;
        if (!$isExcluded && $generalSt > 0 && $target > 0) {
            $koyou = $this->roundInsuranceAmount($target * ($generalSt / 1000.0));
        }
        if (!$isExcluded && ($generalOf + $generalSt) > 0 && $target > 0) {
            $total = $this->roundInsuranceAmount($target * (($generalOf + $generalSt) / 1000.0));
            $koyouOffice = max(0, $total - $koyou);
        }

        $jidouBase = $this->pickFirstNumericValue($staffShaho, [
            'kounen_monthly_amo',
            'kounen_h',
            'kounen',
        ]);
        // 要確認：jidou_rateは%表記（例：0.36=0.36%）なので÷100が正しいが、
        // 以前は÷1000になっており児童手当拠出金が本来の1/10で保存されていた。
        // 賞与用のjidou_shoyo（%×10で保存、÷1000用）と桁が違うことをmx_syahoの
        // 実データで確認した上で修正（2026-08-17）。
        //
        // 丸めは floor。2026-08-17時点では会社負担一覧側に合わせてceilにしていたが、
        // 2026-09-17に社保納付告知書の実額と突き合わせた結果floorが正しいと判明し、
        // PayrollV2SocialInsuranceAmountService と PayrollV2BonusSocialInsuranceService の
        // officeInsuranceAmount() は floor へ修正済み。保存side であるここだけ ceil のまま
        // 取り残されており、再計算のたびに1円多い値が書き込まれていた
        // （2026-10-13、ユーザー報告。例：厚年標準88,000円×0.36%=316.8 → ceil 317 / floor 316。
        // 以前316へ手修正した行が再計算で317に戻る状態だった）。
        $jidouOffice = (int) ($staff->syaho ?? 0) === 1
            ? InsuranceAmount::officeShare($jidouBase, $jidouRitu) : 0;

        $rousaiBase = floor($target / 1000.0) * 1000.0;
        // 要確認：以前は店舗コード003だけ労災料率を3.5固定で上書きしていたが、根拠不明の
        // ハードコードだったためユーザー承認済みで削除（2026-08-15）。他店舗と同じく
        // mx_rouhoから適用日ベースで引いた$rousaiRituをそのまま使う。
        $rousaiRate = $rousaiRitu;
        $rousaiOffice = ($rousaiRate > 0 && $rousaiBase > 0)
            ? (int) floor($rousaiBase * ($rousaiRate / 1000.0))
            : 0;

        return $conn->table('dbo.mx_kyuyo_shou')
            ->where('kyuyo_sho_no', (int) $current->kyuyo_sho_no)
            ->update([
                'koyou' => $koyou,
                'koyou_office' => $koyouOffice,
                'jidou_office' => $jidouOffice,
                'rousai_office' => $rousaiOffice,
            ]);
    }

    /**
     * 賞与の雇用保険・会社負担分を計算する正本。
     *
     * 賞与側もこのサービスでは雇用保険系の項目だけを更新する。
     */
    public function recalculateBonus(string $staffId, string $paymentDate): int
    {
        $staffId = trim($staffId);
        $paymentDate = trim($paymentDate);
        if ($staffId === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate) !== 1) {
            return 0;
        }

        $conn = DB::connection('sqlsrv_payroll');

        $current = $conn->table('dbo.mx_kyuyo_shou')
            ->where('bonus', 1)
            ->whereRaw('CONVERT(date, [supply_month]) = ?', [$paymentDate])
            ->whereRaw('LTRIM(RTRIM([kyuyo_staff_id])) = ?', [$staffId])
            ->orderByDesc('kyuyo_sho_no')
            ->first();

        if (!$current || !isset($current->kyuyo_sho_no)) {
            return 0;
        }

        $staff = DB::connection('sqlsrv')
            ->table('dbo.mx_staffs')
            ->whereRaw('LTRIM(RTRIM([staff_id])) = ?', [$staffId])
            ->first(['staff_division', 'koyou', 'section']);

        $companyId = $this->resolveCompanyId(trim((string) ($current->section ?? '')));

        $paymentDateNext = date('Y-m-d 00:00:00', strtotime($paymentDate . ' +1 day'));

        $rouhoQuery = $conn->table('dbo.mx_rouho')
            ->whereNotNull('rou_apply_date')
            ->where('rou_apply_date', '<', $paymentDateNext);
        if ($companyId !== '' && $this->hasPayrollColumn('mx_rouho', 'office_no')) {
            $rouhoQuery->whereRaw('LTRIM(RTRIM(CAST(office_no AS nvarchar(50)))) = ?', [$companyId]);
        }
        $rouho = $rouhoQuery
            ->orderByDesc('rou_apply_date')
            ->first();

        $syahoQuery = $conn->table('dbo.mx_syaho')
            ->whereNotNull('jidou_apply_date')
            ->where('jidou_apply_date', '<', $paymentDateNext);
        if ($companyId !== '' && $this->hasPayrollColumn('mx_syaho', 'office_no')) {
            $syahoQuery->whereRaw('LTRIM(RTRIM(CAST(office_no AS nvarchar(50)))) = ?', [$companyId]);
        }
        $syaho = $syahoQuery
            ->orderByDesc('jidou_apply_date')
            ->first(['jidou_shoyo']);

        $rouhoRow = (array) ($rouho ?? []);
        $generalSt = (float) ($rouhoRow['general_st'] ?? 0);
        $generalOf = (float) ($rouhoRow['general_of'] ?? 0);
        $rousaiRitu = $this->pickFirstNumericValue($rouhoRow, [
            'rousai_ritu',
            'rousai_rate',
            'rousai',
            'rousai_general',
            'general_rousai',
        ]);
        $jidouRitu = (float) ($syaho->jidou_shoyo ?? 0);
        $target = (float) ($current->rouho_target_sum ?? 0);

        $staffShahoRows = $conn->table('dbo.mx_staff_shou')
            ->whereRaw('LTRIM(RTRIM([staff_id])) = ?', [$staffId])
            ->orderByDesc('raise_year')
            ->get()
            ->map(static fn($row): array => (array) $row)
            ->all();
        $year = (int) substr($paymentDate, 0, 4);
        $month = (int) substr($paymentDate, 5, 2);
        $staffShaho = $this->pickStaffShahoByMonth($staffShahoRows, $year, $month);

        $division = trim((string) ($staff->staff_division ?? ''));
        $hasKoyou = ((int) ($staff->koyou ?? 0)) === 1;
        if (str_contains($division, '業務委託')) {
            return $conn->table('dbo.mx_kyuyo_shou')
                ->where('kyuyo_sho_no', (int) $current->kyuyo_sho_no)
                ->update([
                    'koyou' => 0,
                    'koyou_office' => 0,
                    'jidou_office' => 0,
                    'rousai_office' => 0,
                ]);
        }

        // 要確認：ここもstaffId==='001'の決め打ちがあったが、koyouフラグで既に正しく
        // 除外されるため冗長と判明し、ユーザー承認済みで削除（2026-08-15）。
        // 「保育事業部」「鍼灸整骨院」を含むdivisionの除外も、recalculate()と同じく
        // 根拠不明のハードコード（実在するstaff_divisionに一致するものが無く、
        // ユーザーも使った覚えが無いとのこと）と判明。ユーザー承認済みで削除（2026-08-23）。
        $isExcluded = !$hasKoyou;

        $koyou = 0;
        $koyouOffice = 0;
        if (!$isExcluded && $generalSt > 0 && $target > 0) {
            $koyou = $this->roundInsuranceAmount($target * ($generalSt / 1000.0));
        }
        if (!$isExcluded && ($generalOf + $generalSt) > 0 && $target > 0) {
            $total = $this->roundInsuranceAmount($target * (($generalOf + $generalSt) / 1000.0));
            $koyouOffice = max(0, $total - $koyou);
        }

        // 要確認：児童手当拠出金は厚生年金と同じ標準賞与額（同月累計150万円上限）が
        // 基礎になるはずが、以前は雇用保険と同じ上限なしのrouho_target_sumを使っていた。
        // PayrollV2BonusSocialInsuranceServiceの上限判定（resolveTargetStandards）を
        // 共有し、厚年の対象標準額と揃える（2026-08-17）。
        $gross = (float) ($current->bonus_amo ?? 0);
        $currentStandard = floor($gross / 1000.0) * 1000.0;
        $targets = $this->bonusSocialInsuranceService->resolveTargetStandards(
            $staffId,
            (int) $current->kyuyo_sho_no,
            $paymentDate,
            $currentStandard
        );
        $jidouBase = $targets['kounen_target_standard'];
        // 丸めは月給側と同じくfloor。2026-09-17に社保納付告知書と突き合わせてfloorが正しいと
        // 判明し他サービスは修正済みだったが、保存sideのここはceilのまま残っていた
        // （2026-10-13、再計算で値がズレるとのユーザー報告で発覚）。
        // ※÷1000なのは賞与用のjidou_shoyoが%×10で保存されているため（月給のjidou_rateは%表記で÷100）。
        // jidou_shoyoは%×10で保存されているため、÷10して%に揃えてから共通部品へ渡す
        // （月給のjidou_rateは%表記なのでそのまま）。丸めはInsuranceAmount側でfloor。
        // 変換で誤差が出ないことは実在料率6種×標準賞与額1,500通りで差0件を確認済み。
        $jidouOffice = InsuranceAmount::officeShare($jidouBase, $jidouRitu / 10.0);

        $rousaiBase = floor($target / 1000.0) * 1000.0;
        // 要確認：以前は店舗コード003だけ労災料率を3.5固定で上書きしていたが、根拠不明の
        // ハードコードだったためユーザー承認済みで削除（2026-08-15）。他店舗と同じく
        // mx_rouhoから適用日ベースで引いた$rousaiRituをそのまま使う。
        $rousaiRate = $rousaiRitu;
        $rousaiOffice = ($rousaiRate > 0 && $rousaiBase > 0)
            ? (int) floor($rousaiBase * ($rousaiRate / 1000.0))
            : 0;

        return $conn->table('dbo.mx_kyuyo_shou')
            ->where('kyuyo_sho_no', (int) $current->kyuyo_sho_no)
            ->update([
                'koyou' => $koyou,
                'koyou_office' => $koyouOffice,
                'jidou_office' => $jidouOffice,
                'rousai_office' => $rousaiOffice,
            ]);
    }

    private function roundInsuranceAmount(float $raw): int
    {
        $floor = (int) floor($raw);
        $fraction = $raw - $floor;

        return $fraction <= 0.5 ? $floor : (int) round($raw, 0, PHP_ROUND_HALF_UP);
    }

    private function hasPayrollColumn(string $table, string $column): bool
    {
        return Schema::connection('sqlsrv_payroll')->hasColumn($table, $column)
            || Schema::connection('sqlsrv_payroll')->hasColumn('dbo.' . $table, $column);
    }

    /**
     * @param string $section 給与レコード作成時点で焼き付けたmx_kyuyo_shou.section（あれば優先）。
     *   転籍後に古い月を再計算しても、その月時点の会社で計算されるようにするため、
     *   常に今のmx_staffs.sectionへフォールバックしない。
     */
    private function resolveCompanyId(string $section): string
    {
        if ($section === '') {
            return '';
        }

        return trim((string) (DB::connection('sqlsrv')
            ->table('dbo.mx_stores')
            ->where('store_code', $section)
            ->value('company_id') ?? ''));
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $keys
     */
    private function pickFirstNumericValue(array $row, array $keys): float
    {
        foreach ($keys as $key) {
            $value = $row[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return 0.0;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function pickStaffShahoByMonth(array $rows, int $year, int $month): array
    {
        if ($rows === []) {
            return [];
        }

        $targetSep = $this->targetSeptember($year, $month);
        if ($targetSep === null) {
            return $rows[0];
        }

        $anchor = null;
        foreach ($rows as $row) {
            $date = $this->toDate($row['raise_year'] ?? null);
            if ($date === null) {
                continue;
            }

            if ((int) $date->format('Y') === (int) $targetSep->format('Y') && (int) $date->format('n') === 9) {
                return $row;
            }

            if ($date->format('Y-m-d') <= $targetSep->format('Y-m-d')) {
                $anchor = $row;
                break;
            }
        }

        return $anchor ?? $rows[0];
    }

    private function targetSeptember(int $year, int $month): ?\DateTimeImmutable
    {
        if ($year < 2000 || $month < 1 || $month > 12) {
            return null;
        }

        $targetYear = $month >= 10 ? $year : ($year - 1);

        return new \DateTimeImmutable(sprintf('%04d-09-30', $targetYear));
    }

    private function toDate(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        $timestamp = strtotime($text);
        if ($timestamp === false) {
            return null;
        }

        return (new \DateTimeImmutable())->setTimestamp($timestamp);
    }
}
