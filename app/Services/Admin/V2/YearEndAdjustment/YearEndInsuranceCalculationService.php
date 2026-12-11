<?php

namespace App\Services\Admin\V2\YearEndAdjustment;

use Illuminate\Validation\ValidationException;

/** 保険明細の区分・内訳・所得控除計算の正本。DB更新やPDF配置は扱わない。 */
class YearEndInsuranceCalculationService
{
    public function section(string $category): ?string
    {
        return match (true) {
            str_contains($category, '旧長期') => 'old_long_term',
            str_contains($category, '地震') => 'earthquake',
            str_contains($category, '介護') => 'nursing',
            str_contains($category, '社会保険') => 'social_insurance',
            str_contains($category, '機構') => 'kikou',
            str_contains($category, '企業型') => 'kigyo',
            str_contains($category, '個人型') => 'kojin',
            str_contains($category, '心身障害') => 'shinshin',
            str_contains($category, '個人年金'), str_contains($category, '年金') => 'pension',
            str_contains($category, '一般') => 'general',
            default => null,
        };
    }

    public function groupRows(array $rows): array
    {
        $groups = array_fill_keys(['general', 'nursing', 'pension', 'earthquake', 'old_long_term', 'social_insurance', 'kikou', 'kigyo', 'kojin', 'shinshin'], []);
        foreach ($rows as $row) {
            $section = $this->section(trim((string) ($row['category'] ?? '')));
            if ($section !== null) $groups[$section][] = $row;
        }
        return $groups;
    }

    public function newLife(float $amount): float
    {
        return match (true) {
            $amount <= 20000 => $amount,
            $amount <= 40000 => ceil($amount / 2 + 10000),
            $amount <= 80000 => ceil($amount / 4 + 20000),
            default => 40000.0,
        };
    }

    public function oldLife(float $amount): float
    {
        return match (true) {
            $amount <= 25000 => $amount,
            $amount <= 50000 => ceil($amount / 2 + 12500),
            $amount <= 100000 => ceil($amount / 4 + 25000),
            default => 50000.0,
        };
    }

    public function newLifeUnder23(float $amount): float
    {
        return match (true) {
            $amount <= 30000 => $amount,
            $amount <= 60000 => ceil($amount / 2 + 15000),
            $amount <= 120000 => ceil($amount / 4 + 30000),
            default => 60000.0,
        };
    }

    public function calculate(array $rows, int $targetYear, bool $hasDependentUnder23): array
    {
        $detail = array_fill_keys(['kyu_seimei_fee', 'shin_seimei_fee', 'kaigo_fee', 'shin_nenkin_fee', 'kyu_nenkin_fee', 'koku_nenkin_fee', 'kyu_songai_fee', 'jishin_fee'], 0.0);
        $social = $smallBusiness = 0.0;
        foreach ($rows as $row) {
            $row = (array) $row;
            $section = $this->section(trim((string) ($row['category'] ?? '')));
            $amount = str_replace(',', '', trim((string) ($row['declared_amount'] ?? '')));
            if ($section === null || $amount === '' || !is_numeric($amount) || (float) $amount < 0) {
                throw ValidationException::withMessages(['insurance' => '保険明細No.'.($row['hoken_no'] ?? '').'の区分・申告額を確認してください。申告額は0以上の数値で入力してください。']);
            }
            $amount = (float) $amount;
            if (in_array($section, ['general', 'pension'], true)) {
                $system = trim((string) ($row['applied_system'] ?? ''));
                $old = str_contains($system, '旧');
                $new = str_contains($system, '新');
                if ($old === $new) {
                    throw ValidationException::withMessages(['insurance' => '保険明細No.'.($row['hoken_no'] ?? '').'の新制度・旧制度を選択してください。']);
                }
                $key = ($old ? 'kyu_' : 'shin_').($section === 'general' ? 'seimei_fee' : 'nenkin_fee');
                $detail[$key] += $amount;
            } elseif ($section === 'nursing') {
                $detail['kaigo_fee'] += $amount;
            } elseif ($section === 'earthquake' || $section === 'old_long_term') {
                $detail[$section === 'earthquake' ? 'jishin_fee' : 'kyu_songai_fee'] += $amount;
            } elseif ($section === 'social_insurance') {
                $social += $amount;
                if (str_contains((string) ($row['insurance_type'] ?? '').(string) ($row['insurance_company'] ?? ''), '国民年金')) $detail['koku_nenkin_fee'] += $amount;
            } else {
                $smallBusiness += $amount;
            }
        }
        $special = in_array($targetYear, [2026, 2027], true) && $hasDependentUnder23;
        $newGeneral = $special ? $this->newLifeUnder23($detail['shin_seimei_fee']) : $this->newLife($detail['shin_seimei_fee']);
        $oldGeneral = $this->oldLife($detail['kyu_seimei_fee']);
        $general = max($oldGeneral, min($newGeneral + $oldGeneral, $special ? 60000 : 40000));
        $oldPension = $this->oldLife($detail['kyu_nenkin_fee']);
        $pension = max($oldPension, min($this->newLife($detail['shin_nenkin_fee']) + $oldPension, 40000));
        $oldDamage = $detail['kyu_songai_fee'] <= 10000 ? $detail['kyu_songai_fee'] : min(ceil($detail['kyu_songai_fee'] / 2 + 5000), 15000);
        return ['detail' => $detail, 'deductions' => [
            'seimei_fee_kou' => min($general + $this->newLife($detail['kaigo_fee']) + $pension, 120000),
            'jishun_fee_kou' => min(min($detail['jishin_fee'], 50000) + $oldDamage, 50000),
            'shin_syaho_fee_kou' => $social,
            'shun_kigyou_fee_kou' => $smallBusiness,
        ]];
    }
}
