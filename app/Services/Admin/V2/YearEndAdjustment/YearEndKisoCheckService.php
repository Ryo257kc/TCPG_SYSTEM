<?php

namespace App\Services\Admin\V2\YearEndAdjustment;

/** 基礎控除等申告書のチェック位置。保存済みの計算区分・適用理由のみを使用し、DB更新しない。 */
class YearEndKisoCheckService
{
    public function __construct(private readonly YearEndCalculationService $calculation) {}

    public function marks(array $nenTyo, ?array $spouse, int $targetYear, int $templateYear): array
    {
        // 令和7年の調整済み出力、未検証の将来様式には令和8年の位置を流用しない。
        if ($templateYear !== 2026 || !in_array($targetYear, [2026, 2027], true)) return [];
        $marks = [];
        $label = trim((string) ($nenTyo['kiso_bunrui'] ?? ''));
        if ($label !== '') {
            // 計算の正本が返す区分を使用。同額・同じA/B/Cが続く区分を帳票の1行へまとめる。
            $groups = [];
            $previous = null;
            foreach ($this->calculation->kisoBracketOptions($targetYear) as $option) {
                $signature = $option['amount'].':'.$option['symbol'];
                if ($signature !== $previous) $groups[] = [];
                $groups[count($groups) - 1][] = $option['label'];
                $previous = $signature;
            }
            $ys = [82.42, 87.00, 91.77, 96.62, 101.38, 106.32, 110.82, 115.67, 120.43];
            foreach ($groups as $index => $labels) {
                if (in_array($label, $labels, true) && isset($ys[$index])) {
                    $marks[] = ['kind' => 'basic', 'x' => 30.12, 'y' => $ys[$index]];
                    break;
                }
            }
        }
        // 配偶者の区分は、配偶者行と保存済みの控除額の両方で適用を確認する。
        $index = $this->spouseCategoryIndex($nenTyo, $spouse, $targetYear);
        if ($index !== null) $marks[] = ['kind' => 'spouse', 'x' => 215.17, 'y' => [72.76, 81.64, 88.22, 93.99][$index]];
        // 適用要件は保存された選択肢を転記。給与収入850万円以下は申告不要のため描かない。
        if ($this->number($nenTyo['bonus_kyuyo_sum'] ?? 0) > 8500000) {
            $reason = trim((string) ($nenTyo['tyosei_koujyo_select'] ?? ''));
            $ys = [
                '本人が特別障害者' => 183.44,
                '同一生計配偶者が特別障害者' => 188.09,
                '扶養親族が特別障害者' => 192.73,
                '扶養親族が23歳未満' => 197.38,
            ];
            if (isset($ys[$reason])) $marks[] = ['kind' => 'adjustment', 'x' => 27.90, 'y' => $ys[$reason]];
        }
        return $marks;
    }

    /** 区分Ⅱは本人の区分Ⅰとは別。チェック位置と同じ配偶者判定から表示する。 */
    public function spouseCategorySymbol(array $nenTyo, ?array $spouse, int $targetYear): string
    {
        $index = $this->spouseCategoryIndex($nenTyo, $spouse, $targetYear);
        return $index === null ? '' : ['①', '②', '③', '④'][$index];
    }

    private function spouseCategoryIndex(array $nenTyo, ?array $spouse, int $targetYear): ?int
    {
        if (!in_array($targetYear, [2025, 2026, 2027], true)) return null;
        $deduction = $this->number($nenTyo['haigu_deduction'] ?? 0) + $this->number($nenTyo['haigu_toku_deduction'] ?? 0);
        if ($spouse === null || (int) ($spouse['deduction_target'] ?? 0) !== 1 || $deduction <= 0 || !isset($nenTyo['haigu_shotoku'])) return null;
        $rawIncome = str_replace(',', '', (string) $nenTyo['haigu_shotoku']);
        if (!is_numeric($rawIncome) || (float) $rawIncome < 0) return null;
        $income = (float) $rawIncome;
        if ($income <= ($targetYear >= 2026 ? 620000 : 580000)) {
            $birthday = str_replace('/', '-', substr(trim((string) ($spouse['fuyo_birthday'] ?? '')), 0, 10));
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthday, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || $birthday > $targetYear.'-12-31') return null;
            return $birthday <= sprintf('%04d-01-01', $targetYear - 69) ? 0 : 1;
        }
        if ($income <= 950000) return 2;
        return $income <= 1330000 ? 3 : null;
    }

    private function number(mixed $value): float
    {
        return (float) str_replace(',', '', (string) $value);
    }
}
