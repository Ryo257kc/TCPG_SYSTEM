<?php

namespace Tests\Feature;

use App\Services\YearEnd\DependentYearService;
use App\Http\Controllers\StaffPortal\YearEnd\YearEndApplicationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class DependentYearCopyTest extends TestCase
{
    private DependentYearMemoryConnection $memory;
    private DependentYearService $years;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memory = new DependentYearMemoryConnection();
        DB::shouldReceive('connection')->with('sqlsrv_payroll')->andReturn($this->memory);
        $this->years = new DependentYearService();
    }

    private function person(int $year, array $values = []): array
    {
        return array_replace([
            'staff_id' => 'TEST', 'fuyo_name' => '扶養 太郎', 'fuyo_relationship' => '子',
            'fuyo_birthday' => '2010-01-02', 'registration_date' => $year.'-12-31',
            'fuyo_shunyu' => 0, 'deduction_target' => 1, 'fuyo_address' => '今年の住所',
        ], $values);
    }

    private function insert(array $row): void
    {
        $this->memory->table('dbo.mx_fuyo')->insert($row);
    }

    public function test_copy_is_idempotent_and_preserves_existing_next_year_values(): void
    {
        $this->insert($this->person(2026));
        $this->insert($this->person(2026, ['fuyo_name' => '扶養 花子', 'failure_certificate_file_path' => 'private/test.pdf']));
        $this->insert($this->person(2027, ['fuyo_shunyu' => 900000, 'deduction_target' => 0, 'fuyo_address' => '来年の住所']));
        $before = $this->memory->data['dbo.mx_fuyo'];
        self::assertSame(['created' => 1, 'skipped' => 1], $this->years->copyYear('TEST', 2026));
        self::assertSame(['created' => 0, 'skipped' => 2], $this->years->copyYear('TEST', 2026));
        self::assertSame($before, array_slice($this->memory->data['dbo.mx_fuyo'], 0, 3));
        $copy = $this->memory->data['dbo.mx_fuyo'][3];
        self::assertSame('2027-12-31', $copy['registration_date']);
        self::assertArrayNotHasKey('failure_certificate_file_path', $copy);
    }

    public function test_source_duplicates_do_not_generate_duplicate_next_year_rows(): void
    {
        $this->insert($this->person(2026));
        $this->insert($this->person(2026, ['fuyo_name' => '扶養　太郎']));
        self::assertSame(['created' => 1, 'skipped' => 1], $this->years->copyYear('TEST', 2026));
        self::assertCount(1, $this->years->rows('TEST', 2027));
    }

    public function test_same_name_different_birthdays_and_other_staff_are_not_merged(): void
    {
        $this->insert($this->person(2027, ['fuyo_birthday' => '2011-01-02']));
        $this->insert($this->person(2027, ['staff_id' => 'OTHER']));
        $this->years->saveNextYear('TEST', 2026, $this->person(2026), ['deduction_target' => 0, 'fuyo_shunyu' => 1200000]);
        self::assertCount(2, $this->years->rows('TEST', 2027));
        self::assertSame(0, $this->memory->data['dbo.mx_fuyo'][2]['deduction_target']);
        self::assertSame(1200000, $this->memory->data['dbo.mx_fuyo'][2]['fuyo_shunyu']);
    }

    public function test_repeated_next_year_save_updates_financial_answers_without_overwriting_address(): void
    {
        $this->insert($this->person(2027, ['fuyo_address' => '来年の住所']));
        $this->years->saveNextYear('TEST', 2026, $this->person(2026), ['deduction_target' => 0, 'fuyo_shunyu' => 500000]);
        $this->years->saveNextYear('TEST', 2026, $this->person(2026), ['deduction_target' => 1, 'fuyo_shunyu' => 200000]);
        $rows = $this->years->rows('TEST', 2027);
        self::assertCount(1, $rows);
        self::assertSame('来年の住所', $rows[0]['fuyo_address']);
        self::assertSame(200000, $rows[0]['fuyo_shunyu']);
    }

    public function test_name_correction_updates_the_existing_next_year_person(): void
    {
        $old = $this->person(2026);
        $this->insert($this->person(2027));
        $new = array_replace($old, ['fuyo_name' => '訂正後の名前']);
        $this->years->saveNextYear('TEST', 2026, $new, ['deduction_target' => 1, 'fuyo_shunyu' => 0], $old);
        $this->years->saveNextYear('TEST', 2026, $new, ['deduction_target' => 1, 'fuyo_shunyu' => 100]);
        self::assertCount(1, $this->years->rows('TEST', 2027));
        self::assertSame('訂正後の名前', $this->years->rows('TEST', 2027)[0]['fuyo_name']);
    }

    public function test_ambiguous_next_year_duplicates_are_rejected_without_partial_copy(): void
    {
        $this->insert($this->person(2026, ['fuyo_name' => '先に処理する子']));
        $this->insert($this->person(2026));
        $this->insert($this->person(2027));
        $this->insert($this->person(2027));
        $before = $this->memory->data;
        try {
            $this->years->copyYear('TEST', 2026);
            self::fail('重複を検出する必要があります');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('複数登録', $exception->getMessage());
        }
        self::assertSame($before, $this->memory->data);
    }

    public function test_confirmed_or_finalized_target_year_is_protected(): void
    {
        foreach ([['application_status' => 'confirmed'], ['edit_lock' => 1]] as $lock) {
            $this->memory->data['dbo.mx_nen_tyo'] = [array_merge(['staff_id' => 'TEST', 'year_end' => '2027-12-31'], $lock)];
            try {
                $this->years->saveNextYear('TEST', 2026, $this->person(2026), ['deduction_target' => 1, 'fuyo_shunyu' => 0]);
                self::fail('確定済を変更してはいけません');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('確認済・確定済', $exception->getMessage());
            }
            self::assertSame([], $this->years->rows('TEST', 2027));
        }
    }

    private function saveRequest(array $values): \Illuminate\Http\JsonResponse
    {
        $year = (int) date('Y');
        $this->memory->data['dbo.mx_nen_tyo'] = [[
            'nen_tyo_no' => 1, 'staff_id' => 'TEST', 'year_end' => $year.'-12-31', 'application_status' => 'draft',
        ]];
        $controller = Mockery::mock(YearEndApplicationController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $controller->shouldReceive('staffPortalStaffId')->andReturn('TEST');
        $controller->shouldReceive('staffPortalStaffRow')->with('TEST')->andReturn([]);
        $controller->shouldReceive('isAdmin')->andReturnTrue();
        return $controller->updateDependents(Request::create('/staff/year-end-adjustment/dependents', 'POST', $values, [], [], ['HTTP_ACCEPT' => 'application/json']), $this->years);
    }

    public function test_no_current_year_changes_still_saves_explicit_next_year_answers(): void
    {
        $year = (int) date('Y');
        $this->insert($this->person($year));
        $before = $this->memory->data['dbo.mx_fuyo'][0];
        self::assertSame(200, $this->saveRequest(['dependents_engaged' => '0', 'next' => [1 => ['deduction_target' => '0', 'fuyo_shunyu' => 1000000]]])->getStatusCode());
        self::assertSame($before, $this->memory->data['dbo.mx_fuyo'][0]);
        self::assertSame('0', $this->years->rows('TEST', $year + 1)[0]['deduction_target']);
        self::assertSame(1000000, $this->years->rows('TEST', $year + 1)[0]['fuyo_shunyu']);
        self::assertSame(0, $this->memory->data['dbo.mx_nen_tyo'][0]['dependents_changed']);
    }

    public function test_missing_next_year_answers_do_not_save_any_dependents(): void
    {
        $this->insert($this->person((int) date('Y')));
        $before = $this->memory->data['dbo.mx_fuyo'];
        try {
            $this->saveRequest(['dependents_engaged' => '0']);
            self::fail('翌年分の回答が必要です');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('来年の控除対象', $exception->getMessage());
        }
        self::assertSame($before, $this->memory->data['dbo.mx_fuyo']);
    }

    public function test_new_child_creates_both_years_without_duplicates_on_resubmission(): void
    {
        $values = ['dependents_engaged' => '1', 'add' => [[
            'enabled' => '1', 'fuyo_name' => '新しい子', 'fuyo_relationship' => '子', 'fuyo_birthday' => '2020-01-01',
            'deduction_target' => '1', 'fuyo_shunyu' => 0, 'next_year_deduction_target' => '0', 'next_year_fuyo_shunyu' => 1000,
        ]]];
        $this->saveRequest($values);
        $year = (int) date('Y');
        self::assertCount(1, $this->years->rows('TEST', $year));
        self::assertCount(1, $this->years->rows('TEST', $year + 1));
        $this->saveRequest($values);
        self::assertCount(1, $this->years->rows('TEST', $year));
        self::assertCount(1, $this->years->rows('TEST', $year + 1));
    }

    public function test_later_invalid_answer_rolls_back_earlier_next_year_creation(): void
    {
        $year = (int) date('Y');
        $this->insert($this->person($year));
        $this->insert($this->person($year, ['fuyo_name' => '二人目']));
        try {
            $this->saveRequest(['dependents_engaged' => '0', 'next' => [1 => ['deduction_target' => '1', 'fuyo_shunyu' => 0], 2 => ['deduction_target' => '1', 'fuyo_shunyu' => -1]]]);
            self::fail('マイナスの年収は保存できません');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('0以上', $exception->getMessage());
        }
        self::assertSame([], $this->years->rows('TEST', $year + 1));
    }

    public function test_staff_next_year_questions_are_outside_current_year_edit_toggle_and_disabled_after_submission(): void
    {
        foreach ([true, false] as $editable) {
            $html = view('staff_portal.year_end.index', [
                'errors' => new \Illuminate\Support\ViewErrorBag(), 'displayName' => 'テスト', 'targetYear' => 2026,
                'editable' => $editable, 'statusLabel' => $editable ? '下書き' : '提出済',
                'application' => ['dependents_changed' => 0], 'currentNenTyo' => [],
                'currentAddress' => '', 'currentAddressFuri' => '', 'currentStaffName' => '', 'currentStaffNameFuri' => '',
                'currentBirthday' => '', 'currentHeadHouse' => '', 'currentRelationship' => '',
                'spouseFuyoRow' => null, 'hokenRows' => [], 'hasPreviousYearInsurance' => false,
                'dependentRows' => [$this->person(2026, ['fuyo_no' => 10, 'next_year' => ['deduction_target' => 0, 'fuyo_shunyu' => 123456]])],
            ])->render();
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new \DOMXPath($dom);
            self::assertCount(1, $xpath->query('//select[@name="next[10][deduction_target]"]/option[@value="0" and @selected]'));
            self::assertCount(1, $xpath->query('//input[@name="next[10][fuyo_shunyu]" and @value="123456"]'));
            self::assertCount(0, $xpath->query('//div[contains(@class,"year-end-toggle-fields")]//select[@name="next[10][deduction_target]"]'));
            self::assertCount($editable ? 0 : 1, $xpath->query('//select[@name="next[10][deduction_target]" and @disabled]'));
            self::assertStringContainsString('add[__SLOT__][next_year_deduction_target]', $html);
            self::assertStringContainsString('add[__SLOT__][next_year_fuyo_shunyu]', $html);
        }
    }

    public function test_copy_route_requires_admin_authentication(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.master.staff.fuyo.copy_year');
        self::assertContains('admin.auth', $route->gatherMiddleware());
        $this->post('/admin/master/staff/fuyo/copy-year', ['staff_id' => 'TEST', 'source_year' => 2026])->assertRedirect('/admin/login');
        self::assertSame([], $this->memory->data['dbo.mx_fuyo']);
    }
}

