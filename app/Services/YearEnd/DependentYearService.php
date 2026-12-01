<?php

namespace App\Services\YearEnd;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 扶養親族の年度間コピー・翌年の申告内容保存。既存テーブルだけを使用する。 */
class DependentYearService
{
    private const FIELDS = [
        'fuyo_name', 'fuyo_name_furi', 'fuyo_relationship', 'fuyo_birthday', 'fuyo_sex',
        'kyojyu', 'fuyo_address', 'fuyo_my_number', 'failure_notebook', 'failure_judgment',
        'deduction_target', 'fuyo_shunyu', 'widow',
    ];

    public function identity(array $row): string
    {
        $name = preg_replace('/[\s　]+/u', '', (string) ($row['fuyo_name'] ?? ''));
        $birthday = str_replace('/', '-', substr((string) ($row['fuyo_birthday'] ?? ''), 0, 10));
        return json_encode([$name, $birthday, trim((string) ($row['fuyo_relationship'] ?? ''))], JSON_UNESCAPED_UNICODE);
    }

    public function rows(string $staffId, int $year, bool $lock = false): array
    {
        $query = DB::connection('sqlsrv_payroll')->table('dbo.mx_fuyo')
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
            ->whereYear('registration_date', $year)->orderBy('fuyo_no');
        if ($lock) {
            // SQL ServerではUPDLOCK/HOLDLOCKになり、同年度への同時追加を直列化する。
            $query->lockForUpdate();
        }
        return $query->get()->map(static fn($row): array => (array) $row)->all();
    }

    /** 翌年の既存値を表示するための照合。同姓同名だけでは一致としない。 */
    public function matching(array $rows, array $source): array
    {
        return array_values(array_filter($rows, fn(array $row): bool => $this->identity($row) === $this->identity($source)));
    }

    /** 管理者の明示操作のみ。不足分を追加し、既存の翌年分は上書きしない。 */
    public function copyYear(string $staffId, int $sourceYear): array
    {
        return DB::connection('sqlsrv_payroll')->transaction(function () use ($staffId, $sourceYear): array {
            $result = ['created' => 0, 'skipped' => 0];
            $sources = $this->rows($staffId, $sourceYear, true);
            foreach ($sources as $source) {
                $created = $this->persist($staffId, $sourceYear + 1, $source, [], false);
                $result[$created ? 'created' : 'skipped']++;
            }
            return $result;
        }, 3);
    }

    /** 年調から翌年の控除対象・年収だけを更新。翌年に既存の住所等があれば維持する。 */
    public function saveNextYear(string $staffId, int $sourceYear, array $source, array $next, array $previous = []): void
    {
        $next = array_replace(array_intersect_key($source, array_flip(['fuyo_name', 'fuyo_birthday', 'fuyo_relationship'])), $next);
        DB::connection('sqlsrv_payroll')->transaction(fn() => $this->persist($staffId, $sourceYear + 1, $source, $next, true, $previous), 3);
    }

    /** 新規追加の再送信でも今年分を重複作成しない。 */
    public function saveCurrent(string $staffId, int $year, array $source): void
    {
        DB::connection('sqlsrv_payroll')->transaction(fn() => $this->persist($staffId, $year, $source, $source, true), 3);
    }

    private function persist(string $staffId, int $year, array $source, array $updates, bool $overwrite, array $previous = []): bool
    {
        if (trim((string) ($source['fuyo_name'] ?? '')) === '') {
            throw ValidationException::withMessages(['dependents' => '氏名が未登録の扶養情報はコピーできません。スタッフマスタで確認してください。']);
        }
        $matches = array_values(array_filter($this->rows($staffId, $year, true), fn(array $row): bool =>
            $this->identity($row) === $this->identity($source) || ($previous !== [] && $this->identity($row) === $this->identity($previous))));
        if (count($matches) > 1) {
            throw ValidationException::withMessages(['dependents' => "{$year}年に同じ扶養親族が複数登録されています。スタッフマスタで確認してください。"]);
        }
        if ($matches !== [] && !$overwrite) {
            return false;
        }
        $locked = DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])->whereYear('year_end', $year)
            ->lockForUpdate()->get()->contains(static fn($row): bool => (int) ($row->edit_lock ?? 0) === 1 || ($row->application_status ?? '') === 'confirmed');
        if ($locked) {
            throw ValidationException::withMessages(['dependents' => "{$year}年の年末調整は確認済・確定済のため、扶養情報を変更できません。"]);
        }
        $fields = array_intersect_key($matches === [] ? array_replace($source, $updates) : $updates, array_flip(self::FIELDS));
        if ($matches !== []) {
            DB::connection('sqlsrv_payroll')->table('dbo.mx_fuyo')
                ->where('fuyo_no', $matches[0]['fuyo_no'])->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
                ->update($fields);
            return false;
        }
        // 証憑パス・ID・登録日は引き継がず、翌年の独立した行を作成する。
        DB::connection('sqlsrv_payroll')->table('dbo.mx_fuyo')->insert(array_merge($fields, [
            'staff_id' => $staffId, 'registration_date' => sprintf('%04d-12-31', $year),
        ]));
        return true;
    }
}