/** SELECT/INSERT/UPDATEをメモリ内だけで実行。本物のDB接続を一切作らない。 */
class DependentYearMemoryConnection
{
    public array $data = ['dbo.mx_fuyo' => [], 'dbo.mx_nen_tyo' => []];

    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        $before = $this->data;
        try { return $callback(); } catch (\Throwable $exception) { $this->data = $before; throw $exception; }
    }

    public function table(string $table): DependentYearMemoryQuery
    {
        return new DependentYearMemoryQuery($this, $table);
    }
}

class DependentYearMemoryQuery
{
    private array $filters = [];
    public function __construct(private DependentYearMemoryConnection $connection, private string $table) {}
    public function whereRaw(string $sql, array $values): self { return $this->where('staff_id', $values[0]); }
    public function where(string $key, mixed $value): self { $this->filters[] = fn(array $row): bool => trim((string) ($row[$key] ?? '')) === (string) $value; return $this; }
    public function whereYear(string $key, int $year): self { $this->filters[] = fn(array $row): bool => (int) substr($row[$key] ?? '', 0, 4) === $year; return $this; }
    public function whereNotIn(string $key, array $values): self { $this->filters[] = fn(array $row): bool => !in_array($row[$key] ?? '', $values, true); return $this; }
    public function orderBy(string $key): self { return $this; }
    public function lockForUpdate(): self { return $this; }
    private function matches(array $row): bool { foreach ($this->filters as $filter) if (!$filter($row)) return false; return true; }
    public function get(): \Illuminate\Support\Collection { return collect(array_values(array_filter($this->connection->data[$this->table], fn(array $row): bool => $this->matches($row))))->map(fn(array $row): object => (object) $row); }
    public function first(): ?object { return $this->get()->first(); }
    public function insert(array $row): bool { $row['fuyo_no'] = count($this->connection->data[$this->table]) + 1; $this->connection->data[$this->table][] = $row; return true; }
    public function update(array $values): int { $count = 0; foreach ($this->connection->data[$this->table] as &$row) if ($this->matches($row)) { $row = array_replace($row, $values); $count++; } unset($row); return $count; }
}
