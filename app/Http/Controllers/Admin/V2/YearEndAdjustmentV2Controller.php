<?php

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Services\Admin\V2\Master\CompanyV2Service;
use App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService;
use App\Services\YearEnd\CertificateFileService;
use App\Services\YearEnd\LifeInsuranceCertificateSignatureVerifier;
use App\Services\YearEnd\LifeInsuranceCertificateXmlParser;
use App\Services\YearEnd\LifeInsuranceCertificateXsltRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use setasign\Fpdi\Tcpdf\Fpdi;

class YearEndAdjustmentV2Controller extends Controller
{
    public function __construct(
        private readonly YearEndCalculationService $calculationService,
        private readonly CompanyV2Service $companyService,
        private readonly CertificateFileService $certificateFileService,
        private readonly LifeInsuranceCertificateXmlParser $lifeInsuranceCertificateXmlParser,
        private readonly LifeInsuranceCertificateXsltRenderer $lifeInsuranceCertificateXsltRenderer,
        private readonly LifeInsuranceCertificateSignatureVerifier $lifeInsuranceCertificateSignatureVerifier,
    ) {}

    /**
     * 配偶者はmx_fuyoに続柄「夫/妻/配偶者」の行として保存する（帳票生成側の
     * 配偶者判定・スタッフ側YearEndApplicationControllerと同じ条件）。
     */
    private const SPOUSE_RELATIONSHIPS = ['夫', '妻', '配偶者'];

    /** 保険料控除申告書：各欄が1ページに収まる行数（超過分は複製ページへ回す） */
    private const HOKEN_ROW_CAPACITY = [
        'general' => 4,
        'nursing' => 2,
        'pension' => 2,
        'earthquake' => 2,
        'old_long_term' => 2,
        'social_insurance' => 4,
    ];

    public function index(Request $request): View
    {
        $targetYear = (int) $request->query('target_year', date('Y'));
        if ($targetYear < 2000 || $targetYear > 2100) {
            abort(422, '対象年が不正です。当年への置換は行いません。');
        }

        $rows = [];
        $statusCounts = [
            'draft' => 0,
            'submitted' => 0,
            'returned' => 0,
            'confirmed' => 0,
            'finalized' => 0,
            'excluded' => 0,
            'retired' => 0,
            'otsu' => 0,
            'other' => 0,
        ];

        $tableExists = true;

        if ($tableExists) {
            // mx_nen_tyo（年調専用・旧システムから続く既存テーブル）だけを基準に一覧を作る。
            // 申請ワークフロー状態(application_status等)も同じ行に同居しているので、
            // 2025年分以降・2024年以前どちらも同じクエリで一覧に出る。
            $nenTyoRows = DB::connection('sqlsrv_payroll')
                ->table('dbo.mx_nen_tyo')
                ->whereYear('year_end', $targetYear)
                ->orderBy('staff_id')
                ->get();

            $staffDetails = $this->staffListDetails($nenTyoRows->pluck('staff_id')->all());

            foreach ($nenTyoRows as $nenTyo) {
                $staffId = trim((string) ($nenTyo->staff_id ?? ''));
                $staffDetail = $staffDetails[$staffId] ?? ['staff_name' => '', 'nyu_date' => '', 'tai_date' => '', 'tax_amount' => ''];

                $status = $this->resolveApplicationStatus($nenTyo, $staffDetail);

                if (array_key_exists($status, $statusCounts)) {
                    $statusCounts[$status]++;
                } else {
                    $statusCounts['other']++;
                }

                // 下書きは「対象者作成直後で未着手」と「入力途中でまだ提出前」の両方を含み
                // 一覧上で見分けがつかなかったため、いずれかのセクションを一度でも保存済み
                // （＝changed系カラムのどれかがNULLでない）かどうかで「未提出」「入力中」を分ける。
                // 他のステータスと同じく、括弧書きではなく単体のラベルにする。
                $hasStartedAnySection = $nenTyo->personal_info_changed !== null
                    || $nenTyo->dependents_changed !== null
                    || $nenTyo->spouse_changed !== null
                    || $nenTyo->insurance_deduction_changed !== null
                    || $nenTyo->housing_loan_changed !== null
                    || $nenTyo->previous_job_withholding_changed !== null;
                $statusLabel = $this->statusLabel($status);
                $statusBadgeKey = $status;
                if ($status === 'draft' && $hasStartedAnySection) {
                    $statusLabel = '入力中';
                    $statusBadgeKey = 'draft-started';
                }

                // 今年（対象年）中の入社・退社は、状態を「退職済」等へ変更し忘れやすいため
                // 一覧上で目立たせたい、という要望で追加。nyu_date/tai_dateはY/m/d形式の
                // 文字列（staffListDetails側で整形済み）なので、先頭4桁の年だけ見て判定する。
                $nyuDateInTargetYear = str_starts_with($staffDetail['nyu_date'], (string) $targetYear);
                $taiDateInTargetYear = str_starts_with($staffDetail['tai_date'], (string) $targetYear);

                $rows[] = [
                    'application_id' => (string) ($nenTyo->nen_tyo_no ?? ''),
                    'staff_id' => $staffId,
                    'staff_name' => $staffDetail['staff_name'],
                    'nyu_date' => $staffDetail['nyu_date'],
                    'tai_date' => $staffDetail['tai_date'],
                    'tax_amount' => trim((string) ($nenTyo->tax_amount ?? '')),
                    'nyu_date_in_target_year' => $nyuDateInTargetYear,
                    'tai_date_in_target_year' => $taiDateInTargetYear,
                    'status' => $status,
                    'status_label' => $statusLabel,
                    'status_badge_key' => $statusBadgeKey,
                    'can_delete' => $status === 'draft',
                    'personal_info_changed' => $this->bitLabel($nenTyo->personal_info_changed ?? null),
                    'dependents_changed' => $this->bitLabel($nenTyo->dependents_changed ?? null),
                    'insurance_deduction_changed' => $this->bitLabel($nenTyo->insurance_deduction_changed ?? null),
                    'housing_loan_changed' => $this->bitLabel($nenTyo->housing_loan_changed ?? null),
                    'previous_job_withholding_changed' => $this->bitLabel($nenTyo->previous_job_withholding_changed ?? null),
                    'special_collection_requested' => $this->bitLabel($nenTyo->special_collection_requested ?? null),
                    'submitted_at' => $this->dateLabel($nenTyo->submitted_at ?? null),
                    'confirmed_at' => $this->dateLabel($nenTyo->confirmed_at ?? null),
                    'reflected_at' => $this->dateLabel($nenTyo->reflected_at ?? null),
                ];
            }
        }

        $companyRows = $this->companyService->list('')['rows'] ?? [];
        $companyOptions = array_values(array_filter(array_map(
            static fn(array $row): array => [
                'company_id' => trim((string) ($row['company_id'] ?? '')),
                'company_name' => trim((string) ($row['company_name'] ?? '')),
            ],
            $companyRows
        ), static fn(array $row): bool => $row['company_id'] !== '' && $row['company_name'] !== ''));

        $publishDate = DB::connection('sqlsrv_payroll')
            ->table('dbo.year_end_adjustment_settings')
            ->where('target_year', $targetYear)
            ->value('publish_date');

        $earliestYear = (int) (DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->selectRaw('MIN(YEAR(year_end)) as min_year')
            ->value('min_year') ?? date('Y'));
        $earliestYear = min($earliestYear, $targetYear, (int) date('Y') - 1);

        return view('admin_v2.work.year_end_adjustments.index', [
            'targetYear' => $targetYear,
            'yearOptions' => range((int) date('Y') + 1, $earliestYear),
            'tableExists' => $tableExists,
            'rows' => $rows,
            'statusCounts' => $statusCounts,
            'statusOptions' => $this->statusOptions(),
            'companyOptions' => $companyOptions,
            'bulkReportOptions' => $this->bulkReportOptions(),
            'publishDate' => $publishDate ? \Carbon\Carbon::parse($publishDate)->format('Y-m-d\TH:i') : '',
        ]);
    }

    // 年末調整のスタッフ公開日を設定
    public function savePublishDate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'target_year' => ['required', 'integer'],
            'publish_date' => ['nullable', 'date'],
        ]);

        $targetYear = (int) $validated['target_year'];
        $publishDate = trim((string) ($validated['publish_date'] ?? ''));
        if ($publishDate !== '') {
            $publishDate = \Carbon\Carbon::parse($publishDate)->format('Y-m-d H:i:s');
        }

        $exists = DB::connection('sqlsrv_payroll')
            ->table('dbo.year_end_adjustment_settings')
            ->where('target_year', $targetYear)
            ->exists();

        if ($exists) {
            DB::connection('sqlsrv_payroll')
                ->table('dbo.year_end_adjustment_settings')
                ->where('target_year', $targetYear)
                ->update([
                    'publish_date' => $publishDate !== '' ? $publishDate : null,
                    'updated_at' => now(),
                ]);
        } else {
            DB::connection('sqlsrv_payroll')
                ->table('dbo.year_end_adjustment_settings')
                ->insert([
                    'target_year' => $targetYear,
                    'publish_date' => $publishDate !== '' ? $publishDate : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        return redirect()
            ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
            ->with('status', '公開日を保存しました。');
    }

    /** @return array<string, string> テンプレートキー => 帳票名。まとめて出力ドロップダウンの選択肢（正本）。 */
    private function bulkReportOptions(): array
    {
        return [
            'fuyo_koujyo_shinkoku' => '扶養控除申告書',
            'kiso_koujyo_shinkoku' => '基礎控除申告書',
            'gensen_tyoushu_bo' => '源泉徴収簿',
            'gensen_tyoushu_hyou' => '源泉徴収票',
            'hoken_koujyo_shinkoku' => '保険料控除申告書',
        ];
    }

    public function show(int $applicationId): View
    {
        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($application, 404);

        $targetYear = (int) \Carbon\Carbon::parse($application->year_end)->format('Y');
        $staffId = trim((string) ($application->staff_id ?? ''));

        return view('admin_v2.work.year_end_adjustments.show', [
            'applicationId' => $applicationId,
            'targetYear' => $targetYear,
            'application' => $this->formatApplication($application),
            'staff' => $this->staffDetail($staffId, $application->section ?? null),
            'nenTyo' => $this->nenTyoDetail($application, $staffId, $targetYear),
            'nenTyoSummaryGroups' => $this->nenTyoSummaryGroups(),
            'kisoBracketOptions' => $this->kisoBracketOptionsForView($targetYear),
            'fuyoRows' => $this->fuyoRows($staffId, $targetYear),
            'hokenRows' => $this->hokenRows($staffId, $targetYear),
            'spouseFuyoRow' => $spouseFuyoRow = $this->spouseFuyoRow($staffId, $targetYear),
            'spouseComputedIncomePreview' => $spouseFuyoRow !== null && $spouseFuyoRow['fuyo_shunyu'] !== null
                ? $this->calculationService->salaryIncomeAfterDeduction((float) $spouseFuyoRow['fuyo_shunyu'], $targetYear)
                : null,
        ]);
    }

    /**
     * 配偶者はmx_fuyoに続柄「夫/妻/配偶者」の行として保存されている（スタッフ側と同じ判定）。
     * ステージングを廃止したため、実データから直接取得する。
     *
     * @return array<string, mixed>|null
     */
    private function spouseFuyoRow(string $staffId, int $targetYear): ?array
    {
        $row = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_fuyo')
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
            ->whereYear('registration_date', $targetYear)
            ->whereIn('fuyo_relationship', self::SPOUSE_RELATIONSHIPS)
            ->first();

        return $row !== null ? (array) $row : null;
    }

    /**
     * kiso_bunrui/haigu_bunruiの選択肢の表示用データ。選択肢の値は細かい所得区分の
     * ラベル（旧Access運用に合わせてkiso_bunruiにそのまま保存する文字列）、
     * 表示にはA/B/C・①②③の記号も金額と一緒に添える。
     *
     * @return array<int, array{label: string, amount: int, kisoBunruiSymbol: string, haiguBunruiSymbol: string}>
     */
    private function kisoBracketOptionsForView(int $targetYear): array
    {
        return array_map(fn(array $row) => [
            'label' => $row['label'],
            'amount' => $row['amount'],
            'kisoBunruiSymbol' => $row['symbol'],
            'haiguBunruiSymbol' => match ($row['symbol']) {
                'A' => '①',
                'B' => '②',
                'C' => '③',
                default => '',
            },
        ], $this->calculationService->kisoBracketOptions($targetYear));
    }

    /**
     * 「計算結果サマリー」欄（mx_nen_tyo）の手入力保存。給与画面と同じ「編集ボタン→保存」の
     * 方式で使う想定。nenTyoSummaryGroups()に載っている列だけを更新対象として受け付ける
     * （nen_tyo_no/year_endは行の識別に関わるためnenTyoSummaryGroups()に含めていない＝常に
     * 読み取り専用）。処理済（edit_lock=1）の場合は保存させない。
     */
    public function updateNenTyo(Request $request, int $applicationId)
    {
        $nenTyoNo = $applicationId;
        $nenTyoRow = DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')->where('nen_tyo_no', $nenTyoNo)->first();
        abort_unless($nenTyoRow, 404);

        if ((int) ($nenTyoRow->edit_lock ?? 0) === 1) {
            return response()->json(['ok' => false, 'message' => '処理済のため編集できません。'], 422);
        }

        $editableKeys = [];
        foreach ($this->nenTyoSummaryGroups() as $group) {
            foreach (array_keys($group) as $key) {
                $editableKeys[] = $key;
            }
        }

        $values = (array) $request->input('values', []);
        $payload = [];
        foreach ($editableKeys as $key) {
            if (array_key_exists($key, $values)) {
                $value = trim((string) $values[$key]);
                if ($key === 'tax_amount') $value = $this->calculationService->requireTaxAmount($value);
                $payload[$key] = $value !== '' ? $value : null;
            }
        }

        if ($payload === []) {
            return response()->json(['ok' => false, 'message' => '更新項目がありません。'], 422);
        }

        DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')->where('nen_tyo_no', $nenTyoNo)->update($payload);

        return response()->json(['ok' => true]);
    }

    /**
     * 計算確定だけを切り替える。内容確認後に確定でき、解除しても内容確認済みは維持する。
     */
    public function toggleNenTyoLock(int $applicationId)
    {
        $nenTyoNo = $applicationId;
        $nenTyoRow = DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')->where('nen_tyo_no', $nenTyoNo)->first();
        abort_unless($nenTyoRow, 404);

        $next = ((int) ($nenTyoRow->edit_lock ?? 0)) === 1 ? 0 : 1;
        if ($next === 1 && $this->resolveApplicationStatus($nenTyoRow) !== 'confirmed') {
            return response()->json(['ok' => false, 'message' => '先に申告内容を確認済みにしてください。'], 422);
        }
        $payload = ['edit_lock' => $next];
        if ($next === 0 && $this->resolveApplicationStatus($nenTyoRow) === 'finalized') {
            $payload['application_status'] = 'confirmed';
        }
        DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')->where('nen_tyo_no', $nenTyoNo)->update($payload);

        return response()->json(['ok' => true, 'edit_lock' => $next]);
    }

    // ==========================================================================
    // 保険料控除申告書 (hoken_koujyo_shinkoku) ここから
    // 座標調整中。行の書き方・区分ごとの合計欄はwriteHokenLifeInsuranceRow/writeHokenEarthquakeRow内。
    // ==========================================================================

    public function hokenPreview(int $applicationId)
    {
        [$application, $staffId, $targetYear] = $this->yearEndApplicationContext($applicationId);

        $templatePath = $this->yearEndPdfTemplatePath($targetYear, 'hoken_koujyo_shinkoku');
        $staff = $this->staffDetail($staffId, $application->section ?? null);
        $nenTyo = $this->nenTyoDetail($application, $staffId, $targetYear);
        $staff['tax_amount'] = $nenTyo['tax_amount'] ?? null;
        $grouped = $this->groupHokenRows($this->hokenRows($staffId, $targetYear));

        $previewDir = storage_path("app/year_end/previews/{$targetYear}/{$staffId}");
        if (!is_dir($previewDir)) {
            mkdir($previewDir, 0775, true);
        }

        $outputPath = $previewDir . '\\hoken_koujyo_shinkoku.pdf';

        $pdf = new Fpdi('P', 'mm');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->setSourceFile($templatePath);

        // 1ページの各欄に収まる行数を超えた保険情報は、実務で保険料控除申告書を複数枚使うのに合わせて
        // 同じ様式のページを必要な枚数だけ複製し、超過分を後続ページへ回す（データを黙って切り捨てない）。
        $templateYear = (int) basename(dirname($templatePath));
        $pageCount = $this->hokenPageCount($grouped, $templateYear);

        for ($pageIndex = 0; $pageIndex < $pageCount; $pageIndex++) {
            $templateId = $pdf->importPage(1);
            $size = $pdf->getTemplateSize($templateId);
            $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
            $pdf->useTemplate($templateId);

            $this->writeHokenPreviewPage($pdf, $targetYear, $staff, $nenTyo, $grouped, $pageIndex, $templateYear);
        }

        $pdf->Output($outputPath, 'F');

        // 座標調整のたびにファイルは再生成しているが、キャッシュヘッダーが無いと
        // ブラウザ内蔵のPDFビューアが同一URLの古い表示を使い回し、座標を変えても
        // 見た目が変わらないことがあるため、明示的にキャッシュを無効化する。
        return response()->file($outputPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="hoken_koujyo_shinkoku_' . $targetYear . '_' . $staffId . '.pdf"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * mx_hoken.category の文字列でキーワード判定して区分する。
     * 「個人年金」と「個人型」、「年金」と「企業型年金／個人型年金」が紛らわしいため、
     * 小規模企業共済等掛金控除（機構／企業型／個人型／心身障害）を先に判定する。
     *
     * @param list<array<string, string>> $hokenRows
     * @return array<string, list<array<string, string>>>
     */
    private function groupHokenRows(array $hokenRows): array
    {
        return app(\App\Services\Admin\V2\YearEndAdjustment\YearEndInsuranceCalculationService::class)->groupRows($hokenRows);
    }

    /**
     * self::HOKEN_ROW_CAPACITY を超える区分があれば、その分だけページを増やす。
     *
     * @param array<string, list<array<string, string>>> $grouped
     */
    private function hokenCapacities(int $templateYear): array
    {
        return $templateYear >= 2026
            ? array_replace(self::HOKEN_ROW_CAPACITY, ['nursing' => 3, 'pension' => 3, 'social_insurance' => 2])
            : self::HOKEN_ROW_CAPACITY;
    }

    private function hokenPageCount(array $grouped, int $templateYear = 2025): int
    {
        $pageCount = 1;
        foreach ($this->hokenCapacities($templateYear) as $section => $capacity) {
            $count = count($grouped[$section] ?? []);
            if ($count === 0) {
                continue;
            }
            $pageCount = max($pageCount, (int) ceil($count / $capacity));
        }

        if ($templateYear >= 2026) {
            $pageCount = max($pageCount, (int) ceil((count($grouped['earthquake'] ?? []) + count($grouped['old_long_term'] ?? [])) / 2));
        }

        return $pageCount;
    }

    /**
     * 保険料控除申告書プレビュー：1ページ分の描画。
     *
     * 座標はすべて仮値。実帳票（storage/app/templates/year_end/{年}-hoken_koujyo_shinkoku.pdf）を
     * 見ながら1項目ずつ調整する前提で、行ごとに座標・文字サイズ・文字間・最大幅をまとめて書く。
     * 調整中は目印として赤字 [255, 0, 0] を使う。確定後は他帳票と同じ青
     * [0, 0, 180] に変更する。
     *
     * @param array<string, list<array<string, string>>> $grouped
     */
    private function writeHokenPreviewPage(Fpdi $pdf, int $targetYear, array $staff, array $nenTyo, array $grouped, int $pageIndex, int $templateYear = 2025): void
    {
        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetFont('kozminproregular', '', 7);

        $this->writeHokenHeader($pdf, $targetYear, $staff, $templateYear);
        $capacities = $this->hokenCapacities($templateYear);

        // 年齢23歳未満の扶養親族を有する場合の一般生命保険料控除の特例（令和8・9年分限定）
        // の対象か。ページ内で複数回使うのでここで1回だけ判定する。
        $hasDependentUnder23 = in_array($targetYear, [2026,2027], true) ? $this->calculationService->hasDependentUnder23(
            (string) ($staff['staff_id'] ?? ''),
            $targetYear
        ) : false;

        // 生命保険料控除：一般／介護医療／個人年金。それぞれ自分の上限行数ぶんだけこのページの区間を表示する。
        // 例：一般は4行/ページなので、2ページ目は5〜8件目を表示する。
        foreach (['general', 'nursing', 'pension'] as $section) {
            $capacity = $capacities[$section];
            $rows = array_slice($grouped[$section], $pageIndex * $capacity, $capacity);
            foreach ($rows as $index => $row) {
                $this->writeHokenLifeInsuranceRow($pdf, $row, $section, $index, $nenTyo, $targetYear, $hasDependentUnder23, $templateYear);
            }
        }

        // 地震保険料控除：地震／旧長期損害保険
        if ($templateYear >= 2026) {
            // 令和8年の地震・旧長期は同じ2つの契約欄を共有する。
            $contracts = [];
            foreach (['earthquake', 'old_long_term'] as $section) {
                foreach ($grouped[$section] as $row) {
                    $contracts[] = ['section' => $section, 'row' => $row];
                }
            }
            foreach (array_slice($contracts, $pageIndex * 2, 2) as $index => $contract) {
                $this->writeHokenEarthquakeRow($pdf, $contract['row'], $contract['section'], $index, $nenTyo, $templateYear);
            }
            if ($contracts !== []) {
                $this->writePdfTextRightSized($pdf, 274, 87, (string) ($nenTyo['jishin_fee'] ?? ''), 7, 16);
                $this->writePdfTextRightSized($pdf, 274, 95, (string) ($nenTyo['kyu_songai_fee'] ?? ''), 7, 16);
            }
        } else {
            foreach (['earthquake', 'old_long_term'] as $section) {
                $capacity = self::HOKEN_ROW_CAPACITY[$section];
                $rows = array_slice($grouped[$section], $pageIndex * $capacity, $capacity);
                foreach ($rows as $index => $row) {
                    $this->writeHokenEarthquakeRow($pdf, $row, $section, $index, $nenTyo);
                }
            }
        }

        // 社会保険料控除欄
        $socialCapacity = $capacities['social_insurance'];
        $socialRows = array_slice($grouped['social_insurance'], $pageIndex * $socialCapacity, $socialCapacity);
        foreach ($socialRows as $index => $row) {
            $this->writeHokenSocialInsuranceRow($pdf, $row, $index, $templateYear);
        }

        // 小規模企業共済等掛金控除欄と各「合計（控除額）」欄も、2ページ目以降だけ空欄だと見づらいため全ページに書く。
        $this->writeHokenSmallBusinessRow($pdf, $grouped['kikou'], 'kikou', $templateYear);
        $this->writeHokenSmallBusinessRow($pdf, $grouped['kigyo'], 'kigyo', $templateYear);
        $this->writeHokenSmallBusinessRow($pdf, $grouped['kojin'], 'kojin', $templateYear);
        $this->writeHokenSmallBusinessRow($pdf, $grouped['shinshin'], 'shinshin', $templateYear);

        // 各控除の「合計（控除額）」欄は、帳票側で再計算せず mx_nen_tyo の申告済み保存値を表示する。
        $this->writeHokenAggregateSection($pdf, $nenTyo, $templateYear);
    }

    private function writeHokenHeader(Fpdi $pdf, int $targetYear, array $staff, int $templateYear = 2025): void
    {
        $offsetY = $templateYear >= 2026 ? -6.0 : 0.0;
        $companyName = trim((string) ($staff['company_name'] ?? ''));
        $companyNumber = trim((string) ($staff['corporate_number'] ?? ''));
        $companyAddress = trim((string) ($staff['company_address'] ?? ''));
        $staffFuri = trim((string) ($staff['staff_name_furi'] ?? ''));
        $staffName = trim((string) ($staff['staff_name'] ?? ''));
        $address = trim((string) ($staff['address'] ?? ''));

        // タイトル行「令和◯年分」の年度部分
        // $this->writePdfTextSized($pdf, 150, 8, "{$targetYear}年分", 9, 20);

        // 給与の支払者欄（左上）
        $this->writePdfTextSized($pdf, 55, 22 + $offsetY, $companyName, 11, 55);
        $this->writePdfDigitsSized($pdf, 55, 32 + $offsetY, $companyNumber, 6.4, 11);
        if ($templateYear >= 2026) {
            $this->writePdfTextInBox($pdf, 55, 33, 81, 5.5, $companyAddress, 8);
        } else {
            $this->writePdfWrappedTextSized($pdf, 55, 40, $companyAddress, 55, 3.5, 2, 8);
        }

        // あなた（本人）欄（右上）
        $this->writePdfTrackedTextSized($pdf, 165, 20 + $offsetY, $staffFuri, 8, 1.2, 20);
        $this->writePdfTextSized($pdf, 165, 27 + $offsetY, $staffName, 11, 40);
        if ($templateYear >= 2026) {
            $this->writePdfTextInBox($pdf, 165, 30, 80, 8, $address, 8);
        } else {
            $this->writePdfWrappedTextSized($pdf, 165, 37, $address, 55, 3.5, 2, 8);
        }
    }

    /**
     * 生命保険料控除：一般／介護医療／個人年金の各行を書く。
     * 扶養控除申告書（writeFuyoPersonRow）と同じ書き方：区分ごとにブロックを分け、
     * 各フィールドの行は「基準Y + $rowOffset」を呼び出しの中に直接書く。
     * 座標・フォントサイズ・文字間・最大幅がすべて1行で見えるので、他のフィールドを
     * 探さずにその行だけを個別に調整できる。行を増やす場合はHOKEN_ROW_CAPACITYも増やすこと。
     */
    private function writeHokenLifeInsuranceRow(Fpdi $pdf, array $row, string $section, int $index, array $nenTyo, int $targetYear, bool $hasDependentUnder23, int $templateYear = 2025): void
    {
        $modern = $templateYear >= 2026;
        $company = (string) ($row['insurance_company'] ?? '');
        $type = (string) ($row['insurance_type'] ?? '');
        $period = (string) ($row['insurance_period'] ?? '');
        $contractor = (string) ($row['policy_holder_name'] ?? '');
        $recipient = (string) ($row['beneficiary_name'] ?? '');
        $appliedSystem = trim((string) ($row['applied_system'] ?? ''));
        $amount = (string) ($row['declared_amount'] ?? '');

        // 一般生命
        if ($section === 'general') {
            $rowOffset = $modern ? $index * 7.0 - 10.7 : $index * 8.0;
            if ($modern) {
                $this->writePdfTextInBox($pdf, 22, 62 + $rowOffset, 24, 5.3, $company, 7);
            } else {
                $this->writePdfWrappedTextSized($pdf, 22.0, 62.0 + $rowOffset, $company, 25, 3.0, 2, 7);
            }
            $this->writePdfWrappedTextSized($pdf, 48.0, 62.0 + $rowOffset, $type, 11, 3.0, 2, 7);
            $this->writePdfTextSized($pdf, 63.0, 63.0 + $rowOffset, $period, 6.5, 16);
            $this->writePdfWrappedTextSized($pdf, 75.0, 63.0 + $rowOffset, $contractor, 18, 3.0, 2, 7);
            $this->writePdfWrappedTextSized($pdf, 94.0, 63.0 + $rowOffset, $recipient, 18, 3.0, 2, 7);
            // 「新・旧」は左右に印字されているため、Yは行のまま、Xだけ左(新)・右(旧)にずらす。
            if (str_contains($appliedSystem, '新')) {
                $this->drawPdfCircleMark($pdf, 125.5, 64.5 + $rowOffset, 1.8);
            } elseif (str_contains($appliedSystem, '旧')) {
                $this->drawPdfCircleMark($pdf, 129.0, 64.5 + $rowOffset, 1.8);
            }
            $this->writePdfTextRightSized($pdf, 148.0, 64.0 + $rowOffset, $amount, 8, 16);

            // 「(a)のうち新/旧保険料等の合計額」欄(A/B)と、その計算式Ⅰ・Ⅱの中間結果(①②③④)。
            // 区分の合計欄なので1回だけ書けばよい（1行目だけ書く）。
            if ($index === 0) {
                $a = $this->money($nenTyo['shin_seimei_fee'] ?? 0);
                $b = $this->money($nenTyo['kyu_seimei_fee'] ?? 0);
                // 年齢23歳未満の扶養親族を有する場合の新生命保険料の特例（令和8・9年分限定、
                // 一般生命保険料のみ対象。介護医療・個人年金は対象外なので通常の計算式Ⅰのまま）。
                // 国税庁「令和8年分 年末調整のしかた」17ページで確認済み（2026-09-12）。
                $useNewGeneralSpecial = ($targetYear === 2026 || $targetYear === 2027) && $hasDependentUnder23;
                $calc1 = $useNewGeneralSpecial
                    ? $this->hokenNewLifeInsuranceCalcUnder23Special($a)
                    : $this->hokenLifeInsuranceCalc1($a);
                $calc2 = $this->hokenLifeInsuranceCalc2($b);
                $generalCombinedCap = $useNewGeneralSpecial ? 60000.0 : 40000.0;
                $combined = min($calc1 + $calc2, $generalCombinedCap);
                $chosen = max($calc2, $combined);

                if ($modern) {
                    $ordinary = $this->hokenLifeInsuranceCalc1($a);
                    $this->writePdfTextRightSized($pdf, 53, 81, (string) ($nenTyo['shin_seimei_fee'] ?? ''), 7, 16);
                    $this->writePdfTextRightSized($pdf, 58, 94.5, (string) ($nenTyo['kyu_seimei_fee'] ?? ''), 7, 16);
                    $this->writePdfTextRightSized($pdf, 118.5, 81, number_format($ordinary, 0), 7, 14);
                    $this->writePdfTextRightSized($pdf, 158.5, 81, number_format(min($ordinary + $calc2, 40000), 0), 7, 14);
                    if ($hasDependentUnder23) {
                        $this->writePdfTextRightSized($pdf, 118.5, 87.5, number_format($calc1, 0), 7, 14);
                        $this->writePdfTextRightSized($pdf, 158.5, 87.5, number_format($combined, 0), 7, 14);
                    }
                    $this->writePdfTextRightSized($pdf, 118.5, 94.5, number_format($calc2, 0), 7, 14);
                    $this->writePdfTextRightSized($pdf, 158.5, 94.5, number_format($chosen, 0), 7, 14);
                    $this->drawPdfCircleMark($pdf, 60.2, $hasDependentUnder23 ? 88.0 : 80.1, 1.5);
                } else {
                $this->writePdfTextRightSized($pdf, 56.0, 96.0, (string) ($nenTyo['shin_seimei_fee'] ?? ''), 7, 16); // A
                $this->writePdfTextRightSized($pdf, 56.0, 104.0, (string) ($nenTyo['kyu_seimei_fee'] ?? ''), 7, 16); // B
                $this->writePdfTextRightSized($pdf, 113.0, 96.0, number_format($calc1, 0), 7, 14); // Aを計算式Iに当てはめた額
                $this->writePdfTextRightSized($pdf, 155.0, 96.0, number_format($combined, 0), 7, 14); // 計(①+②)を最高40,000円で頭打ち
                $this->writePdfTextRightSized($pdf, 113.0, 104.0, number_format($calc2, 0), 7, 14); // Bを計算式IIに当てはめた額
                $this->writePdfTextRightSized($pdf, 155.0, 104.0, number_format($chosen, 0), 7, 14); // ②と③のいずれか大きい金額
                }
            }
            return;
        }

        // 介護保険
        if ($section === 'nursing') {
            // 介護医療保険料には新・旧の区分が存在しないため丸印は出さない。
            $rowOffset = $modern ? $index * 7.5 - 11.5 : $index * 8.0;
            if ($modern) {
                $this->writePdfTextInBox($pdf, 22, 111 + $rowOffset, 24, 5.3, $company, 7);
            } else {
                $this->writePdfWrappedTextSized($pdf, 22.0, 111.0 + $rowOffset, $company, 25, 3.0, 2, 7);
            }
            $this->writePdfWrappedTextSized($pdf, 48.0, 111.0 + $rowOffset, $type, 11, 3.0, 2, 7);
            $this->writePdfTextSized($pdf, 63.0, 111.0 + $rowOffset, $period, 6.5, 16);
            $this->writePdfWrappedTextSized($pdf, 75.0, 111.0 + $rowOffset, $contractor, 18, 3.0, 2, 7);
            $this->writePdfWrappedTextSized($pdf, 94.0, 111.0 + $rowOffset, $recipient, 18, 3.0, 2, 7);
            $this->writePdfTextRightSized($pdf, 148.0, 111.0 + $rowOffset, $amount, 8, 16);

            // 「(a)の金額の合計額」欄(C)と、計算式Ⅰの中間結果(⑦)。区分の合計欄なので1行目だけ書く。
            if ($index === 0) {
                $c = $this->money($nenTyo['kaigo_fee'] ?? 0);
                $calc = $this->hokenLifeInsuranceCalc1($c);
                $this->writePdfTextRightSized($pdf, 56.0, $modern ? 123.5 : 135.0, (string) ($nenTyo['kaigo_fee'] ?? ''), 7, 16); // C
                $this->writePdfTextRightSized($pdf, 155.0, $modern ? 123.5 : 135.0, number_format($calc, 0), 7, 14); // ⑦
            }
            return;
        }

        // pension（個人年金）
        $rowOffset = $modern ? $index * 7.7 - 11.7 : $index * 6.0;
        if ($modern) {
            $this->writePdfTextInBox($pdf, 22, 141 + $rowOffset, 24, 5.3, $company, 7);
        } else {
            $this->writePdfWrappedTextSized($pdf, 22.0, 141.0 + $rowOffset, $company, 25, 3.0, 2, 7);
        }
        $this->writePdfWrappedTextSized($pdf, 48.0, 141.0 + $rowOffset, $type, 11, 3.0, 2, 7);
        $this->writePdfTextSized($pdf, 63.0, 141.0 + $rowOffset, $period, 6.5, 16);
        $this->writePdfWrappedTextSized($pdf, 75.0, 141.0 + $rowOffset, $contractor, 18, 3.0, 2, 7);
        $this->writePdfWrappedTextSized($pdf, 94.0, 141.0 + $rowOffset, $recipient, 18, 3.0, 2, 7);
        // 「新・旧」は左右に印字されているため、Yは行のまま、Xだけ左(新)・右(旧)にずらす。
        if (str_contains($appliedSystem, '新')) {
            $this->drawPdfCircleMark($pdf, $modern ? 125.5 : 124.0, ($modern ? 143.5 : 141.0) + $rowOffset, 1.8);
        } elseif (str_contains($appliedSystem, '旧')) {
            $this->drawPdfCircleMark($pdf, $modern ? 129.0 : 128.0, ($modern ? 143.5 : 141.0) + $rowOffset, 1.8);
        }
        $this->writePdfTextRightSized($pdf, 148.0, 141.0 + $rowOffset, $amount, 8, 16);
        $pensionStart = (string) ($row['pension_payment_start_date'] ?? '');
        if ($modern && $pensionStart !== '') {
            $this->fillPdfRect($pdf, 100.8, 144.7 + $rowOffset, 21, 2.4, [255, 255, 255]);
        }
        $this->writePdfTextSized($pdf, $modern ? 101.0 : 73.0, 145.0 + $rowOffset, $pensionStart, $modern ? 6.0 : 6.5, 18);

        // 「(a)のうち新/旧保険料等の合計額」欄(D/E)と、計算式Ⅰ・Ⅱの中間結果。1行目だけ書く。
        if ($index === 0) {
            $d = $this->money($nenTyo['shin_nenkin_fee'] ?? 0);
            $e = $this->money($nenTyo['kyu_nenkin_fee'] ?? 0);
            $calc1 = $this->hokenLifeInsuranceCalc1($d);
            $calc2 = $this->hokenLifeInsuranceCalc2($e);
            $combined = min($calc1 + $calc2, 40000.0);
            $chosen = max($calc2, $combined);

            $this->writePdfTextRightSized($pdf, 56.0, $modern ? 154.5 : 167.0, (string) ($nenTyo['shin_nenkin_fee'] ?? ''), 7, 16); // D
            $this->writePdfTextRightSized($pdf, 56.0, $modern ? 162.0 : 175.0, (string) ($nenTyo['kyu_nenkin_fee'] ?? ''), 7, 16); // E
            $this->writePdfTextRightSized($pdf, 113.0, $modern ? 154.5 : 167.0, number_format($calc1, 0), 7, 14); // ④(個人年金)
            $this->writePdfTextRightSized($pdf, 155.0, $modern ? 154.5 : 167.0, number_format($combined, 0), 7, 14); // ⑥
            $this->writePdfTextRightSized($pdf, 113.0, $modern ? 162.0 : 175.0, number_format($calc2, 0), 7, 14); // ⑤
            $this->writePdfTextRightSized($pdf, 155.0, $modern ? 162.0 : 175.0, number_format($chosen, 0), 7, 14); // ⑧
        }
    }

    /**
     * 地震保険料控除：地震／旧長期損害保険の各行を書く。書き方はwriteHokenLifeInsuranceRowと同じ。
     */
    private function writeHokenEarthquakeRow(Fpdi $pdf, array $row, string $section, int $index, array $nenTyo, int $templateYear = 2025): void
    {
        $modern = $templateYear >= 2026;
        $company = (string) ($row['insurance_company'] ?? '');
        $type = (string) ($row['insurance_type'] ?? '');
        $period = (string) ($row['insurance_period'] ?? '');
        // 「保険等の対象となった家屋等に居住又は家財を利用している者等の氏名」に対応する専用列が
        // mx_hokenに無いため、いったん beneficiary_name を流用する。
        $residentName = (string) ($row['beneficiary_name'] ?? '');
        $amount = (string) ($row['declared_amount'] ?? '');

        if ($section === 'earthquake') {
            $rowOffset = $modern ? $index * 14.34 - 8.0 : $index * 7.0;
            $this->writePdfWrappedTextSized($pdf, 172.0, 65.0 + $rowOffset, $company, 12, 3.0, 2, 7);
            $this->writePdfWrappedTextSized($pdf, 190.0, 65.0 + $rowOffset, $type, 16, 3.0, 2, 7);
            $this->writePdfTextSized($pdf, 205.0, 65.0 + $rowOffset, $period, 6.5, 14);
            $this->writePdfWrappedTextSized($pdf, 224.0, 65.0 + $rowOffset, $residentName, 18, 3.0, 2, 7);
            // 区分欄。印字済みの「地震」という文字を囲む欄なので真円ではなく横長の楕円にする。
            $this->drawPdfEllipseMark($pdf, 243.0, ($modern ? 66.8 : 63.5) + $rowOffset, 4.0, 2.0);
            $this->writePdfTextRightSized($pdf, 260.0, 65.0 + $rowOffset, $amount, 8, 16);

            // 「Ⓐのうち地震保険料の金額の合計額」欄(Ⓑ)。区分の合計欄なので1行目だけ書く。
            if ($index === 0 && !$modern) {
                $this->writePdfTextRightSized($pdf, 268.0, 87.0, (string) ($nenTyo['jishin_fee'] ?? ''), 7, 16);
            }
            return;
        }

        // old_long_term（旧長期損害保険）
        $rowOffset = $modern ? $index * 14.34 - 22.0 : $index * 7.0;
        $this->writePdfWrappedTextSized($pdf, 172.0, 79.0 + $rowOffset, $company, 12, 3.0, 2, 7);
        $this->writePdfWrappedTextSized($pdf, 190.0, 79.0 + $rowOffset, $type, 16, 3.0, 2, 7);
        $this->writePdfTextSized($pdf, 205.0, 79.0 + $rowOffset, $period, 6.5, 14);
        $this->writePdfWrappedTextSized($pdf, 224.0, 79.0 + $rowOffset, $residentName, 18, 3.0, 2, 7);
        // 区分欄。印字済みの「旧長期」という文字を囲む欄（3文字分なので地震より横幅を広めに）。
        $this->drawPdfEllipseMark($pdf, $modern ? 243.0 : 245.0, ($modern ? 86.8 : 77.5) + $rowOffset, 5.5, 2.0);
        $this->writePdfTextRightSized($pdf, 260.0, 79.0 + $rowOffset, $amount, 8, 16);

        // 「Ⓐのうち旧長期損害保険料の金額の合計額」欄(Ⓒ)。区分の合計欄なので1行目だけ書く。
        if ($index === 0 && !$modern) {
            $this->writePdfTextRightSized($pdf, 268.0, 88.0, (string) ($nenTyo['kyu_songai_fee'] ?? ''), 7, 16);
        }
    }

    /**
     * 計算式Ⅰ（新保険料等用）。テンプレート下部に印字されている表そのもの。
     * A、C又はDの金額に適用する。1円未満の端数は切り上げ（テンプレートの注記どおり）。
     */
    private function hokenLifeInsuranceCalc1(float $amount): float
    {
        return app(\App\Services\Admin\V2\YearEndAdjustment\YearEndInsuranceCalculationService::class)->newLife($amount);
    }

    /**
     * 年齢23歳未満の扶養親族を有する場合の、新生命保険料に係る一般生命保険料控除の特例
     * （令和8・9年分限定）。国税庁「令和8年分 年末調整のしかた」17ページで確認済み
     * （2026-09-12）。介護医療保険料・個人年金保険料には適用されない
     * （writeHokenLifeInsuranceRow()のgeneral区分・Aの金額(shin_seimei_fee)にのみ使う）。
     */
    private function hokenNewLifeInsuranceCalcUnder23Special(float $amount): float
    {
        return app(\App\Services\Admin\V2\YearEndAdjustment\YearEndInsuranceCalculationService::class)->newLifeUnder23($amount);
    }

    /**
     * 計算式Ⅱ（旧保険料等用）。テンプレート下部に印字されている表そのもの。
     * B又はEの金額に適用する。1円未満の端数は切り上げ（テンプレートの注記どおり）。
     */
    private function hokenLifeInsuranceCalc2(float $amount): float
    {
        return app(\App\Services\Admin\V2\YearEndAdjustment\YearEndInsuranceCalculationService::class)->oldLife($amount);
    }

    private function writeHokenSocialInsuranceRow(Fpdi $pdf, array $row, int $index, int $templateYear = 2025): void
    {
        $type = (string) ($row['insurance_type'] ?? '');
        $payTo = (string) ($row['insurance_company'] ?? '');
        // 「保険料を負担することになっている人の氏名」に対応する専用列が mx_hoken に無いため、
        // いったん policy_holder_name を流用する。
        $payer = (string) ($row['policy_holder_name'] ?? '');
        $amount = (string) ($row['declared_amount'] ?? '');

        $rowOffset = $templateYear >= 2026 ? $index * 7.62 - 1.7 : $index * 7.0;
        $this->writePdfWrappedTextSized($pdf, 172.0, 131.0 + $rowOffset, $type, 20, 3.0, 2, 7);
        $this->writePdfWrappedTextSized($pdf, 195.0, 131.0 + $rowOffset, $payTo, 25, 3.0, 2, 7);
        $this->writePdfWrappedTextSized($pdf, 225.0, 131.0 + $rowOffset, $payer, 20, 3.0, 2, 7);
        $this->writePdfTextRightSized($pdf, 268.0, 131.0 + $rowOffset, $amount, 7, 20);
    }

    /** @param list<array<string, string>> $rows */
    private function writeHokenSmallBusinessRow(Fpdi $pdf, array $rows, string $kind, int $templateYear = 2025): void
    {
        if ($rows === []) {
            return;
        }

        // 帳票側の枠は種類ごとに1行だけしかないため、同じ種類が複数行あれば合算して1つの金額にする。
        $amount = 0.0;
        foreach ($rows as $row) {
            $amount += $this->money($row['declared_amount'] ?? 0);
        }

        // 小規模企業共済等掛金控除欄：種類は帳票に印字済みの4行固定。
        // 機構の共済契約 y=155／企業型年金 y=162／個人型年金 y=169／心身障害者扶養共済 y=176
        $rowY = [
            'kikou' => 155.0,
            'kigyo' => 162.0,
            'kojin' => 169.0,
            'shinshin' => 176.0,
        ];

        if ($templateYear >= 2026) {
            $rowY = ['kikou' => 163.8, 'kigyo' => 172.0, 'kojin' => 180.4, 'shinshin' => 188.5];
        }
        $this->writePdfTextRightSized($pdf, $templateYear >= 2026 ? 274.0 : 288.0, $rowY[$kind], number_format($amount, 0), 7, 20);
    }

    private function writeHokenAggregateSection(Fpdi $pdf, array $nenTyo, int $templateYear = 2025): void
    {
        // 要確認：生命保険料控除額（一般・介護医療・新旧個人年金から国税庁の計算式で算出した最終額。
        // 帳票側では再計算せず mx_nen_tyo.seimei_fee_kou の保存値をそのまま表示する）
        $seimeiTotal = (string) ($nenTyo['seimei_fee_kou'] ?? '');
        $this->writePdfTextRightSized($pdf, 155.0, $templateYear >= 2026 ? 176.5 : 193.0, $seimeiTotal, 8, 16);

        // 要確認：地震保険料控除額（mx_nen_tyo.jishun_fee_kou の保存値をそのまま表示）
        $jishunTotal = (string) ($nenTyo['jishun_fee_kou'] ?? '');
        $this->writePdfTextRightSized($pdf, 268.0, 114.0, $jishunTotal, 8, 16);

        // 社会保険料控除欄「合計（控除額）」
        $syahoTotal = (string) ($nenTyo['shin_syaho_fee_kou'] ?? '');
        $this->writePdfTextRightSized($pdf, 268.0, 147.0, $syahoTotal, 7, 20);

        // 小規模企業共済等掛金控除欄「合計（控除額）」
        $kyosaiTotal = (string) ($nenTyo['shun_kigyou_fee_kou'] ?? '');
        $this->writePdfTextRightSized($pdf, 268.0, 197.0, $kyosaiTotal, 7, 20);
    }

    // ==========================================================================
    // 保険料控除申告書 ここまで
    // ==========================================================================

    // ==========================================================================
    // 基礎控除申告書・扶養控除申告書・源泉徴収簿・源泉徴収票 の共通ルーティング
    // (kisoPreview/fuyoPreview/gensenBoPreview/gensenHyouPreview)
    // 4帳票とも同じ templatePreview() → copyPdfTemplateToPreview() を経由する。
    // 各帳票固有の座標書き込みは write*Header()/write*Preview() 側にある
    // （下の writeFuyoHeader からが扶養控除申告書、writeKisoPreview が基礎控除申告書、
    // 　writeGensenHyouPreview が源泉徴収票、writeGensenBoPreview が源泉徴収簿）。
    // ==========================================================================

    public function kisoPreview(int $applicationId)
    {
        return $this->templatePreview($applicationId, 'kiso_koujyo_shinkoku', 'kiso_koujyo_shinkoku');
    }

    public function fuyoPreview(int $applicationId)
    {
        return $this->templatePreview($applicationId, 'fuyo_koujyo_shinkoku', 'fuyo_koujyo_shinkoku');
    }

    /**
     * 対象年の全スタッフ分の指定帳票を、会社ごとにまとめて1つのPDFに連続出力する。
     * report=テンプレートキー（bulkReportOptions()の中から選ぶ）、company_idを指定すれば
     * その会社のスタッフだけに絞る。並び順は会社→スタッフID。
     *
     * 対応帳票を増やすときは、下のmatchに1行追加するだけでよい形にしてある
     * （帳票ごとの座標書き込みはwrite*Preview()側、ここは「誰のページを何枚生成するか」だけを扱う）。
     */
    public function bulkPreview(Request $request)
    {
        $targetYear = (int) $request->query('target_year', date('Y'));
        if ($targetYear < 2000 || $targetYear > 2100) {
            $targetYear = (int) date('Y');
        }
        $companyId = trim((string) $request->query('company_id', ''));
        $templateKey = trim((string) $request->query('report', ''));
        abort_unless(array_key_exists($templateKey, $this->bulkReportOptions()), 404);

        $applications = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->whereYear('year_end', $targetYear)
            ->get();

        $targets = [];
        foreach ($applications as $application) {
            $staffId = trim((string) ($application->staff_id ?? ''));
            if ($staffId === '') {
                continue;
            }

            $staff = $this->staffDetail($staffId, $application->section ?? null);
            $staffCompanyId = trim((string) ($staff['company_id'] ?? ''));
            if ($companyId !== '' && $staffCompanyId !== $companyId) {
                continue;
            }

            $targets[] = [
                'application' => $application,
                'staff_id' => $staffId,
                'staff' => $staff,
                'company_id' => $staffCompanyId,
            ];
        }

        usort(
            $targets,
            static fn(array $a, array $b): int => [$a['company_id'], $a['staff_id']] <=> [$b['company_id'], $b['staff_id']]
        );

        $templatePath = $this->yearEndPdfTemplatePath($targetYear, $templateKey);

        $pdf = new Fpdi('P', 'mm');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        foreach ($targets as $target) {
            // kiso/gensenBo/gensenHyouはnenTyo（mx_nen_tyoの保存値）が要る。fuyoは使わない。
            $nenTyo = $this->nenTyoDetail($target['application'], $target['staff_id'], $targetYear);
            $target['staff']['tax_amount'] = $nenTyo['tax_amount'] ?? null;

            if ($templateKey === 'hoken_koujyo_shinkoku') {
                // 保険料控除申告書だけは他の帳票と違い、テンプレート自体のページ数ではなく
                // 本人の保険料データ量でページ数が変わる（hokenPreview()と同じ理由）。
                // テンプレートの1ページ目を必要な枚数だけ複製する。
                $grouped = $this->groupHokenRows($this->hokenRows($target['staff_id'], $targetYear));
                $templateYear = (int) basename(dirname($templatePath));
                $hokenPageCount = $this->hokenPageCount($grouped, $templateYear);
                $pdf->setSourceFile($templatePath);
                for ($pageIndex = 0; $pageIndex < $hokenPageCount; $pageIndex++) {
                    $templateId = $pdf->importPage(1);
                    $size = $pdf->getTemplateSize($templateId);
                    $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
                    $pdf->useTemplate($templateId);
                    $this->writeHokenPreviewPage($pdf, $targetYear, $target['staff'], $nenTyo, $grouped, $pageIndex, $templateYear);
                }
                continue;
            }

            $pageCount = $pdf->setSourceFile($templatePath);
            if ($templateKey === 'gensen_tyoushu_bo') $pageCount = min($pageCount, 1);
            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                $templateId = $pdf->importPage($pageNo);
                $size = $pdf->getTemplateSize($templateId);
                $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
                $pdf->useTemplate($templateId);
                if ($pageNo === 1) {
                    match ($templateKey) {
                        'fuyo_koujyo_shinkoku' => $this->writeFuyoPreview($pdf, $target['staff_id'], $targetYear, $target['staff'], (int) basename(dirname($templatePath)), $nenTyo),
                        'kiso_koujyo_shinkoku' => $this->writeKisoPreview($pdf, $nenTyo, $target['staff_id'], $targetYear, $target['staff'], (int) basename(dirname($templatePath))),
                        'gensen_tyoushu_bo' => $this->writeGensenBoPreview($pdf, $target['staff_id'], $targetYear, $target['staff'], $nenTyo, (int) basename(dirname($templatePath))),
                        'gensen_tyoushu_hyou' => $this->writeGensenHyouPreview($pdf, $target['staff'], $nenTyo, $targetYear),
                    };
                }
            }
        }

        $previewDir = storage_path("app/year_end/previews/{$targetYear}");
        if (!is_dir($previewDir)) {
            mkdir($previewDir, 0775, true);
        }
        $outputPath = $previewDir . "\\{$templateKey}_bulk" . ($companyId !== '' ? "_{$companyId}" : '') . '.pdf';
        $pdf->Output($outputPath, 'F');

        return response()->file($outputPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $templateKey . '_bulk_' . $targetYear . '.pdf"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function gensenBoPreview(int $applicationId)
    {
        return $this->templatePreview($applicationId, 'gensen_tyoushu_bo', 'gensen_tyoushu_bo');
    }

    public function gensenHyouPreview(int $applicationId)
    {
        return $this->templatePreview($applicationId, 'gensen_tyoushu_hyou', 'gensen_tyoushu_hyou');
    }

    private function templatePreview(int $applicationId, string $templateKey, string $outputKey)
    {
        [$application, $staffId, $targetYear] = $this->yearEndApplicationContext($applicationId);
        $templatePath = $this->yearEndPdfTemplatePath($targetYear, $templateKey);
        $staff = $this->staffDetail($staffId, $application->section ?? null);
        $nenTyo = $this->nenTyoDetail($application, $staffId, $targetYear);

        $previewDir = storage_path("app/year_end/previews/{$targetYear}/{$staffId}");
        $staff['tax_amount'] = $nenTyo['tax_amount'] ?? null;
        if (!is_dir($previewDir)) {
            mkdir($previewDir, 0775, true);
        }

        $outputPath = $previewDir . '\\' . $outputKey . '.pdf';
        $this->copyPdfTemplateToPreview(
            $templatePath,
            $outputPath,
            function (Fpdi $pdf, int $pageNo) use ($templateKey, $templatePath, $staffId, $targetYear, $staff, $nenTyo): void {
                if ($pageNo !== 1) {
                    return;
                }

                // 帳票ごとに write*Preview() が自分の write*Header() を自分で呼ぶ（中継ぎ
                // ディスパッチャは廃止。各帳票で座標を個別に合わせる以上、共通化する意味が
                // なく、かえって「どこでヘッダーを書いているか」を辿りにくくしていたため）。
                if ($templateKey === 'gensen_tyoushu_bo') {
                    $this->writeGensenBoPreview($pdf, $staffId, $targetYear, $staff, $nenTyo, (int) basename(dirname($templatePath)));
                }
                if ($templateKey === 'gensen_tyoushu_hyou') {
                    $this->writeGensenHyouPreview($pdf, $staff, $nenTyo, $targetYear);
                }
                if ($templateKey === 'kiso_koujyo_shinkoku') {
                    $this->writeKisoPreview($pdf, $nenTyo, $staffId, $targetYear, $staff, (int) basename(dirname($templatePath)));
                }
                if ($templateKey === 'fuyo_koujyo_shinkoku') {
                    $this->writeFuyoPreview($pdf, $staffId, $targetYear, $staff, (int) basename(dirname($templatePath)), $nenTyo);
                }
            },
            $templateKey === 'gensen_tyoushu_bo' ? 1 : null
        );

        // hokenPreview()と同じ理由でキャッシュを無効化する（座標調整時にブラウザが古いPDFを使い回すのを防ぐ）。
        return response()->file($outputPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $outputKey . '_' . $targetYear . '_' . $staffId . '.pdf"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    private function copyPdfTemplateToPreview(string $templatePath, string $outputPath, ?callable $writer = null, ?int $maxPages = null): void
    {
        $pdf = new Fpdi('P', 'mm');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pageCount = $pdf->setSourceFile($templatePath);
        if ($maxPages !== null) $pageCount = min($pageCount, $maxPages);

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $templateId = $pdf->importPage($pageNo);
            $size = $pdf->getTemplateSize($templateId);
            $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
            $pdf->useTemplate($templateId);
            if ($writer) {
                $writer($pdf, $pageNo);
            }
        }

        $pdf->Output($outputPath, 'F');
    }

    // ==========================================================================
    // 扶養控除申告書 (fuyo_koujyo_shinkoku) ここから
    // ==========================================================================

    private function writeFuyoHeader(Fpdi $pdf, array $staff): void
    {
        $staffName = trim((string) ($staff['staff_name'] ?? ''));
        $staffFuri = trim((string) ($staff['staff_name_furi'] ?? ''));
        $address = trim((string) ($staff['address'] ?? ''));
        $postNum = preg_replace('/\D+/', '', trim((string) ($staff['post_num'] ?? ''))) ?? '';
        if ($postNum !== '') {
            $postNum = str_pad($postNum, 7, '0', STR_PAD_LEFT);
        }
        $birthday = $this->formatPdfJapaneseDate($staff['birthday'] ?? null);
        $myNumber = trim((string) ($staff['my_number'] ?? ''));
        $companyName = trim((string) ($staff['company_name'] ?? ''));
        $companyNumber = trim((string) ($staff['corporate_number'] ?? ''));
        $companyAddress = trim((string) ($staff['company_address'] ?? ''));
        $headHouse = trim((string) ($staff['head_house'] ?? ''));
        $houseRelationship = trim((string) ($staff['relationship'] ?? ''));
        $spouse = trim((string) ($staff['spouse'] ?? ''));
        $taxAmount = trim((string) ($staff['tax_amount'] ?? ''));
        $pdf->SetTextColor(255, 0, 0);

        // 会社欄
        $this->writePdfTextSized($pdf, 62, 15, $companyName, 11, 42);
        $this->writePdfDigitsSized($pdf, 60, 27, $companyNumber, 4.4, 8);
        $this->writePdfWrappedTextSized($pdf, 61, 34, $companyAddress, 58, 4.0, 2, 7);

        // 本人欄
        $this->writePdfTrackedTextSized($pdf, 142, 11.5, $staffFuri, 7, 1.4, 28);
        $this->writePdfTextSized($pdf, 142, 17, $staffName, 9, 28);

        // 本人欄：生年月日の元号などを隠す枠。調整中は色付き、確定後は [255, 255, 255] にする。
        $birthdayEraseColor = [255, 240, 120];
        $staffBirthdayEraseX = 204.5;
        $staffBirthdayEraseY = 12.0;
        $staffBirthdayEraseW = 40.0;
        $staffBirthdayEraseH = 4.4;
        $this->fillPdfRect($pdf, $staffBirthdayEraseX, $staffBirthdayEraseY, $staffBirthdayEraseW, $staffBirthdayEraseH, $birthdayEraseColor);
        $this->writePdfTextSized($pdf, 210, 13, $birthday, 7, 28);

        $this->writePdfTextSized($pdf, 210, 18, $headHouse, 8, 22);
        $this->writePdfTextSized($pdf, 210, 25, $houseRelationship, 8, 12);
        $this->writePdfDigitsSized($pdf, 136, 26, $myNumber, 4.5, 8);

        // 本人欄：郵便番号（左3桁・右4桁）
        if ($postNum !== '') {
            $this->writePdfTextSized($pdf, 148, 31, substr($postNum, 0, 3), 7, 6);
            $this->writePdfTextSized($pdf, 160, 31, substr($postNum, 3), 7, 8);
        }
        $this->writePdfTextInBox($pdf, 142, 35, 60, 5.0, $address, 7);

        // 本人欄：配偶者の有無
        $circle = '〇';
        if ($spouse === '1') {
            $this->writePdfTextSized($pdf, 233.0, 33.0, $circle, 12, 4);
        } elseif ($spouse === '0' || $spouse === '2') {
            $this->writePdfTextSized($pdf, 239.0, 33.0, $circle, 12, 4);
        }

        // 本人欄：甲欄
        if (str_contains($taxAmount, '甲')) {
            $this->writePdfTextSized($pdf, 253.0, 35.0, $circle, 11, 4);
        }
    }
    private function writeFuyoPreview(Fpdi $pdf, string $staffId, int $targetYear, array $staff, int $templateYear = 2025, array $nenTyo = []): void
    {
        // 会社・本人欄はこの帳票専用のwriteFuyoHeader()で書く（中継ぎディスパッチャ廃止、
        // writeKisoPreview()と同じ理由）。
        $this->writeFuyoHeader($pdf, $staff);

        $rows = $this->fuyoRows($staffId, $targetYear);
        $spouseRows = [];
        $dependentRows = [];
        $under16Rows = [];

        foreach ($rows as $row) {
            $relationship = trim((string) ($row['fuyo_relationship'] ?? ''));
            $age = $this->calculationService->ageAtYearEnd($row['fuyo_birthday'] ?? null, $targetYear);
            $isTarget = ((string) ($row['deduction_target'] ?? '')) === '1';

            $spouseRelationships = ['夫', '妻', '配偶者'];
            if (in_array($relationship, $spouseRelationships, true)) {
                if ($this->calculationService->isWithholdingSpouse($row, $nenTyo, $targetYear)) {
                    $spouseRows[] = $row;
                }
                continue;
            }

            if (!$isTarget) {
                continue;
            }

            if ($age < 16) {
                $under16Rows[] = $row;
            } else {
                $dependentRows[] = $row;
            }
        }

        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetFont('kozminproregular', '', 7);

        // A欄：源泉控除対象配偶者
        foreach (array_slice($spouseRows, 0, 1) as $index => $row) {
            $this->writeFuyoPersonRow($pdf, $row, 'spouse', $index);
        }

        // B欄：控除対象扶養親族（16歳以上）
        foreach (array_slice($dependentRows, 0, 4) as $index => $row) {
            $this->writeFuyoPersonRow($pdf, $row, 'dependent', $index, $targetYear, $templateYear);
        }

        // 16歳未満の扶養親族欄
        foreach (array_slice($under16Rows, 0, 2) as $index => $row) {
            $this->writeFuyoPersonRow($pdf, $row, 'under16', $index);
        }

        // C欄：障害者、寡婦、ひとり親又は勤労学生
        $this->writeFuyoDisabilitySection($pdf, $rows);
    }

    private function writeFuyoPersonRow(Fpdi $pdf, array $row, string $section, int $index, int $targetYear = 2025, int $templateYear = 2025): void
    {
        $name = (string) ($row['fuyo_name'] ?? '');
        $furi = (string) ($row['fuyo_name_furi'] ?? '');
        $relationship = (string) ($row['fuyo_relationship'] ?? '');
        $relationshipLabel = $relationship === '妻' ? '' : $relationship;
        $income = $this->formatPdfMoney($row['fuyo_shunyu'] ?? null);
        $address = (string) ($row['fuyo_address'] ?? '');

        $pdf->SetTextColor(255, 0, 0);

        // 扶養欄：生年月日の元号などを隠す枠。調整中は色付き、確定後は [255, 255, 255] にする。
        $birthdayEraseColor = [255, 240, 120];

        if ($section === 'spouse') {
            // A欄：源泉控除対象配偶者
            $rowOffset = $index * 11.4;
            $this->writePdfTrackedTextSized($pdf, 40.0, 58.5 + $rowOffset, $furi, 7, 1.4, 24);
            $this->writePdfTextSized($pdf, 42.0, 65.0 + $rowOffset, $name, 8, 24);
            $this->writePdfDigitsSized($pdf, 72.0, 60.0 + $rowOffset, (string) ($row['fuyo_my_number'] ?? ''), 4.45, 8);
            $this->writePdfTextSized($pdf, 83.0, 63.0 + $rowOffset, $relationshipLabel, 8, 10);

            // A欄：生年月日の元号などを隠す枠
            $this->fillPdfRect($pdf, 90, 64.5 + $rowOffset, 31.0, 5.0, $birthdayEraseColor);
            $this->writePdfTextSized($pdf, 95.0, 65.0 + $rowOffset, $this->formatPdfJapaneseDate($row['fuyo_birthday'] ?? null), 8, 18);

            $this->writePdfTextRightSized($pdf, 160.0, 63.0 + $rowOffset, $income, 7, 16);

            $this->writePdfWrappedTextSized($pdf, 203.0, 60.0 + $rowOffset, $address, 28, 3.7, 2, 7);
            return;
        }

        if ($section === 'under16') {
            // 16歳未満の扶養親族欄
            $rowOffset = $index * 11.7;
            $this->writePdfTrackedTextSized($pdf, 39.0, 178.5 + $rowOffset, $furi, 7, 1.4, 24);
            $this->writePdfTextSized($pdf, 42.0, 182.0 + $rowOffset, $name, 8, 24);
            $this->writePdfDigitsSized($pdf, 69.0, 181.0 + $rowOffset, (string) ($row['fuyo_my_number'] ?? ''), 4.3, 8);
            $this->writePdfTextSized($pdf, 121.0, 181.0 + $rowOffset, $relationshipLabel, 7, 10);

            // 16歳未満欄：生年月日の元号などを隠す枠
            $this->fillPdfRect($pdf, 128, 179.5 + $rowOffset, 17.0, 5.4, $birthdayEraseColor);
            $this->writePdfTextSized($pdf, 128.0, 181.0 + $rowOffset, $this->formatPdfJapaneseDateShort($row['fuyo_birthday'] ?? null), 8, 18);

            $this->writePdfTextRightSized($pdf, 235.0, 181.0 + $rowOffset, $income, 7, 16);
            $this->writePdfWrappedTextSized($pdf, 146.0, 179.0 + $rowOffset, $address, 38, 3.7, 2, 7);
            return;
        }

        // B欄：控除対象扶養親族（16歳以上）
        $rowOffset = $index * 14.1;
        $residencePosition = $this->fuyoElderlyResidenceCheck($row, $targetYear);
        if ($residencePosition !== null) {
            $this->drawPdfCheckMark($pdf, 127.9, $residencePosition + $rowOffset);
        }
        if ($this->calculationService->isSpecifiedDependent((object) $row, $targetYear)) {
            // 令和8年様式は「特定親族」が追加され、特定扶養親族の枠が下へ移動。
            $this->drawPdfCheckMark($pdf, 127.95, ($templateYear >= 2026 ? 82.36 : 80.95) + $rowOffset);
        }
        $this->writePdfTrackedTextSized($pdf, 40.0, 70.5 + $rowOffset, $furi, 7, 1.4, 24);
        $this->writePdfTextSized($pdf, 42.0, 78.0 + $rowOffset, $name, 8, 24);
        $this->writePdfDigitsSized($pdf, 72.0, 74.0 + $rowOffset, (string) ($row['fuyo_my_number'] ?? ''), 4.45, 8);
        $this->writePdfTextSized($pdf, 78.0, 80.0 + $rowOffset, $relationshipLabel, 8, 10);

        // B欄：生年月日の元号などを隠す枠
        $this->fillPdfRect($pdf, 90, 78.5 + $rowOffset, 31.0, 5.0, $birthdayEraseColor);
        $this->writePdfTextSized($pdf, 95.0, 80.0 + $rowOffset, $this->formatPdfJapaneseDate($row['fuyo_birthday'] ?? null), 8, 18);

        $this->writePdfTextRightSized($pdf, 160.0, 76.0 + $rowOffset, $income, 7, 16);

        $this->writePdfWrappedTextSized($pdf, 203.0, 73.0 + $rowOffset, $address, 28, 3.7, 2, 7);
    }

    /** 老人扶養親族の「同居老親等／その他」。不明な登録値を別居と推定しない。 */
    private function fuyoElderlyResidenceCheck(array $row, int $targetYear): ?float
    {
        $residence = trim((string) ($row['kyojyu'] ?? ''));
        if (!in_array($residence, ['同居', '別居'], true)) return null;
        $birthday = str_replace('/', '-', substr(trim((string) ($row['fuyo_birthday'] ?? '')), 0, 10));
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthday, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || $birthday > sprintf('%04d-01-01', $targetYear - 69)) return null;
        $relationship = trim((string) ($row['fuyo_relationship'] ?? ''));
        if ($relationship === '' || in_array($relationship, ['夫', '妻', '配偶者'], true)) return null;
        $ascendants = ['父', '母', '祖父', '祖母', '曾祖父', '曾祖母', '曽祖父', '曽祖母', '義父', '義母',
            '夫の父', '夫の母', '妻の父', '妻の母', '配偶者の父', '配偶者の母',
            '夫の祖父', '夫の祖母', '妻の祖父', '妻の祖母', '配偶者の祖父', '配偶者の祖母'];
        return $residence === '同居' && in_array($relationship, $ascendants, true) ? 72.4 : 75.3;
    }
    private function writeFuyoDisabilitySection(Fpdi $pdf, array $rows): void
    {
        $disabledRows = [];
        $counts = [
            'same_household_special' => 0,
            'special' => 0,
            'general' => 0,
        ];

        foreach ($rows as $row) {
            $failure = trim((string) ($row['failure_judgment'] ?? ''));
            if ($failure === '') {
                continue;
            }

            $name = trim((string) ($row['fuyo_name'] ?? ''));
            $notebook = trim((string) ($row['failure_notebook'] ?? ''));
            $kyojyu = trim((string) ($row['kyojyu'] ?? ''));
            $isSpecial = in_array($failure, ['A1', 'A2', '1級', '2級'], true);

            if ($isSpecial && $kyojyu === '同居') {
                $counts['same_household_special']++;
            } elseif ($isSpecial) {
                $counts['special']++;
            } else {
                $counts['general']++;
            }

            $parts = array_values(array_filter([$name, $notebook, $failure], static fn($value): bool => trim((string) $value) !== ''));
            if ($parts !== []) {
                $disabledRows[] = implode('　', $parts);
            }
        }

        $total = array_sum($counts);
        if ($total <= 0) {
            return;
        }

        $pdf->SetTextColor(255, 0, 0);

        // C欄：障害者チェック
        $this->writePdfTextSized($pdf, 35.5, 127.0, 'レ', 9, 4);

        // C欄：障害者人数（同居特別、特別、その他）
        if ($counts['same_household_special'] > 0) {
            $this->writePdfTextRightSized($pdf, 101.5, 134.5, (string) $counts['same_household_special'], 7, 4);
        }
        if ($counts['special'] > 0) {
            $this->writePdfTextRightSized($pdf, 101.5, 140.5, (string) $counts['special'], 7, 4);
        }
        if ($counts['general'] > 0) {
            $this->writePdfTextRightSized($pdf, 101.5, 132.5, (string) $counts['general'], 7, 4);
        }

        // C欄：障害者又は勤労学生の内容（名前、障害手帳、等級）
        foreach (array_slice($disabledRows, 0, 2) as $index => $detail) {
            $this->writePdfTextSized($pdf, 132.0, 133.5 + ($index * 4.0), $detail, 7, 48);
        }
    }

    // ==========================================================================
    // 扶養控除申告書 ここまで／基礎控除申告書 (kiso_koujyo_shinkoku) ここから
    // ==========================================================================

    /**
     * 基礎控除申告書：年・整理番号・あなたの氏名・給与の支払者名（左上の共通ヘッダー部分）。
     * 以前は4帳票共通のwriteYearEndTemplateHeader()内の配列にまとめられていて見つけにくかったため、
     * 他の帳票（writeFuyoHeader等）と同じく、この帳票専用の関数として分離している。
     */
    private function writeKisoHeader(Fpdi $pdf, string $staffId, int $targetYear, array $staff, string $yearEnd): void
    {
        // 色は帳票全体で1箇所（ここ）だけで決める。確定後にこの数値を黒等へ変えれば全体に反映される。
        $pdf->SetTextColor(255, 0, 0);

        $staffName = trim((string) ($staff['staff_name'] ?? ''));
        $staffFuri = trim((string) ($staff['staff_name_furi'] ?? ''));
        $address = trim((string) ($staff['address'] ?? ''));
        $companyName = trim((string) ($staff['company_name'] ?? ''));
        $companyNumber = trim((string) ($staff['corporate_number'] ?? ''));
        $companyAddress = trim((string) ($staff['company_address'] ?? ''));

        // $this->writePdfText($pdf, 18, 14, "{$targetYear}年");
        // $this->writePdfText($pdf, 42, 14, $staffId);

        // 給与の支払者欄（他の帳票と同じく、文字詰めは使わずwritePdfTextSizedの自然な文字送りに統一）
        $this->writePdfTextSized($pdf, 67, 14, $companyName, 11, 36);
        $this->writePdfDigitsSized($pdf, 66, 22, $companyNumber, 4.6, 10);
        $this->writePdfWrappedTextSized($pdf, 67, 29, $companyAddress, 55, 3.5, 2, 8);

        // あなた（本人）欄
        $this->writePdfTrackedTextSized($pdf, 147, 14, $staffFuri, 7, 1.2, 20);
        $this->writePdfTextSized($pdf, 147, 20, $staffName, 11, 36);
        $this->writePdfTextInBox($pdf, 147, 28, 82, 4.7, $address, 8);

        // if ($yearEnd !== '') {
        //     $this->writePdfText($pdf, 122, 19, $yearEnd, 18);
        // }
    }

    /**
     * 基礎控除申告書プレビュー。
     *
     * この帳票は「基礎控除申告書（左パネル）」と「配偶者控除等申告書（右パネル）」が
     * 1枚に同居しており、パネルの境界は概ね x=127 付近（左パネル x=15〜125／右パネル x=128〜285）。
     * 元のコードはこの境界を無視した座標になっており、値が隣のパネルの見出し文字に
     * 重なって表示される不具合があったため、テンプレートに実測グリッド（10mm刻み）を重ねて
     * 座標を確認済み。
     *
     * 以下のうち ✔確認済み は実測グリッドで枠内着地を確認したもの、要確認 は
     * パネル間の重なりは解消したが、枠の中心までは実測できていないもの（実帳票で最終確認推奨）。
     */
    private function writeKisoPreview(Fpdi $pdf, array $nenTyo, string $staffId, int $targetYear, array $staff, int $templateYear = 2025): void
    {
        // 会社・本人欄はこの帳票専用のwriteKisoHeader()で書く（以前は全帳票共通の
        // ディスパッチャ経由で呼ばれていたが、実質どの帳票も専用関数に丸投げするだけの
        // 中継ぎで、帳票ごとに座標を合わせる必要がある以上ここに共通化する意味がなかった
        // ため廃止し、各帳票が自分のwrite*Preview()から直接自分のヘッダーを呼ぶ形に統一した）。
        $this->writeKisoHeader($pdf, $staffId, $targetYear, $staff, trim((string) ($nenTyo['year_end'] ?? '')));

        // 色はここ1箇所だけで決める（writeKisoHeaderと共通の値）。関数の途中で変えない。
        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetFont('kozminproregular', '', 8);

        $familyRows = $this->fuyoRows($staffId, $targetYear);
        $adjustedIncome = isset($nenTyo['shotoku_deduction']) ? $this->pdfNumber(max(0, $this->money($nenTyo['shotoku_deduction']) - $this->money($nenTyo['tyosei_koujyo'] ?? 0))) : '';

        // 基礎控除申告書（左パネル）。各行フォントサイズを個別に指定できるようwritePdfTextRightSizedを使う。
        $this->writePdfTextRightSized($pdf, 70, 52, (string) ($nenTyo['bonus_kyuyo_sum'] ?? ''), 8, 22); // ✔確認済み：(1)給与所得 の 収入金額
        $this->writePdfTextRightSized($pdf, 100, 52, $adjustedIncome, 8, 22); // (1)給与所得（所得金額調整控除後）
        $this->writePdfTextRightSized($pdf, 100, 70, $adjustedIncome, 8, 22); // 合計所得金額の見積額
        $this->writePdfTextRightSized($pdf, 98, 86, $this->kisoBunruiDisplaySymbol((string) ($nenTyo['kiso_bunrui'] ?? ''), $targetYear), 9, 22); // ✔確認済み：区分Ⅰ「（左のA〜Cを記載）」枠
        $this->writePdfTextRightSized($pdf, 103, 104, (string) ($nenTyo['kiso_koujyo'] ?? ''), 8, 22); // 要確認：基礎控除の額

        // 配偶者控除等申告書（右パネル）
        // どちらもhaigu_shotoku（本人申告値）を使う。実運用では配偶者に他の所得があっても
        // 合算した金額をhaigu_shotokuへ直接手入力しているため、給与所得の所得金額欄と
        // 合計所得金額の見積額欄は同じ値でよい（2026年8月、ユーザー確認済み）。

        // 所得金額調整控除申告書（下部）。ここは金額欄ではなく、適用の条件となった扶養家族の
        // 氏名・フリガナ・生年月日・マイナンバー・住所・所得金額を記載する欄。
        // 要確認：tyosei_koujyo_select（"扶養親族が23歳未満"等の長い説明文）を、幅22mmの
        // 小さい枠にそのまま流し込んでいたのが直近の「データ相違」の原因だったため削除。
        // 適用理由は末尾で、保存された選択肢に対応するチェック枠へ転記する。
        // $this->writePdfTextRightSized($pdf, 184, 184, (string) ($nenTyo['tyosei_koujyo'] ?? ''), 8, 22); // ✔確認済み：所得金額調整控除額

        // 要確認：適用の条件となった家族の特定。実データで確認できた区分は「扶養親族が23歳未満」の
        // みのため、現時点ではその場合（対象年12/31時点で23歳未満・控除対象の扶養親族）のみ対応。
        // 他の区分（本人が特別障害者／同一生計配偶者が特別障害者 等）は実データが無く未確認のため
        // 対象者の特定ロジックを追加していない。
        $adjustmentTargetRow = null;
        if (trim((string) ($nenTyo['tyosei_koujyo_select'] ?? '')) === '扶養親族が23歳未満') {
            foreach ($familyRows as $row) {
                $relationship = trim((string) ($row['fuyo_relationship'] ?? ''));
                if (in_array($relationship, ['夫', '妻', '配偶者'], true)) {
                    continue;
                }
                if ((int) ($row['deduction_target'] ?? 0) !== 1) {
                    continue;
                }
                if ($this->calculationService->ageAtYearEnd($row['fuyo_birthday'] ?? null, $targetYear) < 23) {
                    $adjustmentTargetRow = $row;
                    break;
                }
            }
        }

        if ($adjustmentTargetRow !== null) {
            // 要確認：座標は仮置き。氏名・フリガナ・マイナンバー・住所・所得金額（収入金額）。
            $this->writePdfTrackedTextSized($pdf, 115.0, 190.0, (string) ($adjustmentTargetRow['fuyo_name_furi'] ?? ''), 7, 1.2, 20);
            $this->writePdfTextSized($pdf, 112.0, 194.0, (string) ($adjustmentTargetRow['fuyo_name'] ?? ''), 10, 24);
            $this->writePdfDigitsSized($pdf, 140.0, 185.0, (string) ($adjustmentTargetRow['fuyo_my_number'] ?? ''), 4.3, 10);
            $this->writePdfWrappedTextSized($pdf, 140.0, 195.0, (string) ($adjustmentTargetRow['fuyo_address'] ?? ''), 50, 3.5, 2, 7);
            $this->writePdfTextRightSized($pdf, 220.0, 196.0, $this->pdfNumber($adjustmentTargetRow['fuyo_shunyu'] ?? 0), 8, 22);

            // 生年月日：他の家族欄と同じく、印字済みの元号チェック欄が透けて見えないよう
            // 一旦マスク枠を敷いてから日付を書く（塗り色・枠サイズは仮置き）。
            $this->fillPdfRect($pdf, 192.0, 184.5, 40.0, 5.0, [255, 240, 120]);
            $this->writePdfTextSized($pdf, 194.0, 185.0, $this->formatPdfJapaneseDate($adjustmentTargetRow['fuyo_birthday'] ?? null), 8, 20);
        }

        // 要確認：配偶者控除等申告書（右パネル）に配偶者の氏名・フリガナ・個人番号・生年月日が
        // 控除対象として登録された配偶者だけ印字する。まる扶A欄の源泉控除対象とは要件が異なる。
        // 座標は仮置きなので実帳票を見ながら調整してください。
        $spouseRow = null;
        foreach ($familyRows as $row) {
            if ((int) ($row['deduction_target'] ?? 0) === 1
                && in_array(trim((string) ($row['fuyo_relationship'] ?? '')), ['夫', '妻', '配偶者'], true)) {
                $spouseRow = $row;
                break;
            }
        }

        if ($spouseRow !== null) {
            // 配偶者がいない場合は、計算時の初期値（①・0）も印字しない。
            $this->writePdfTextRightSized($pdf, 190, 75, (string) ($nenTyo['haigu_shotoku'] ?? ''), 8, 22);
            $this->writePdfTextRightSized($pdf, 190, 90, (string) ($nenTyo['haigu_shotoku'] ?? ''), 8, 22);
            $this->writePdfTextRightSized($pdf, 272.5, 87, app(\App\Services\Admin\V2\YearEndAdjustment\YearEndKisoCheckService::class)->spouseCategorySymbol($nenTyo, $spouseRow, $targetYear), 8, 22);
            $this->writePdfTextRightSized($pdf, 265, 105, (string) ($nenTyo['haigu_deduction'] ?? ''), 8, 22);
            $this->writePdfTextRightSized($pdf, 265, 116, (string) ($nenTyo['haigu_toku_deduction'] ?? ''), 8, 22);
            // 印字時だけ半角カナに統一し、既存の半角向け文字間隔を維持する。保存値は変えない。
            $spouseFuri = mb_convert_kana((string) ($spouseRow['fuyo_name_furi'] ?? ''), 'k', 'UTF-8');
            $this->writePdfTrackedTextSized($pdf, 128.0, 53.0, $spouseFuri, 7, 1.2, 20);
            $this->writePdfTextSized($pdf, 128.0, 58.0, (string) ($spouseRow['fuyo_name'] ?? ''), 10, 24);
            $this->writePdfDigitsSized($pdf, 163.0, 48.0, (string) ($spouseRow['fuyo_my_number'] ?? ''), 4.3, 10);

            // 生年月日：扶養控除申告書と同じく、印字済みの元号チェック欄が透けて見えないよう
            // 一旦マスク枠を敷いてから日付を書く。fillPdfRectは塗りつぶし色しか変えないので
            // 文字色を戻す必要はない（関数先頭で設定した色のまま）。
            // 塗り色・枠サイズは仮置きなので調整してください。
            $this->fillPdfRect($pdf, 216.0, 47.5, 58.0, 5.0, [255, 240, 120]);
            $this->writePdfTextSized($pdf, 220.0, 48.0, $this->formatPdfJapaneseDate($spouseRow['fuyo_birthday'] ?? null), 8, 20);
        }

        $marks = app(\App\Services\Admin\V2\YearEndAdjustment\YearEndKisoCheckService::class)->marks($nenTyo, $spouseRow, $targetYear, $templateYear);
        foreach ($marks as $mark) {
            $this->drawPdfCheckMark($pdf, $mark['x'], $mark['y']);
        }
    }

    private function drawPdfCheckMark(Fpdi $pdf, float $x, float $y): void
    {
        // 字体依存の記号を使わず、2本の線で約1.4mmのチェックを描く。
        $pdf->SetDrawColor(255, 0, 0);
        $pdf->SetLineWidth(0.22);
        $pdf->Line($x - 0.65, $y, $x - 0.15, $y + 0.55);
        $pdf->Line($x - 0.15, $y + 0.55, $x + 0.75, $y - 0.65);
        $pdf->SetLineWidth(0.2);
    }

    /**
     * mx_nen_tyo.kiso_bunrui に保存されている説明文（例:「655万円超900万円以下」、
     * 旧Access運用に合わせた細かい所得区分そのもの）を、帳票の枠に印字するA/B/Cの
     * 記号に変換する。保存値は細かい区分のまま変えない。年度によって細かい区分の
     * 行数が変わるため、文字列を直接パースせずServiceのkisoBunruiSymbolForLabel()で
     * その年の表と突き合わせて求める。
     */
    private function kisoBunruiDisplaySymbol(string $label, int $targetYear): string
    {
        return $this->calculationService->kisoBunruiSymbolForLabel($label, $targetYear);
    }

    // ==========================================================================
    // 基礎控除申告書 ここまで／源泉徴収票 (gensen_tyoushu_hyou) ここから
    // ==========================================================================

    /**
     * 源泉徴収票プレビュー（受給者交付用）。
     *
     * テンプレートは元々「税務署提出用（左）＋受給者交付用（右）」の横並び2部構成だったが、
     * 税務署提出は別途電子申告するため使わず、本人に渡す受給者交付用だけを切り出して
     * storage/app/templates/year_end/{年}-gensen_tyoushu_hyou.pdf を作り直した
     * （旧ファイルは同フォルダに .bak で残置）。そのため現在のテンプレートは148.5mm×210mmの
     * 単票で、以下の座標はその単票内の位置になる。
     *
     * 元のコードは実際の枠より大きくy座標がずれており（例：支払金額の行がy=65だが
     * 実際は y≈16、扶養親族等の数の行がy=112だが実際はy≈50）、テンプレートに実測グリッド
     * （10mm刻み）を重ねて座標を確認・修正済み。
     * ✔確認済み は実測グリッドで行の位置を確認したもの、要確認 は行は合わせたが
     * 細かい列幅までは実測できていないもの（実帳票で最終確認推奨）。
     */
    private function writeGensenHyouPreview(Fpdi $pdf, array $staff, array $nenTyo, int $targetYear): void
    {
        // 色は帳票全体で1箇所（ここ）だけで決める。確定後にこの数値を黒等へ変えれば全体に
        // 反映される（以前はここが中継ぎディスパッチャ側の青固定(0,0,180)、ここから下が
        // 別の色、と2箇所に分かれていた）。
        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetFont('kozminproregular', '', 8);

        // 表題「令和◯年分」（中継ぎディスパッチャ廃止、writeKisoPreview()と同じ理由でここに移動）。
        // テンプレートに「令和」は印字済みなので、西暦のままではなく令和の年数だけ書く
        // （テンプレートは storage/app/templates/year_end/{年}-....pdf と年ごとに別ファイルなので、
        // このシステムの対象年である限り令和で確定してよい）。
        $this->writePdfTextSized($pdf, 46.3, 2.5, (string) ($targetYear - 2018), 12);

        $staffName = trim((string) ($staff['staff_name'] ?? ''));
        $staffFuri = trim((string) ($staff['staff_name_furi'] ?? ''));
        $address = trim((string) ($staff['address'] ?? ''));
        $companyName = trim((string) ($staff['company_name'] ?? ''));
        $companyAddress = trim((string) ($staff['company_address'] ?? ''));
        $companyTel = trim((string) ($staff['company_tel'] ?? ''));

        // 要確認：支払を受ける者 住所又は居所／氏名。フリガナは元データに存在するのに
        // このPDFだけ書き忘れていたため追加（writeGensenBoHeader()と同じ、氏名の少し上に
        // 詰め字で書く形を踏襲）。座標は仮置き。
        $this->writePdfWrappedTextSized($pdf, 21, 16, $address, 39, 5.5, 2, 9);
        $this->writePdfTrackedTextSized($pdf, 110, 23, $staffFuri, 6, 1.2, 20);
        $this->writePdfTextSized($pdf, 110, 27, $staffName, 8, 30);

        // 要確認：受給者生年月日。枠が「元号｜年｜月｜日」で分かれているため、
        // formatPdfJapaneseDate()のような結合済み文字列（例：令和7年3月25日）ではなく、
        // 元号・年・月・日をそれぞれ別の枠に書く。元号は記号(S等)ではなく「昭和」のように
        // 漢字で書く（要望により記号表記から変更）。
        // 座標は仮置き（黄色は座標合わせ用、確定したら白 [255, 255, 255] に変える）。
        $birthdayParts = $this->japaneseEraParts($staff['birthday'] ?? null);
        // $this->fillPdfRect($pdf, 108, 190, 40, 4, [255, 255, 0]);
        $this->writePdfTextSized($pdf, 113, 181, $birthdayParts['era'], 8, 10);
        $this->writePdfTextRightSized($pdf, 131, 181, $birthdayParts['year'], 8, 8);
        $this->writePdfTextRightSized($pdf, 137, 181, $birthdayParts['month'], 8, 8);
        $this->writePdfTextRightSized($pdf, 144, 181, $birthdayParts['day'], 8, 8);

        // 要確認：種別。このシステムでは給与・賞与以外（退職手当等）を扱わないため固定文字。
        // 座標は支払金額欄のすぐ左を仮置き。
        $this->writePdfTextSized($pdf, 12, 38, '給与・賞与', 8, 24);

        // ✔確認済み：支払金額｜給与所得控除後の金額（調整控除後）｜所得控除の額の合計額｜源泉徴収税額
        // 要確認：この4枠は百万の位で縦線が印字されており、1つの文字列をそのまま右寄せで
        // 書くと線と重なって見づらい（線を避けて分割配置するのは枠幅の実測が必要で手間なため、
        // 他の帳票の生年月日欄と同じく白塗りで線ごと隠してから数字を書く方式にした。
        // 塗り範囲・数字の位置とも仮置きなので、綺麗に消えるか実帳票で確認してください。
        // 4枠それぞれ別々に書く（ループでまとめると、1枠だけ位置やサイズを微調整したい時に
        // 他の枠も一緒に動いてしまうため、あえて分けている。塗り色は座標合わせ中は見やすい
        // 黄色のままにしていて、確定後に白（[255, 255, 255]）へ変える想定）。
        $this->fillPdfRect($pdf, 41, 36.2, 20, 6.8, [255, 255, 0]);
        $this->writePdfTextRightSized($pdf, 57, 38, (string) ($nenTyo['bonus_kyuyo_sum'] ?? ''), 8, 16);

        $this->fillPdfRect($pdf, 68, 36.2, 20, 6.8, [255, 255, 0]);
        $this->writePdfTextRightSized($pdf, 85, 38, isset($nenTyo['shotoku_deduction']) ? $this->pdfNumber(max(0, $this->money($nenTyo['shotoku_deduction']) - $this->money($nenTyo['tyosei_koujyo'] ?? 0))) : '', 8, 16);

        $this->fillPdfRect($pdf, 95, 36.2, 20, 6.8, [255, 255, 0]);
        $this->writePdfTextRightSized($pdf, 112, 38, (string) ($nenTyo['shotoku_deduction_sum'] ?? ''), 8, 16);

        $this->fillPdfRect($pdf, 123, 36.2, 20, 6.8, [255, 255, 0]);
        $this->writePdfTextRightSized($pdf, 138, 38, (string) ($nenTyo['nentyo_nen_tax'] ?? ''), 8, 16);

        // ✔確認済み：社会保険料等の金額｜生命保険料の控除額｜地震保険料の控除額｜住宅借入金等特別控除の額
        // 要確認：社会保険料等の金額は給与天引き分（kyu_syaho_fee_kou）だけでなく、国保等の
        // 自己申告分（shin_syaho_fee_kou、YearEndCalculationServiceのshotokuDeductionSum計算で
        // 両方が加算されている）も含めた合計にする必要があったが、天引き分のみ表示していた。
        $this->fillPdfRect($pdf, 10, 66.4, 20, 6.9, [255, 255, 0]);
        $syahoTotalForGensen = $this->money($nenTyo['kyu_syaho_fee_kou'] ?? 0) + $this->money($nenTyo['shin_syaho_fee_kou'] ?? 0);
        $this->writePdfTextRightSized($pdf, 54.5, 68, $this->pdfNumber($syahoTotalForGensen), 8, 16);
        $this->writePdfTextRightSized($pdf, 82.7, 68, (string) ($nenTyo['seimei_fee_kou'] ?? ''), 8, 16);
        $this->writePdfTextRightSized($pdf, 109.8, 68, (string) ($nenTyo['jishun_fee_kou'] ?? ''), 8, 16);
        $this->writePdfTextRightSized($pdf, 138, 68, (string) ($nenTyo['jyu_kari_kou'] ?? ''), 8, 16);

        // 要確認：基礎控除の額｜所得金額調整控除額｜国民年金保険料等の金額。
        // テンプレートは148.5mm幅の単票のため、社会保険料等の行(x=10〜138)の右側には
        // 続けて置けない。別行(y=80)に分けて配置する。
        // 基礎控除申告書・源泉徴収簿では既に表示している列(kiso_koujyo/tyosei_koujyo)が
        // 源泉徴収票側に無かったため追加。
        $this->writePdfTextRightSized($pdf, 118, 117, $this->pdfNumberOrBlank($nenTyo['kiso_koujyo'] ?? 0), 7, 16);
        $this->writePdfTextRightSized($pdf, 142, 117, $this->pdfNumberOrBlank($nenTyo['tyosei_koujyo'] ?? 0), 7, 16);

        // 国民年金保険料等の金額：shin_syaho_fee_kou（申告社会保険料控除）は国保等も
        // 含めた社会保険料の合計で、国民年金だけの内訳列がmx_nen_tyoに無いため、
        // mx_hoken（保険料控除申告書の生データ）からinsurance_type/categoryに「国民年金」を
        // 含む行だけ抽出して合算する（groupHokenRowsのsocial_insurance区分と同じ絞り込み方）。
        $kokuminNenkinSum = 0.0;
        foreach ($this->hokenRows((string) ($staff['staff_id'] ?? ''), $targetYear) as $hokenRow) {
            $category = trim((string) ($hokenRow['category'] ?? ''));
            $insuranceType = trim((string) ($hokenRow['insurance_type'] ?? ''));
            if (str_contains($category, '社会保険') && str_contains($insuranceType, '国民年金')) {
                $kokuminNenkinSum += $this->money($hokenRow['declared_amount'] ?? 0);
            }
        }
        $this->writePdfTextRightSized($pdf, 118, 111, $this->pdfNumberOrBlank($kokuminNenkinSum), 7, 16);

        // 要確認：生命保険料の金額の内訳（新生命・旧生命・介護医療・新個人年金・旧個人年金）。
        // 保険料控除申告書（writeHokenLifeInsuranceRow）で使っている生の申告額と同じ列を、
        // ここでは再計算せずそのまま表示する。座標は仮置き。0円は空欄にする
        // （pdfNumberOrBlank、未申告で常に0になる人と実際に0円申告の人を区別できないため）。
        $this->writePdfTextRightSized($pdf, 39, 93, $this->pdfNumberOrBlank($nenTyo['shin_seimei_fee'] ?? 0), 7, 14);
        $this->writePdfTextRightSized($pdf, 65, 93, $this->pdfNumberOrBlank($nenTyo['kyu_seimei_fee'] ?? 0), 7, 14);
        $this->writePdfTextRightSized($pdf, 89, 93, $this->pdfNumberOrBlank($nenTyo['kaigo_fee'] ?? 0), 7, 14);
        $this->writePdfTextRightSized($pdf, 115, 93, $this->pdfNumberOrBlank($nenTyo['shin_nenkin_fee'] ?? 0), 7, 14);
        $this->writePdfTextRightSized($pdf, 145, 93, $this->pdfNumberOrBlank($nenTyo['kyu_nenkin_fee'] ?? 0), 7, 14);

        // 要確認：地震保険料の内訳（うち旧長期損害保険料）。0円は空欄。
        $this->writePdfTextRightSized($pdf, 130, 74, $this->pdfNumberOrBlank($nenTyo['kyu_songai_fee'] ?? 0), 7, 14);

        // 要確認：控除対象扶養親族等の数（老人・特定・その他・障害者など）のサブ列。
        // 行はy≈50に修正したが、各サブ列の幅は概算のため実帳票で列を確認してください。
        // まだ一部のサブ列しか実装できていないため、0と未実装（空欄）が混在して見分けが
        // つかない状態になっていた。全サブ列が揃うまでの暫定措置として、0はpdfCount()で
        // 空欄扱いにする（本当に0件なのか未実装なのか区別できないより、揃って見える方を優先）。
        // 要確認：この枠は「配偶者の有無」ではなく「配偶者控除（通常）の有無」。マークが付くのは
        // haigu_deduction（配偶者控除）が発生している時だけで、haigu_toku_deduction（配偶者特別
        // 控除）だけの場合は付かない、とのユーザー確認（2026-08-15）。haigu_kou_umu列は両方の
        // どちらかが有れば「有り」になる列で、この区別ができないため使わない。
        $this->writePdfTextRightSized($pdf, 9, 57, $this->money($nenTyo['haigu_deduction'] ?? 0) > 0 ? '〇' : '', 8, 6);
        $this->writePdfTextRightSized($pdf, 58, 57, $this->pdfCount($nenTyo['toku_fu'] ?? null), 8, 6);
        $this->writePdfTextRightSized($pdf, 64, 57, $this->pdfCount($nenTyo['rou_dou'] ?? null), 8, 6);
        $this->writePdfTextRightSized($pdf, 71, 57, $this->pdfCount($nenTyo['rou_dou_gai'] ?? null), 8, 6);
        $this->writePdfTextRightSized($pdf, 84, 57, $this->pdfCount($nenTyo['fuyo_ta'] ?? null), 8, 6);
        $this->writePdfTextRightSized($pdf, 112, 57, $this->pdfCount($nenTyo['dependent_under_16'] ?? null), 8, 6);
        $this->writePdfTextRightSized($pdf, 134, 57, $this->pdfCount($nenTyo['shougai_ta'] ?? null), 8, 6);

        // 要確認：配偶者(特別)控除の額。haigu_deduction（配偶者控除）とhaigu_toku_deduction
        // （配偶者特別控除）は同時に両方付くことはない前提で合算して1枠に書く
        // （docs/rules/year_end_adjustment/03_calculation.md参照）。座標は仮置き。
        $haiguKojoGaku = $this->money($nenTyo['haigu_deduction'] ?? 0) + $this->money($nenTyo['haigu_toku_deduction'] ?? 0);
        $this->writePdfTextRightSized($pdf, 40.5, 57, $this->pdfNumberOrBlank($haiguKojoGaku), 8, 16);

        // 要確認：配偶者の合計所得金額（haigu_shotoku）。摘要欄あたりの仮置きブロックから
        // 正式な枠に昇格（ラベル無し・赤固定も解除。関数冒頭のSetTextColorに従う）。
        $this->writePdfTextRightSized($pdf, 91.5, 114, $this->pdfNumberOrBlank($nenTyo['haigu_shotoku'] ?? 0), 7, 16);

        // 要確認：特定親族特別控除の額（tokutei_shinzoku_tokubetsu_koujo、令和7年分〜の新控除。
        // docs/rules/year_end_adjustment/03_calculation.md参照）。座標は仮置き。
        $this->writePdfTextRightSized($pdf, 40.5, 70, $this->pdfNumberOrBlank($nenTyo['tokutei_shinzoku_tokubetsu_koujo'] ?? 0), 8, 16);

        // 要確認：配偶者・控除対象扶養親族等・16歳未満の扶養親族の氏名／フリガナ。
        // 分類（配偶者／扶養親族／16歳未満）は扶養控除申告書(writeFuyoPreview)と同じ
        // ロジックを流用する。座標は仮置き（3ブロックとも縦に並べる想定）。
        $staffIdForFuyo = (string) ($staff['staff_id'] ?? '');
        $gensenSpouseRows = [];
        $gensenDependentRows = [];
        $gensenUnder16Rows = [];
        foreach ($this->fuyoRows($staffIdForFuyo, $targetYear) as $fuyoRow) {
            if (((string) ($fuyoRow['deduction_target'] ?? '')) !== '1') {
                continue;
            }
            $relationship = trim((string) ($fuyoRow['fuyo_relationship'] ?? ''));
            if (in_array($relationship, ['夫', '妻', '配偶者'], true)) {
                $gensenSpouseRows[] = $fuyoRow;
                continue;
            }
            if ($this->calculationService->ageAtYearEnd($fuyoRow['fuyo_birthday'] ?? null, $targetYear) < 16) {
                $gensenUnder16Rows[] = $fuyoRow;
            } else {
                $gensenDependentRows[] = $fuyoRow;
            }
        }

        foreach (array_slice($gensenSpouseRows, 0, 1) as $row) {
            $spouseFuri = mb_convert_kana((string) ($row['fuyo_name_furi'] ?? ''), 'k', 'UTF-8');
            $this->writePdfTrackedTextSized($pdf, 30.0, 109.0, $spouseFuri, 6, 1.2, 20);
            $this->writePdfTextSized($pdf, 30.0, 112.0, (string) ($row['fuyo_name'] ?? ''), 8, 24);
        }
        foreach (array_slice($gensenDependentRows, 0, 4) as $index => $row) {
            $rowOffset = $index * 11.5;
            $this->writePdfTrackedTextSized($pdf, 30.0, 121.0 + $rowOffset, (string) ($row['fuyo_name_furi'] ?? ''), 6, 1.2, 20);
            $this->writePdfTextSized($pdf, 30.0, 124.0 + $rowOffset, (string) ($row['fuyo_name'] ?? ''), 8, 24);
        }
        foreach (array_slice($gensenUnder16Rows, 0, 4) as $index => $row) {
            $rowOffset = $index * 5.0;
            $this->writePdfTrackedTextSized($pdf, 90.0, 121.0 + $rowOffset, (string) ($row['fuyo_name_furi'] ?? ''), 6, 1.2, 20);
            $this->writePdfTextSized($pdf, 90.0, 124.0 + $rowOffset, (string) ($row['fuyo_name'] ?? ''), 8, 24);
        }

        // 要確認：乙欄。生年月日欄と同じく背景マスクは不要（枠は素の空欄）。〇を書くだけ。
        $taxAmountLabel = trim((string) ($nenTyo['tax_amount'] ?? ''));
        if (str_contains($taxAmountLabel, '乙')) {
            $this->writePdfTextSized($pdf, 32.5, 181, '〇', 10, 4);
        }

        // 要確認：中途就・退職。就職・退職とも「今年」に発生した場合のみ〇と年月日を書く
        // （mx_staffs.nyu_date/tai_dateの年がtargetYearと一致する時だけ）。背景マスクは不要。
        // 生年月日欄と同じく「元号｜年｜月｜日」を別々の枠に書く（japaneseEraParts()を共用）。
        $nyuDate = trim((string) ($staff['nyu_date'] ?? ''));
        if ($nyuDate !== '') {
            try {
                if ((int) (new \DateTimeImmutable($nyuDate))->format('Y') === $targetYear) {
                    $nyuParts = $this->japaneseEraParts($nyuDate);
                    $this->writePdfTextSized($pdf, 78, 181, '〇', 10, 4);
                    // $this->writePdfTextSized($pdf, 22, 181, $nyuParts['era'], 8, 10);
                    $this->writePdfTextRightSized($pdf, 91, 180, $nyuParts['year'], 7, 8);
                    $this->writePdfTextRightSized($pdf, 98, 180, $nyuParts['month'], 7, 8);
                    $this->writePdfTextRightSized($pdf, 104, 180, $nyuParts['day'], 7, 8);
                }
            } catch (\Throwable $e) {
                throw \Illuminate\Validation\ValidationException::withMessages(['date'=>'入退社日が不正です。保存内容を確認してください。']);
            }
        }
        $taiDate = trim((string) ($staff['tai_date'] ?? ''));
        if ($taiDate !== '') {
            try {
                if ((int) (new \DateTimeImmutable($taiDate))->format('Y') === $targetYear) {
                    $taiParts = $this->japaneseEraParts($taiDate);
                    $this->writePdfTextSized($pdf, 82, 181, '〇', 10, 4);
                    // $this->writePdfTextSized($pdf, 67, 181, $taiParts['era'], 8, 10);
                    $this->writePdfTextRightSized($pdf, 91, 183, $taiParts['year'], 7, 8);
                    $this->writePdfTextRightSized($pdf, 98, 183, $taiParts['month'], 7, 8);
                    $this->writePdfTextRightSized($pdf, 104, 183, $taiParts['day'], 7, 8);
                }
            } catch (\Throwable $e) {
                throw \Illuminate\Validation\ValidationException::withMessages(['date'=>'入退社日が不正です。保存内容を確認してください。']);
            }
        }

        // 要確認：支払者（会社）欄 住所（居所）又は所在地／氏名又は名称／電話番号。
        // company_address・company_tel（mx_companies由来）は取得済みなのに書き忘れて
        // いたため追加。「支払を受ける者」欄が住所→氏名の順（16→27、11mm差）だったのに
        // 揃えて、会社名の上に住所を置く。テンプレートは148.5mm幅の単票（クラス冒頭の
        // コメント参照）なので、x=150のような右寄せはページ外になる。電話番号は会社名の
        // すぐ下に仮置き。座標はいずれも仮置きなので実帳票で確認してください。
        $this->writePdfWrappedTextSized($pdf, 30, 194, $companyAddress, 90, 3.5, 2, 8);
        $this->writePdfTextSized($pdf, 30, 201, $companyName, 8, 55);
        $this->writePdfTextSized($pdf, 112, 201, $companyTel, 7, 40);
        // 会社印。24mmが実物の角印サイズ（ファイル名の「角印24mm」の通り、縮小しない）。
        // 位置は会社名の右横あたりに仮置き（座標は実帳票で確認してください）。
        $this->writePdfCompanySeal($pdf, $staff, 80, 185, 24);

        // 要確認：以下はまだ実枠の位置を確認していない項目をまとめて摘要欄あたりに仮置きする。
        // 該当者が出た時にその項目だけ実枠へ移す想定（ラベル付きなので何の値か分かる）。
        // 色はここだけ赤を明示的に固定する（関数冒頭のSetTextColorは帳票確定後に黒等へ
        // 変える想定だが、この仮置きブロックは正式な位置に移すまでずっと赤のままにしたい
        // という要望のため、あえて共有の色変数を使わずベタ書きする）。
        // ページ高は約210mmしかなく、以前はy=210〜218と余白を超えたページ外に書いていて
        // 何も表示されていなかった（2026-08-15判明）。y=205〜209の3行に収める。
        $pdf->SetTextColor(255, 0, 0);

        // 摘要欄：年末調整をしない人（対象外／退職済／乙欄）は「年調未済」と書く。
        // resolveApplicationStatus()と同じ判定を使う（mx_staffsのtai_date/tax_amountからの
        // 自動判定も含めて一致させるため、ここだけの簡易判定を持たない）。
        // 定額減税・前職情報の文言はAccessの実物で確認中のため、摘要欄の実枠位置が
        // 確定するまでこのブロックにまとめて仮置きする。
        $applicationStatusForGensen = $this->resolveApplicationStatus((object) $nenTyo, $staff);
        if (in_array($applicationStatusForGensen, ['excluded', 'retired', 'otsu'], true)) {
            $this->writePdfTextSized($pdf, 15, 75, '年調未済', 8, 60);
        }

        // チェック欄9項目（乙欄はtax_amountで別途対応済みなのでここには含めない）。
        // 値は他の年調フラグ列と同じく'1'で該当とみなす。縦に並べる余白が無いため1行に詰める。
        $gensenFlagLabels = [
            'minor' => '未成年者',
            'foreigner' => '外国人',
            'death_retire' => '死亡退職',
            'disaster' => '災害者',
            'hon_shougai_toku' => '本人特別障害者',
            'hon_shougai_ta' => '本人一般障害者',
            'hitori_oya' => 'ひとり親',
            'kafu' => '寡婦',
            'student' => '勤労学生',
        ];
        $gensenFlagTexts = [];
        foreach ($gensenFlagLabels as $flagColumn => $flagLabel) {
            if (((string) ($nenTyo[$flagColumn] ?? '')) === '1') {
                $gensenFlagTexts[] = '〇' . $flagLabel;
            }
        }
        if ($gensenFlagTexts !== []) {
            // 該当フラグが多く2行に折り返した場合、209+2.5=211.5でページ高210mmを超えるため
            // y=206開始・行間2.0に詰めて2行目でも208まで(ページ内)に収める。
            $this->writePdfWrappedTextSized($pdf, 15, 206, implode(' ', $gensenFlagTexts), 130, 2.0, 2, 6);
        }
    }

    // ==========================================================================
    // 源泉徴収票 ここまで／源泉徴収簿 (gensen_tyoushu_bo) ここから
    // ==========================================================================

    /**
     * 源泉徴収簿：会社（支払者）欄・本人欄（左上の共通ヘッダー部分）。
     * 他の帳票（writeKisoHeader等）と同じく、この帳票専用の関数として分離している。
     * 座標は他帳票からの類推の仮置きなので実帳票で確認してください（要確認）。
     */
    private function writeGensenBoHeader(Fpdi $pdf, string $staffId, array $staff): void
    {
        // 要確認：会社名ではなく部署名（本人の所属店舗名）を書く欄だったため、
        // mx_stores.store_name を使う（staffDetail()側でsection→store_codeの
        // 紐付けから取得済み）。
        $departmentName = trim((string) ($staff['store_name'] ?? ''));
        $staffName = trim((string) ($staff['staff_name'] ?? ''));
        $staffFuri = trim((string) ($staff['staff_name_furi'] ?? ''));
        $birthday = $this->formatPdfJapaneseDate($staff['birthday'] ?? null);
        $address = trim((string) ($staff['address'] ?? ''));
        $postNum = preg_replace('/\D+/', '', trim((string) ($staff['post_num'] ?? ''))) ?? '';
        if ($postNum !== '') {
            $postNum = str_pad($postNum, 7, '0', STR_PAD_LEFT);
        }

        // 要確認：整理番号（スタッフID）｜部署名｜あなた（本人）氏名｜フリガナ｜
        // 生年月日｜郵便番号｜住所
        $this->writePdfTextSized($pdf, 270, 9, $staffId, 10);
        // 部署名は半角カタカナ（濁点付き）と全角漢字・ひらがなが混在する（例：「ひなた鍼灸ﾏｯｻｰｼﾞ」）。
        // 半角濁点だけ自然な文字送りだと浮いて見える問題は他の帳票のフリガナ欄と同じ原因なので、
        // ここもwritePdfTrackedTextSizedで統一する（漢字部分もピッチ固定になるが、混在文字列を
        // 自然送りと使い分けるより一貫している）。ピッチは仮置きなので調整してください。
        $this->writePdfTrackedTextSized($pdf, 62, 12, $departmentName, 8, 2.6, 40);
        $this->writePdfTextSized($pdf, 205, 9, $staffName, 9, 30);
        $this->writePdfTrackedTextSized($pdf, 205, 6.5, $staffFuri, 6, 1.2, 20);

        // 生年月日：他の帳票と同じく、印字済みの元号チェック欄が透けて見えないよう
        // 一旦マスク枠を敷いてから日付を書く。塗り色・枠サイズは仮置き。
        $this->fillPdfRect($pdf, 205.0, 12.9, 41.3, 3.3, [255, 240, 120]);
        $this->writePdfTextSized($pdf, 205, 13, $birthday, 8, 30);
        // 郵便番号：扶養控除申告書と同じく上3桁／下4桁で別の枠に分けて書く（文字詰めは不要、
        // 数字は半角カタカナの濁点のような浮きが出ないのでwritePdfTextSizedの自然送りでよい）。
        if ($postNum !== '') {
            $this->writePdfTextSized($pdf, 108, 7, substr($postNum, 0, 3), 7, 6);
            $this->writePdfTextSized($pdf, 120, 7, substr($postNum, 3), 7, 8);
        }
        $this->writePdfTextInBox($pdf, 108, 12, 78, 4.5, $address, 8);
    }

    private function writeGensenBoPreview(Fpdi $pdf, string $staffId, int $targetYear, array $staff, array $nenTyo, int $templateYear = 2025): void
    {
        if ($templateYear >= 2026) {
            $companyName = trim((string) ($staff['company_name'] ?? ''));
            $staff['pdf_birthday'] = $this->formatPdfJapaneseDate($staff['birthday'] ?? null);
            app(\App\Services\Admin\V2\YearEndAdjustment\YearEndGensenBo2026PdfService::class)->draw(
                $pdf, $staffId, $targetYear, $staff, $nenTyo,
                $this->yearEndPayrollLedgerRows($staffId, $targetYear, $companyName), $this->fuyoRows($staffId, $targetYear)
            );
            return;
        }
        // 色は帳票全体で1箇所（ここ）だけで決める。確定後にこの数値を黒等へ変えれば全体に反映される。
        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetFont('kozminproregular', '', 7);

        $this->writeGensenBoHeader($pdf, $staffId, $staff);

        $companyName = trim((string) ($staff['company_name'] ?? ''));
        $payrollRows = $this->yearEndPayrollLedgerRows($staffId, $targetYear, $companyName);
        $salaryRows = array_values(array_filter($payrollRows, static fn(array $row): bool => !$row['is_bonus']));
        $bonusRows = array_values(array_filter($payrollRows, static fn(array $row): bool => $row['is_bonus']));

        // 要確認：給与欄（月ごと）。賞与とはブロックを分けて、別の行範囲に印字する。
        // 各行フォントサイズを個別に指定できるようwritePdfTextRightSized等のSized系に統一する。
        $y = 30.0;
        foreach (array_slice($salaryRows, 0, 12) as $row) {
            $this->writePdfTextRightSized($pdf, 36, $y, $row['month'], 7, 16);
            $this->writePdfTextRightSized($pdf, 109, $y, $row['fuyo_sum'], 7, 10);
            $this->writePdfTextRightSized($pdf, 58, $y, $row['taxation_sum'], 7, 20);
            $this->writePdfTextRightSized($pdf, 78, $y, $row['syaho_sum'], 7, 20);
            $this->writePdfTextRightSized($pdf, 99, $y, $row['syaho_deduction_sum'], 7, 20);
            $this->writePdfTextRightSized($pdf, 127, $y, $row['income_tax'], 7, 18);
            $this->writePdfTextRightSized($pdf, 157, $y, $row['income_tax'], 7, 18);
            // 要確認：年調過不足（実際に差額が発生し、この月の給与で加減した額）。座標は仮置き。
            $this->writePdfTextRightSized($pdf, 145, $y + 6, $row['adjustment_year_end'], 7, 18);
            $y += 10.4;
        }

        // 要確認：給与欄の合計行。実データが12月分まで揃っていないと表内のループのYがずれるため、
        // ループの$yに連動させず固定座標にする（合計欄は帳票上の位置が決まっているはず）。
        $salaryTotalY = 157.8;
        $this->writePdfTextRightSized($pdf, 60, $salaryTotalY, $this->sumPdfRowValues($salaryRows, 'taxation_sum'), 7, 20);
        $this->writePdfTextRightSized($pdf, 78, $salaryTotalY, $this->sumPdfRowValues($salaryRows, 'syaho_sum'), 7, 20);
        $this->writePdfTextRightSized($pdf, 99, $salaryTotalY, $this->sumPdfRowValues($salaryRows, 'syaho_deduction_sum'), 7, 20);
        $this->writePdfTextRightSized($pdf, 127, $salaryTotalY, $this->sumPdfRowValues($salaryRows, 'income_tax'), 7, 18);
        $this->writePdfTextRightSized($pdf, 157, $salaryTotalY, $this->sumPdfRowValues($salaryRows, 'income_tax'), 7, 18);

        // 要確認：賞与欄（給与ブロックとは別枠）。
        $y = 166.0;
        foreach (array_slice($bonusRows, 0, 4) as $row) {
            $this->writePdfTextRightSized($pdf, 36, $y, $row['month'], 7, 16);
            // $this->writePdfTextRightSized($pdf, 67, $y, $row['bonus_amount'], 7, 18);
            $this->writePdfTextRightSized($pdf, 58, $y, $row['taxation_sum'], 7, 20);
            $this->writePdfTextRightSized($pdf, 78, $y, $row['syaho_sum'], 7, 20);
            $this->writePdfTextRightSized($pdf, 99, $y, $row['syaho_deduction_sum'], 7, 20);
            $this->writePdfTextRightSized($pdf, 127, $y, $row['income_tax'], 7, 18);
            $this->writePdfTextRightSized($pdf, 157, $y, $row['income_tax'], 7, 18);
            // 要確認：賞与率欄（mx_kyuyo_shou.bonus_taxは列名に反して税率が入っている）。座標は仮置き。
            $this->writePdfTextRightSized($pdf, 127, $y - 3.5, $row['bonus_tax'], 6, 18);
            $y += 8.3;
        }

        // 要確認：賞与欄の合計行。給与欄と同じ理由でループの$yに連動させず固定座標にする。
        $bonusTotalY = 197.2;
        $this->writePdfTextRightSized($pdf, 58, $bonusTotalY, $this->sumPdfRowValues($bonusRows, 'taxation_sum'), 7, 20);
        $this->writePdfTextRightSized($pdf, 78, $bonusTotalY, $this->sumPdfRowValues($bonusRows, 'syaho_sum'), 7, 20);
        $this->writePdfTextRightSized($pdf, 99, $bonusTotalY, $this->sumPdfRowValues($bonusRows, 'syaho_deduction_sum'), 7, 20);
        $this->writePdfTextRightSized($pdf, 127, $bonusTotalY, $this->sumPdfRowValues($bonusRows, 'income_tax'), 7, 18);
        $this->writePdfTextRightSized($pdf, 157, $bonusTotalY, $this->sumPdfRowValues($bonusRows, 'income_tax'), 7, 18);

        // 要確認：税額表の甲欄／乙欄。tax_amountで判定し、該当しない方を「*****」で消す。
        // 座標は仮置き。
        $taxAmount = trim((string) ($nenTyo['tax_amount'] ?? ''));
        if ($taxAmount === '甲欄') {
            $this->writePdfTextSized($pdf, 7, 11.5, '****', 9);
        } elseif ($taxAmount === '乙欄') {
            $this->writePdfTextSized($pdf, 7, 10, '****', 9);
        }

        // 要確認：帳票の指示通り、印字済みの「有」「無」のどちらかを〇で囲む（楕円ではなく真円、
        // drawPdfCircleMark）。座標は仮置き（三項演算子の1つ目=「有」の位置、2つ目=「無」の位置。
        // 同じY上に並んでいる前提）。3つとも同じ形（判定→bool変数→drawPdfCircleMark）に揃える。
        // ・申告の有無：まる扶の提出有無を直接参照。税額表の未設定と未提出を混同しない。
        if (in_array((string)($nenTyo['fuyo_deduction_report'] ?? ''), ['0','1'], true)) {
            $shinkokuAri = (int) $nenTyo['fuyo_deduction_report'] === 1;
            $this->drawPdfCircleMark($pdf, 171.3, $shinkokuAri ? 51.8 : 56.6, 1.4);
        }
        $hasSpouse = collect($this->fuyoRows($staffId, $targetYear))->contains(
            static fn(array $row): bool => in_array(trim((string) ($row['fuyo_relationship'] ?? '')), ['夫', '妻', '配偶者'], true)
        );
        // 年末時点の行。「無」はX=193mm。「有」の位置へ誤って丸を付けない。
        $haiguKoujoAri = $hasSpouse && $this->money($nenTyo['haigu_deduction'] ?? 0) > 0;
        $this->drawPdfCircleMark($pdf, $haiguKoujoAri ? 188.9 : 193.0, 51.8, 1.3);
        // 右端の配偶者の有無は、控除額ではなく配偶者の登録の有無。
        $this->drawPdfCircleMark($pdf, 288.5, $hasSpouse ? 54.8 : 59.6, 1.3);
        // ・所得控除の有無：所得金額調整控除があれば有
        $shotokuKoujoAri = $this->money($nenTyo['tyosei_koujyo'] ?? 0) > 0;
        $this->drawPdfCircleMark($pdf, $shotokuKoujoAri ? 270.8 : 275.7, 88.3, 1.5);

        $this->writeGensenBoNenTyoPanel($pdf, $nenTyo);
    }

    /** 表示用にpdfNumber()で整形済みの行データ配列から、指定キーの合計を計算して整形して返す。 */
    private function sumPdfRowValues(array $rows, string $key): string
    {
        $sum = 0.0;
        foreach ($rows as $row) {
            $sum += $this->money($row[$key] ?? 0);
        }

        return $this->pdfNumber($sum);
    }

    /**
     * 源泉徴収簿・右側「年調」計算結果欄（①〜㉖）。
     *
     * mx_nen_tyo の保存済み値をそのまま表示するだけで、帳票側では再計算しない。
     * 座標はテンプレートに実測グリッド（10mm刻み）を重ねて確認したが、①③④⑥⑦⑧の4箇所は
     * マーカーを実際に置いて着地を確認済み（✔確認済み）。それ以外はグリッドの目視で
     * 行位置を合わせただけなので、実帳票で最終確認してください（要確認）。
     * ⑪（給与所得控除後の給与等の金額・調整控除後）は⑨-⑩の計算値として実装済み
     * （2026-08-15確認、このコメントは古いまま残っていた）。㉗〜㉝（還付・徴収の内訳）は
     * 対応する mx_nen_tyo の保存列が見当たらず、税務書類の欄の定義を憶測で実装したくないため
     * 未実装のまま（要確認・要相談）。
     */
    private function writeGensenBoNenTyoPanel(Fpdi $pdf, array $nenTyo): void
    {
        // 色・フォントはwriteGensenBoPreview()側で1箇所だけ設定済み（呼び出し元）。
        // ここは以前の青色(0,0,180)時代の残骸のSetTextColorがコメントアウトのまま残っていて、
        // 直後のSetFontも二重指定になっていたため削除した。

        // 要確認：控除対象扶養親族の数等（右上）。gensenHyouの同じ欄と同じmx_nen_tyo列を使う。
        // 座標は仮置き。
        // 右端の配偶者の有無はwriteGensenBoPreview()で実際の家族行から判定する。

        // 要確認：上の人数×単価の控除額（正本はYearEndCalculationService::dependentDeductionRates()）。
        // 万円単位で「63」のように表示する（63万円のつもりで630000とは書かない）。
        // 各人数欄のすぐ下に並べる想定で座標は仮置き。dependent_under_16とhaigu_umuは単価が無いので対象外。
        $dependentRates = $this->calculationService->dependentDeductionRates();
        // 人数・控除額は印字済み単価と同じ列の中心へ揃える。
        foreach (['fuyo_ta'=>198.82, 'toku_fu'=>206.58, 'rou_dou'=>214.35, 'rou_dou_gai'=>222.07,
            'shougai_ta'=>231.01, 'shougai_toku'=>241.12, 'shougai_dou_toku'=>251.21] as $key=>$centerX) {
            $this->writePdfTextCenteredSized($pdf, $centerX, 51, (string) ($nenTyo[$key] ?? ''), 6);
            $this->writePdfTextCenteredSized($pdf, $centerX, 59, $this->pdfManNumber(((int) ($nenTyo[$key] ?? 0)) * $dependentRates[$key]), 7);
        }

        // ✔確認済み：給料・手当等｜賞与等｜計（各行：金額／税額）
        $this->writePdfTextRightSized($pdf, 245, 69, (string) ($nenTyo['kyuyo_teate_sum'] ?? ''), 7, 20); //[1]
        $this->writePdfTextRightSized($pdf, 278, 69, (string) ($nenTyo['kyuyo_teate_tax'] ?? ''), 7, 16); //[3]
        $this->writePdfTextRightSized($pdf, 245, 73, (string) ($nenTyo['bonus_etc'] ?? ''), 7, 20); //[4]
        $this->writePdfTextRightSized($pdf, 278, 73, (string) ($nenTyo['bonus_tax'] ?? ''), 7, 16); //[6]
        $this->writePdfTextRightSized($pdf, 245, 78, (string) ($nenTyo['bonus_kyuyo_sum'] ?? ''), 7, 20); //[7]
        $this->writePdfTextRightSized($pdf, 278, 78, (string) ($nenTyo['siharai_shotoku'] ?? ''), 7, 16); //[8]

        // 要確認：①③④⑥⑦⑧の2段目＝前職分の欄。前職の会社名・退職日・所得・社会保険料・
        // 給与税・賞与税。座標は仮置き。
        $this->writePdfTextSized($pdf, 245, 75.5, (string) ($nenTyo['zen_syamei'] ?? ''), 6, 30);
        $this->writePdfTextSized($pdf, 245, 79.5, $this->formatPdfJapaneseDate($nenTyo['zen_tai_date'] ?? null), 6, 30);
        $this->writePdfTextRightSized($pdf, 200, 75.5, (string) ($nenTyo['zen_shotoku'] ?? ''), 6, 16);
        $this->writePdfTextRightSized($pdf, 200, 79.5, (string) ($nenTyo['zen_syaho_kou'] ?? ''), 6, 16);
        $this->writePdfTextRightSized($pdf, 220, 75.5, (string) ($nenTyo['zen_kyuyo_tax'] ?? ''), 6, 16);
        $this->writePdfTextRightSized($pdf, 220, 79.5, (string) ($nenTyo['zen_bonus_tax'] ?? ''), 6, 16);

        // 要確認：給与所得控除後の給与等の金額（①④⑦と同じ列）｜所得金額調整控除額（右側の専用枠）
        $this->writePdfTextRightSized($pdf, 245, 82, (string) ($nenTyo['shotoku_deduction'] ?? ''), 7, 20); //[9]
        $this->writePdfTextRightSized($pdf, 245, 89, (string) ($nenTyo['tyosei_koujyo'] ?? ''), 7, 20); //[10]
        // [11] = [9]給与所得控除後の金額 - [10]所得金額調整控除額。専用の保存列は無く、
        // 両方とも既に上で表示している保存値どうしの単純な引き算なのでここで計算する。座標は仮置き。
        $this->writePdfTextRightSized(
            $pdf,
            245,
            93,
            isset($nenTyo['shotoku_deduction']) ? $this->pdfNumber($this->money($nenTyo['shotoku_deduction']) - $this->money($nenTyo['tyosei_koujyo'] ?? 0)) : '',
            7,
            20
        ); //[11]

        // 要確認：社会保険料等控除額（給与等からの控除分｜申告社会保険料｜申告小規模企業共済等掛金）
        $this->writePdfTextRightSized($pdf, 245, 98, (string) ($nenTyo['kyu_syaho_fee_kou'] ?? ''), 7, 20); //[12]
        $this->writePdfTextRightSized($pdf, 245, 103, (string) ($nenTyo['shin_syaho_fee_kou'] ?? ''), 7, 20); //[13]
        $this->writePdfTextRightSized($pdf, 245, 108, (string) ($nenTyo['shun_kigyou_fee_kou'] ?? ''), 7, 20); //[14]
        // ⑬のうち国民年金：正本の保険料内訳のみ。旧項目へ代用しない。
        $this->writePdfTextRightSized($pdf, 280, 138.5, $this->pdfNumberOrBlank($nenTyo['koku_nenkin_fee'] ?? 0), 7, 20);
        // ⑫のうち給与天引きの共済掛金。申告分（⑭のshun_kigyou_fee_kou）と混同しない。
        $this->writePdfTextRightSized($pdf, 280, 125.5, $this->pdfNumberOrBlank($nenTyo['kigyou_kyousai'] ?? 0), 7, 20);

        // 要確認：生命保険料の控除額｜地震保険料の控除額｜配偶者（特別）控除額｜
        // 扶養控除額及び障害者等の控除額の合計額｜基礎控除額｜所得控除額の合計額
        $this->writePdfTextRightSized($pdf, 245, 113, (string) ($nenTyo['seimei_fee_kou'] ?? ''), 7, 20); //[15]
        $this->writePdfTextRightSized($pdf, 245, 118, (string) ($nenTyo['jishun_fee_kou'] ?? ''), 7, 20); //[16]
        // 要確認：旧長期損害保険料（kyu_songai_fee、mx_deduction_shou由来）。座標は仮置き。
        $this->writePdfTextRightSized($pdf, 280, 113, $this->pdfNumberOrBlank($nenTyo['kyu_songai_fee'] ?? 0), 7, 20);
        // [17]配偶者控除・配偶者特別控除は同時に両方発生することが無いのでsumして1つの欄に表示する。
        $this->writePdfTextRightSized(
            $pdf,
            245,
            123,
            isset($nenTyo['haigu_deduction']) || isset($nenTyo['haigu_toku_deduction']) ? $this->pdfNumber($this->money($nenTyo['haigu_deduction'] ?? 0) + $this->money($nenTyo['haigu_toku_deduction'] ?? 0)) : '',
            7,
            20
        ); //[17]
        // 要確認：配偶者の合計所得金額。座標は仮置き。haigu_shotoku_sumという専用カラムが
        // 別途あったが、実運用では配偶者の他の所得も合算した金額をそのままhaigu_shotokuに
        // 手入力しているとのことで、haigu_shotoku_sumは常に未入力（全レコードでゼロ）
        // だったため2026年8月に削除した。
        $hasSpousalDeduction = $this->money($nenTyo['haigu_deduction'] ?? 0) + $this->money($nenTyo['haigu_toku_deduction'] ?? 0) > 0;
        $this->writePdfTextRightSized($pdf, 280, 103, $hasSpousalDeduction && isset($nenTyo['haigu_shotoku'])
            ? $this->pdfNumber($nenTyo['haigu_shotoku']) : '', 7, 20);
        $this->writePdfTextRightSized($pdf, 245, 128, (string) ($nenTyo['deduction_sum'] ?? ''), 7, 20); //[18]控除額合計
        $this->writePdfTextRightSized($pdf, 245, 133, (string) ($nenTyo['kiso_koujyo'] ?? ''), 7, 20); //[19]
        $this->writePdfTextRightSized($pdf, 245, 138, (string) ($nenTyo['shotoku_deduction_sum'] ?? ''), 7, 20); //[20]

        // 要確認：差引課税給与所得金額｜算出所得税額｜住宅借入金等特別控除額
        $this->writePdfTextRightSized($pdf, 245, 145, (string) ($nenTyo['sa_kazei_shotoku'] ?? ''), 7, 20); //[21]
        $this->writePdfTextRightSized($pdf, 280, 145, (string) ($nenTyo['sanshutu_shotoku'] ?? ''), 7, 20); //[22]
        $this->writePdfTextRightSized($pdf, 280, 150, (string) ($nenTyo['jyu_kari_kou'] ?? ''), 7, 20); //[23]

        // 要確認：年調所得税額｜年調年税額｜差引超過額又は不足額
        $this->writePdfTextRightSized($pdf, 280, 154, (string) ($nenTyo['nentyo_shotoku_amo'] ?? ''), 7, 20); //[24]
        $this->writePdfTextRightSized($pdf, 280, 161, (string) ($nenTyo['nentyo_nen_tax'] ?? ''), 7, 20); //[25]
        $this->writePdfTextRightSized($pdf, 280, 166, $this->pdfSignedNumber($nenTyo['sa_excess'] ?? 0), 7, 20); //[26]
        $this->writePdfTextRightSized($pdf, 280, 184, $this->pdfSignedNumber($nenTyo['sa_excess'] ?? 0), 7, 20); //[30]
    }

    /** @return list<array<string, string>> */
    private function yearEndPayrollLedgerRows(string $staffId, int $targetYear, string $companyName): array
    {
        return DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_kyuyo_shou')
            ->where('kyuyo_staff_id', $staffId)
            ->whereYear('supply_month', $targetYear)
            ->orderBy('supply_month')
            ->orderBy('bonus')
            ->get(['supply_month', 'fuyo_sum', 'bonus', 'bonus_amo', 'bonus_tax', 'taxation_sum', 'syaho_sum', 'syaho_deduction_sum', 'income_tax', 'adjustment_year_end'])
            ->map(function ($row) use ($companyName): array {
                $isBonus = (int) ($row->bonus ?? 0) === 1;
                return [
                    'is_bonus' => $isBonus,
                    'month' => $this->pdfDateMonthDayLabel($row->supply_month ?? null),
                    'fuyo_sum' => $this->pdfNumber($row->fuyo_sum ?? 0),
                    'bonus_amount' => $isBonus ? $this->pdfNumber($row->bonus_amo ?? 0) : '',
                    // mx_kyuyo_shou.bonus_tax は列名に反して金額ではなく賞与の源泉税率（小数第3位まで）
                    // が入っている。PayrollV2BonusIncomeTaxCalcService::calcBonusKou()/calcBonusOtsu()
                    // が 'bonus_tax' => round($calc['rate'], 3) で保存している。
                    // pdfNumber()は0桁丸めの金額用フォーマットなので使わず、小数のまま表示する。
                    'bonus_tax' => $row->bonus_tax !== null ? number_format((float) $row->bonus_tax, 3) : '',
                    'taxation_sum' => $this->pdfNumber($row->taxation_sum ?? 0),
                    'syaho_sum' => $this->pdfNumber($row->syaho_sum ?? 0),
                    'syaho_deduction_sum' => $this->pdfNumber($row->syaho_deduction_sum ?? 0),
                    'income_tax' => $this->pdfNumber($row->income_tax ?? 0),
                    'adjustment_year_end' => $this->pdfSignedNumber($row->adjustment_year_end ?? 0),
                    'company_name' => $companyName,
                ];
            })
            ->all();
    }

    // ここから下は特定の帳票専用ではなく、fuyo/hoken/kiso/gensenHyou/gensenBoなど
    // 全帳票が共通で使うPDF書き込み・整形ヘルパー関数群（座標や業務データは持たない）。
    // 各帳票固有の座標・データはそれぞれの write*Preview()/write*Row() 側を参照すること。

    private function pdfDateMonthLabel(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable((string) $value))->format('Y/m/d');
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date' => '日付の形式が不正です。保存内容を確認してください。']);
        }
    }

    /**
     * 源泉徴収簿の支給月日欄用。「月」「日」の文字も「/」も出さず、数字だけにする。
     * 帳票の枠が月と日で分かれているため、間はスラッシュではなく空白で区切る（例：「3 25」）。
     */
    private function pdfDateMonthDayLabel(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            $date = new \DateTimeImmutable((string) $value);
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date' => '日付の形式が不正です。保存内容を確認してください。']);
        }

        return (int) $date->format('n') . '     ' . (int) $date->format('j');
    }

    private function pdfNumber(mixed $value): string
    {
        $number = $this->money($value);
        if (abs($number) < 0.00001) {
            return '0';
        }

        return number_format($number, 0);
    }

    /**
     * まだ全項目が揃っていない内訳欄（生命保険料の内訳・地震保険料の内訳・基礎控除・
     * 所得金額調整控除・国民年金等）で使う。0のときは空欄にする（未実装で常に0になる列と、
     * 本当に0円の列が見分けられなくなるのを避けるための暫定措置）。
     */
    private function pdfNumberOrBlank(mixed $value): string
    {
        $number = $this->money($value);
        if (abs($number) < 0.00001) {
            return '';
        }

        return number_format($number, 0);
    }

    /** 円の値を万円単位の数字だけで表示する（630000円→「63」）。0のときは空欄。 */
    private function pdfManNumber(mixed $value): string
    {
        $number = $this->money($value);
        if (abs($number) < 0.00001) {
            return '';
        }

        return number_format($number / 10000, 0);
    }

    /**
     * 扶養親族等の数など、0件と未実装（他の列が空欄）が混ざって見分けづらい欄で使う。
     * 0のときは空欄にする（人数系サブ列を全部揃えるまでの暫定措置）。
     */
    private function pdfCount(mixed $value): string
    {
        $number = $this->money($value);
        if (abs($number) < 0.00001) {
            return '';
        }

        return number_format($number, 0);
    }

    /**
     * 過不足額など、マイナスを「-」ではなく会計表記の「△」で表示したい欄で使う。
     * 0のときは「0」ではなく空欄にする（過不足が無い月・年は書かない）。
     */
    private function pdfSignedNumber(mixed $value): string
    {
        $number = $this->money($value);
        if (abs($number) < 0.00001) {
            return '';
        }

        return $number < 0 ? '△' . number_format(abs($number), 0) : number_format($number, 0);
    }

    private function writePdfTextRight(Fpdi $pdf, float $rightX, float $y, string $text, int $maxWidth = 0): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        if ($maxWidth > 0 && function_exists('mb_strimwidth')) {
            $text = mb_strimwidth($text, 0, $maxWidth, '...', 'UTF-8');
        }

        $width = $pdf->GetStringWidth($text);
        $pdf->Text($rightX - $width, $y, $text);
    }

    private function formatPdfMoney(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return number_format($this->money($value), 0);
    }

    /**
     * 「元号｜年｜月｜日」のように枠が分かれている欄用。formatPdfJapaneseDate()と違い、
     * 結合済み文字列ではなく4つの値を別々に返す。元号は漢字（令和/平成/昭和/大正/明治）。
     *
     * @return array{era:string,year:string,month:string,day:string}
     */
    private function japaneseEraParts(mixed $value): array
    {
        $empty = ['era' => '', 'year' => '', 'month' => '', 'day' => ''];
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return $empty;
        }

        try {
            $date = new \DateTimeImmutable($raw);
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date' => '日付の形式が不正です。保存内容を確認してください。']);
        }

        $year = (int) $date->format('Y');
        if ($date >= new \DateTimeImmutable('2019-05-01')) {
            [$era, $eraYear] = ['令和', $year - 2018];
        } elseif ($date >= new \DateTimeImmutable('1989-01-08')) {
            [$era, $eraYear] = ['平成', $year - 1988];
        } elseif ($date >= new \DateTimeImmutable('1926-12-25')) {
            [$era, $eraYear] = ['昭和', $year - 1925];
        } elseif ($date >= new \DateTimeImmutable('1912-07-30')) {
            [$era, $eraYear] = ['大正', $year - 1911];
        } else {
            [$era, $eraYear] = ['明治', $year - 1867];
        }

        return [
            'era' => $era,
            'year' => (string) $eraYear,
            'month' => (string) (int) $date->format('n'),
            'day' => (string) (int) $date->format('j'),
        ];
    }

    private function formatPdfJapaneseDate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            $date = new \DateTimeImmutable((string) $value);
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date' => '日付の形式が不正です。保存内容を確認してください。']);
        }

        $year = (int) $date->format('Y');
        $era = '西暦';
        $eraYear = $year;
        if ($date >= new \DateTimeImmutable('2019-05-01')) {
            $era = '令和';
            $eraYear = $year - 2018;
        } elseif ($date >= new \DateTimeImmutable('1989-01-08')) {
            $era = '平成';
            $eraYear = $year - 1988;
        } elseif ($date >= new \DateTimeImmutable('1926-12-25')) {
            $era = '昭和';
            $eraYear = $year - 1925;
        }

        return $era . $eraYear . '年' . (int) $date->format('n') . '月' . (int) $date->format('j') . '日';
    }

    private function formatPdfJapaneseDateShort(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            $date = new \DateTimeImmutable((string) $value);
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date' => '日付の形式が不正です。保存内容を確認してください。']);
        }

        $year = (int) $date->format('Y');
        $era = '';
        $eraYear = $year;
        if ($date >= new \DateTimeImmutable('2019-05-01')) {
            $era = 'R';
            $eraYear = $year - 2018;
        } elseif ($date >= new \DateTimeImmutable('1989-01-08')) {
            $era = 'H';
            $eraYear = $year - 1988;
        } elseif ($date >= new \DateTimeImmutable('1926-12-25')) {
            $era = 'S';
            $eraYear = $year - 1925;
        }

        return $era . $eraYear . '/' . (int) $date->format('n') . '/' . (int) $date->format('j');
    }

    private function writePdfDigits(Fpdi $pdf, float $x, float $y, string $text, float $pitch): void
    {
        $digits = preg_replace('/\D+/', '', $text) ?? '';
        if ($digits === '') {
            return;
        }

        foreach (str_split($digits) as $index => $char) {
            $pdf->Text($x + ($index * $pitch), $y, $char);
        }
    }
    public function hokenCertificatePreview(int $applicationId, int $hokenNo): View
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId);
        $row = $this->hokenRowOrFail($hokenNo, $staffId, $targetYear);
        $path = trim((string) ($row->certificate_file_path ?? ''));
        abort_if($path === '', 404);

        $isExternal = preg_match('/^https?:\/\//', $path) === 1;
        $fileUrl = '';
        $extension = '';

        if ($isExternal) {
            $fileUrl = $path;
            $urlPath = (string) parse_url($path, PHP_URL_PATH);
            $extension = strtolower(pathinfo($urlPath, PATHINFO_EXTENSION));
        } elseif ($this->certificateFileService->exists($path)) {
            $fileUrl = route('admin.work.year_end_adjustments.hoken.certificate_file', ['applicationId' => $applicationId, 'hokenNo' => $hokenNo]);
            $extension = $this->certificateFileService->extension($path);
        } else {
            abort(404, '登録された保存先に証憑がありません。別の保存先へは切り替えません。');
        }

        $xmlParsed = null;
        $signatureVerification = null;
        if ($extension === 'xml' && !$isExternal && $this->certificateFileService->exists($path)) {
            $xmlContent = $this->certificateFileService->getContents($path);
            try {
                $xmlParsed = $this->lifeInsuranceCertificateXmlParser->parse($xmlContent);
            } catch (\RuntimeException $e) {
                throw \Illuminate\Validation\ValidationException::withMessages(['certificate_file'=>'証明書XMLを解析できません。'.$e->getMessage()]);
            }
            if ($xmlParsed !== null) {
                // 電子署名（XML-DSig）の改ざん検知だけ行う（2026-09-13、ユーザー確認：
                // 「この証明書を誰が発行したか」までの認証局チェックは対象外。埋め込み証明書は
                // XML自身のKeyInfoから取り出すため、保存されているXML本文が署名時点から
                // 変わっていないかだけを見る）。
                $signatureVerification = $this->lifeInsuranceCertificateSignatureVerifier->verify($xmlContent);
            }
        }

        return view('admin_v2.work.year_end_adjustments.certificate_preview', [
            'fileUrl' => $fileUrl,
            'fileName' => trim((string) ($row->certificate_original_name ?? '')),
            'extension' => $extension,
            'isImage' => in_array($extension, ['jpg', 'jpeg', 'png'], true),
            'isPdf' => $extension === 'pdf',
            'isXml' => $xmlParsed !== null,
            'xmlParsed' => $xmlParsed,
            'signatureVerification' => $signatureVerification,
            'hokenNo' => $hokenNo,
            'applicationId' => $applicationId,
            'targetYear' => $targetYear,
        ]);
    }

    /**
     * 生命保険料控除証明書（TEG800）のXMLを、国税庁公開の公式XSLT
     * （`docs/reference/nta_certificate_xsd/stylesheet/CMTEG800-001.xsl`）で
     * 変換した見た目そのままのHTMLを返す。certificate_preview.blade.php側から
     * iframeで埋め込む用（スタイルシート自体がHTML文書を1本丸ごと生成するため、
     * 管理画面のレイアウトとは分離して表示する）。
     */
    public function hokenCertificateXsltPreview(int $applicationId, int $hokenNo): Response
    {
        [, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId);
        $row = $this->hokenRowOrFail($hokenNo, $staffId, $targetYear);
        $path = trim((string) ($row->certificate_file_path ?? ''));
        abort_if($path === '', 404);
        abort_unless($this->certificateFileService->extension($path) === 'xml', 404);
        abort_unless($this->certificateFileService->exists($path), 404);

        try {
            $html = $this->lifeInsuranceCertificateXsltRenderer->render(
                $this->certificateFileService->getContents($path)
            );
        } catch (\RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        // hokenPreview()のPDF出力と同じ理由：座標・スタイル調整のたびに毎回作り直しているのに
        // キャッシュ無効化ヘッダーが無いと、ブラウザ内蔵のPDFビューア／iframeが同一URLの
        // 古い表示を使い回し、直しても見た目が変わらないことがある（2026-09-13、ユーザーの
        // 手元で反映が遅れて見えた実例あり）。
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function hokenCertificateFile(int $applicationId, int $hokenNo)
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId);
        $row = $this->hokenRowOrFail($hokenNo, $staffId, $targetYear);
        $path = trim((string) ($row->certificate_file_path ?? ''));
        abort_if($path === '' || !$this->certificateFileService->exists($path), 404);

        $downloadName = trim((string) ($row->certificate_original_name ?? '')) ?: basename($path);

        return $this->certificateFileService->response($path, $downloadName);
    }

    /**
     * 氏名変更・住所変更・障害者手帳の証憑はすべてmx_nen_tyoから配信する
     * （申請ワークフローとステージング列もmx_nen_tyoへ統合済み）。
     */
    public function personalInfoCertificateFile(int $applicationId, string $type)
    {
        $nenTyo = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($nenTyo, 404);

        $columnPrefix = match ($type) {
            'disability' => 'disability_certificate',
            'address' => 'address_change_certificate',
            'name' => 'name_change_certificate',
            default => abort(404),
        };

        $path = trim((string) ($nenTyo->{$columnPrefix . '_file_path'} ?? ''));
        abort_if($path === '' || !$this->certificateFileService->exists($path), 404);

        $downloadName = trim((string) ($nenTyo->{$columnPrefix . '_original_name'} ?? '')) ?: basename($path);

        return $this->certificateFileService->response($path, $downloadName);
    }

    public function previousJobCertificateFile(int $applicationId)
    {
        $nenTyo = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($nenTyo, 404);

        $path = trim((string) ($nenTyo->previous_job_certificate_file_path ?? ''));
        abort_if($path === '' || !$this->certificateFileService->exists($path), 404);

        $downloadName = trim((string) ($nenTyo->previous_job_certificate_original_name ?? '')) ?: basename($path);

        return $this->certificateFileService->response($path, $downloadName);
    }

    public function housingLoanCertificateFile(int $applicationId)
    {
        $nenTyo = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($nenTyo, 404);

        $path = trim((string) ($nenTyo->housing_loan_certificate_file_path ?? ''));
        abort_if($path === '' || !$this->certificateFileService->exists($path), 404);

        $downloadName = trim((string) ($nenTyo->housing_loan_certificate_original_name ?? '')) ?: basename($path);

        return $this->certificateFileService->response($path, $downloadName);
    }

    /**
     * mx_fuyoの障害者手帳証憑を直接配信する。applicationId(nen_tyo_no)から対象スタッフ・年を
     * 特定し、そのfuyo_noが同一スタッフ・年のものであることを確認してから配信する
     * （他スタッフの証憑を覗けないように）。
     */
    public function fuyoCertificateFile(int $applicationId, int $fuyoNo)
    {
        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($application, 404);

        $staffId = trim((string) ($application->staff_id ?? ''));
        $targetYear = (int) \Carbon\Carbon::parse($application->year_end)->format('Y');

        $row = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_fuyo')
            ->where('fuyo_no', $fuyoNo)
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
            ->whereYear('registration_date', $targetYear)
            ->first();
        abort_unless($row, 404);

        $path = trim((string) ($row->failure_certificate_file_path ?? ''));
        abort_if($path === '' || !$this->certificateFileService->exists($path), 404);

        $downloadName = trim((string) ($row->failure_certificate_original_name ?? '')) ?: basename($path);

        return $this->certificateFileService->response($path, $downloadName);
    }

    public function createTargets(Request $request): RedirectResponse
    {
        $values = $request->validate([
            'target_year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        $targetYear = (int) $values['target_year'];

        $staffRows = $this->activeStaffRows();
        $nenTyoNoMap = $this->nenTyoNoMap($targetYear);

        $created = 0;
        $skipped = 0;
        $insertRows = [];

        foreach ($staffRows as $row) {
            $staffId = trim((string) ($row->staff_id ?? ''));
            if ($staffId === '') {
                continue;
            }

            if (array_key_exists($staffId, $nenTyoNoMap)) {
                $skipped++;
                continue;
            }

            $insertRows[] = [
                'staff_id' => $staffId,
                'year_end' => sprintf('%04d-12-31', $targetYear),
                'fuyo_deduction_report' => 1,
                'tax_amount' => $this->calculationService->requireTaxAmount($row->tax_amount ?? null),
                'nen_tyo_false' => 0,
                'edit_lock' => 0,
                'application_status' => 'draft',
                // 対象者作成時点の所属を固定する。帳票の会社・店舗解決はこの値を使う
                // （後で本人が転籍しても、この年度の書類は作成時点の所属のまま、2026-08-24）。
                'section' => trim((string) ($row->section ?? '')) !== '' ? trim((string) $row->section) : null,
            ];
            $created++;
        }

        // SQL Serverの1クエリあたりパラメータ上限(2100個)を超えないよう分割して挿入する。
        // 全社対象者数に比例して行数が増えるため、将来的に上限を超える可能性がある。
        foreach (array_chunk($insertRows, 300) as $chunk) {
            DB::connection('sqlsrv_payroll')
                ->table('dbo.mx_nen_tyo')
                ->insert($chunk);
        }

        return redirect()
            ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
            ->with('status', "{$targetYear}年の対象者を作成しました。追加 {$created}件 / 作成済 {$skipped}件");
    }

    public function confirmApplication(int $applicationId): RedirectResponse
    {
        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($application, 404);

        if ($this->resolveApplicationStatus($application) !== 'submitted') {
            return redirect()
                ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
                ->with('status', '提出済みの申請のみ確認済みにできます。');
        }

        $staffId = trim((string) $application->staff_id);
        $targetYear = (int) \Carbon\Carbon::parse($application->year_end)->format('Y');

        DB::connection('sqlsrv_payroll')->transaction(function () use ($staffId, $targetYear, $applicationId): void {
            // 保険の内容確認と計算確定は独立。ここではedit_lockを変更しない。
            DB::connection('sqlsrv_payroll')
                ->table('dbo.mx_hoken')
                ->where('insurance_staff_no', $staffId)
                ->whereYear('insurance_year', $targetYear)
                ->update(['checked_flag' => 1]);

            DB::connection('sqlsrv_payroll')
                ->table('dbo.mx_nen_tyo')
                ->where('nen_tyo_no', $applicationId)
                ->update(['application_status' => 'confirmed', 'confirmed_at' => now()]);
        });

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '確認済みにしました。');
    }

    public function unconfirmApplication(int $applicationId): RedirectResponse
    {
        [$application, $staffId, $targetYear] = $this->yearEndApplicationContext($applicationId);
        abort_unless($this->resolveApplicationStatus($application) === 'confirmed' && (int) ($application->edit_lock ?? 0) !== 1, 409, '計算の確定を解除してから内容確認を解除してください。');
        DB::connection('sqlsrv_payroll')->transaction(function () use ($applicationId, $staffId, $targetYear): void {
            DB::connection('sqlsrv_payroll')->table('dbo.mx_hoken')
                ->where('insurance_staff_no', $staffId)->whereYear('insurance_year', $targetYear)
                ->update(['checked_flag' => 0]);
            DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')->where('nen_tyo_no', $applicationId)
                ->update(['application_status' => 'submitted', 'confirmed_at' => null]);
        });
        return redirect()->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])->with('status', '内容確認を解除しました。');
    }

    public function returnApplication(Request $request, int $applicationId): RedirectResponse
    {
        $values = $request->validate([
            'return_note' => ['required', 'string', 'max:2000'],
        ]);

        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($application, 404);

        $currentStatus = $this->resolveApplicationStatus($application);
        if ($currentStatus !== 'submitted' || (int) ($application->edit_lock ?? 0) === 1) {
            return redirect()
                ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
                ->with('status', '内容確認・計算確定を解除してから差し戻してください。');
        }

        $updateValues = [
            'application_status' => 'returned',
            'return_note' => $values['return_note'],
        ];

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->update($updateValues);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '差し戻しました。');
    }

    /**
     * 確認済みの申請を実データへ反映する。扶養・配偶者(mx_fuyo)・保険料控除(mx_hoken)・
     * 住宅ローン控除/前職/本人状況フラグ(mx_nen_tyo)は、スタッフの申告時点で既に実データへ
     * 直接書き込まれているため、ここでの反映対象はmx_staffs（氏名・住所・生年月日、
     * 履歴を持たない単一マスタのため唯一ステージングを経由する）のみ。
     *
     * ステータスは「反映済」を独立した状態として持たず、確認済のまま据え置く
     * （反映は機械的な処理で、確認と区別する意味がないため）。反映が必要かどうかは
     * reflected_at と confirmed_at の前後関係から都度判定し、詳細画面にだけ表示する。
     */
    public function reflectApplication(int $applicationId): RedirectResponse
    {
        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($application, 404);

        if ($this->resolveApplicationStatus($application) !== 'confirmed') {
            return redirect()
                ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
                ->with('status', '確認済みの申請のみ反映できます。');
        }

        $staffId = trim((string) $application->staff_id);
        $personalInfoChanged = (int) ($application->personal_info_changed ?? 0) === 1;
        $newAddress = trim((string) ($application->new_address ?? ''));
        $newStaffName = trim((string) ($application->new_staff_name ?? ''));

        if ($personalInfoChanged && ($newAddress !== '' || $newStaffName !== '')) {
            $staffExists = DB::connection('sqlsrv')
                ->table('dbo.mx_staffs')
                ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
                ->exists();
            if (!$staffExists) {
                return redirect()
                    ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
                    ->with('status', '反映先のスタッフ（staff_id: ' . $staffId . '）が見つかりません。');
            }

            $staffUpdate = [];
            if ($newAddress !== '') {
                $staffUpdate['address'] = $newAddress;
                $staffUpdate['address_furi'] = trim((string) ($application->new_address_furi ?? ''));
            }
            if ($newStaffName !== '') {
                $staffUpdate['staff_name'] = $newStaffName;
                $staffUpdate['staff_name_furi'] = trim((string) ($application->new_staff_name_furi ?? ''));
            }
            if ($application->new_birthday !== null) {
                $staffUpdate['birthday'] = $application->new_birthday;
            }
            // setai_nushi/setai_zoku_garaは申請フォーム上nullable（任意項目）で、氏名・住所のみの
            // 変更申請では未入力のことがある。無条件で上書きすると、その場合に既存の世帯主・続柄が
            // 空文字で消えてしまう（実際に発生済み: 054長坂楓、address_furi/head_house/relationshipが
            // 空になった事故を参照）。未入力の時は既存値をそのまま残す。
            $newHeadHouse = trim((string) ($application->setai_nushi ?? ''));
            if ($newHeadHouse !== '') {
                $staffUpdate['head_house'] = $newHeadHouse;
            }
            $newRelationship = trim((string) ($application->setai_zoku_gara ?? ''));
            if ($newRelationship !== '') {
                $staffUpdate['relationship'] = $newRelationship;
            }

            DB::connection('sqlsrv')
                ->table('dbo.mx_staffs')
                ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
                ->update($staffUpdate);
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->update([
                'reflected_at' => now(),
            ]);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '実データへ反映しました。');
    }

    public function updateStatus(Request $request): RedirectResponse
    {
        $values = $request->validate([
            'application_id' => ['required', 'integer'],
            'target_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'status' => ['required', 'string'],
        ]);

        $targetYear = (int) $values['target_year'];
        $status = trim((string) $values['status']);
        if (!array_key_exists($status, $this->statusOptions())) {
            return redirect()
                ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
                ->with('status', '選択された状態が正しくありません。');
        }

        $application = DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', (int) $values['application_id'])->whereYear('year_end', $targetYear)->first();
        abort_unless($application, 404);
        if ((int) ($application->edit_lock ?? 0) === 1 || in_array($this->resolveApplicationStatus($application), ['confirmed', 'finalized'], true) || $status === 'finalized') {
            return redirect()->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
                ->with('status', '確認・確定の変更は詳細画面の専用ボタンから行ってください。');
        }
        if ($status === 'confirmed') return $this->confirmApplication((int) $values['application_id']);

        $affected = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', (int) $values['application_id'])
            ->whereYear('year_end', $targetYear)
            ->update(['application_status' => $status]);

        if ($affected === 0) {
            return redirect()
                ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
                ->with('status', '更新対象の年調申請が見つかりません。画面を更新してから再度お試しください。');
        }

        return redirect()
            ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
            ->with('status', '年調対象者の状態を更新しました。');
    }
    public function deleteTarget(Request $request): RedirectResponse
    {
        $values = $request->validate([
            'application_id' => ['required', 'integer'],
            'target_year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        $targetYear = (int) $values['target_year'];

        $row = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', (int) $values['application_id'])
            ->whereYear('year_end', $targetYear)
            ->first(['nen_tyo_no', 'staff_id', 'application_status']);

        if (!$row) {
            return redirect()
                ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
                ->with('status', '削除対象が見つかりません。');
        }

        $status = trim((string) ($row->application_status ?? 'draft'));
        if ($status !== '' && $status !== 'draft') {
            return redirect()
                ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
                ->with('status', '提出済以降の対象者は削除できません。');
        }

        // 保険料控除（mx_hoken）はほぼ年調専用のテーブルなので、対象者削除と一緒に消す
        // （扶養mx_fuyoは給与計算等でも使う共通テーブルなので、ここでは絶対に触らない）。
        // 事務所確認済み（checked_flag=1）の行だけは残す。スタッフ側の削除保護と同じ考え方。
        $staffId = trim((string) $row->staff_id);
        $hokenRowsToDelete = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->where('insurance_staff_no', $staffId)
            ->whereYear('insurance_year', $targetYear)
            ->where(function ($query): void {
                $query->whereNull('checked_flag')->orWhere('checked_flag', '!=', 1);
            })
            ->get(['hoken_no', 'certificate_file_path']);

        foreach ($hokenRowsToDelete as $hokenRow) {
            if (!empty($hokenRow->certificate_file_path)) {
                $this->certificateFileService->delete($hokenRow->certificate_file_path);
            }
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->whereIn('hoken_no', $hokenRowsToDelete->pluck('hoken_no'))
            ->delete();

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', (int) $row->nen_tyo_no)
            ->delete();

        $hokenDeletedCount = $hokenRowsToDelete->count();
        $statusMessage = "{$targetYear}年の対象者からスタッフID {$row->staff_id} を削除しました。";
        if ($hokenDeletedCount > 0) {
            $statusMessage .= "（保険料控除 {$hokenDeletedCount}件も削除）";
        }

        return redirect()
            ->route('admin.work.year_end_adjustments', ['target_year' => $targetYear])
            ->with('status', $statusMessage);
    }

    public function calculateSingle(Request $request, int $applicationId): RedirectResponse
    {
        $nenTyo = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($nenTyo, 404);

        $staffId = trim((string) ($nenTyo->staff_id ?? ''));
        $targetYear = (int) \Carbon\Carbon::parse($nenTyo->year_end)->format('Y');
        abort_if($staffId === '' || $targetYear < 2000 || $targetYear > 2100, 404);

        if ((int) ($nenTyo->edit_lock ?? 0) === 1) {
            return redirect()
                ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
                ->with('status', '処理済のため再計算できません。');
        }

        $completed = app(\App\Services\Admin\V2\YearEndAdjustment\YearEndRecalculationService::class)->recalculate($applicationId);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', $completed ? '保険料控除を含めて年末調整を1件再計算しました。' : '処理済のため再計算できません。');
    }

    /**
     * applicationId(nen_tyo_no)からmx_nen_tyoの行・staff_id・対象年を取得する共通処理。
     * @return array{0:object,1:string,2:int}
     */
    private function yearEndApplicationContext(int $applicationId): array
    {
        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();

        abort_unless($application, 404);

        $staffId = trim((string) ($application->staff_id ?? ''));
        $targetYear = (int) \Carbon\Carbon::parse($application->year_end)->format('Y');
        abort_if($staffId === '' || $targetYear < 2000 || $targetYear > 2100, 404);

        return [$application, $staffId, $targetYear];
    }

    /** applicationIdが常にnen_tyo_noと一致するようになったので、行は既に存在している前提。 */
    private function findOrCreateNenTyoRow(object $application, string $staffId, int $targetYear): object
    {
        return $application;
    }

    private function money(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        return (float) str_replace(',', '', (string) $value);
    }
    /**
     * スタッフ側と同じXML（電子的控除証明書、TEG800）を管理側からも読み込めるようにする。
     * 証明書が本人ではなく直接事務所に届いた場合の入力経路として用意（2026-08-22追加）。
     * DBには何も書き込まず内容だけ返す。実際の保存はcreateHoken()が行う。
     */
    public function parseHokenCertificateXml(Request $request, int $applicationId): JsonResponse
    {
        [,, $targetYear] = $this->hokenApplicationContext($applicationId);

        $request->validate([
            'certificate_file' => ['required', 'file', 'max:5120'],
        ], [
            'certificate_file.required' => 'XMLファイルを選択してください。',
        ]);

        $file = $request->file('certificate_file');
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if ($extension !== 'xml') {
            return response()->json(['error' => 'XMLファイルを選択してください。'], 422);
        }

        $xmlContent = (string) file_get_contents($file->getRealPath());

        // 電子署名が検証NG（＝署名は付いているが中身が署名後に書き換わっている）なら
        // 自動入力させない（2026-09-13追加）。証明書の年欄そのものを改ざんして対象年に
        // 合わせれば下の年チェックだけではすり抜けられてしまう（ユーザーが実際に試して
        // 発覚）ため、改ざん検知として署名検証も自動入力の入口でかける。署名が存在しない
        // 証明書（検証対象外）まではブロックしない。
        $signatureVerification = $this->lifeInsuranceCertificateSignatureVerifier->verify($xmlContent);
        if (!$signatureVerification['verified'] && $signatureVerification['signer'] !== null) {
            return response()->json([
                'error' => 'この証明書は電子署名の検証に失敗しました（発行後に内容が書き換えられている可能性があります）。原本を確認してください。',
            ], 422);
        }

        try {
            $result = $this->lifeInsuranceCertificateXmlParser->parse($xmlContent);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        if (count($result['contracts']) === 0) {
            return response()->json(['error' => 'このXMLから保険契約の情報を読み取れませんでした。金額欄が空の可能性があります。'], 422);
        }

        $mismatchedYears = collect($result['contracts'])
            ->pluck('certificate_year')
            ->filter(fn($year) => $year !== null && (int) $year !== $targetYear)
            ->unique()
            ->values();
        if ($mismatchedYears->isNotEmpty()) {
            return response()->json([
                'error' => 'この証明書は' . $mismatchedYears->implode('年・') . '年分のため、' . $targetYear . '年の年末調整には使用できません。',
            ], 422);
        }

        return response()->json($result);
    }

    public function createHoken(Request $request, int $applicationId): RedirectResponse|JsonResponse
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId, true);

        $values = $this->validateHokenValues($request);
        $payload = $this->hokenPayload($values);
        $payload['insurance_staff_no'] = $staffId;
        $payload['insurance_year'] = sprintf('%04d-12-31', $targetYear);
        $payload['checked_flag'] = 0;

        $hokenNo = (int) DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->insertGetId($payload, 'hoken_no');

        if ($hokenNo > 0 && $request->hasFile('certificate_file')) {
            $this->saveHokenCertificate($request, $hokenNo, $staffId, $targetYear);
        }

        if ($request->wantsJson()) {
            return response()->json(['message' => '保険情報を追加しました。', 'hoken_no' => $hokenNo]);
        }

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '保険情報を追加しました。');
    }

    public function updateHoken(Request $request, int $applicationId, int $hokenNo): RedirectResponse
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId, true);
        $existing = $this->hokenRowOrFail($hokenNo, $staffId, $targetYear);

        $values = $this->validateHokenValues($request);
        $payload = $this->hokenPayload($values);

        if ($request->hasFile('certificate_file')) {
            $newCertificate = $this->storeHokenCertificate($request, $hokenNo, $staffId, $targetYear);
            if ($newCertificate !== []) {
                // 差し替え前の証明書ファイルは孤児化してサーバー容量を無駄に使うため、
                // 新しいファイルを保存できた場合のみ古いファイルを削除する。
                $this->deleteHokenCertificateFile((string) ($existing->certificate_file_path ?? ''));
                $payload += $newCertificate;
            }
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->where('hoken_no', $hokenNo)
            ->where('insurance_staff_no', $staffId)
            ->whereYear('insurance_year', $targetYear)
            ->update($payload);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '保険情報を保存しました。');
    }

    public function deleteHoken(Request $request, int $applicationId, int $hokenNo): RedirectResponse
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId, true);
        $row = $this->hokenRowOrFail($hokenNo, $staffId, $targetYear);

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->where('hoken_no', $hokenNo)
            ->where('insurance_staff_no', $staffId)
            ->whereYear('insurance_year', $targetYear)
            ->delete();

        $this->deleteHokenCertificateFile((string) ($row->certificate_file_path ?? ''));

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '保険情報を削除しました。');
    }

    /**
     * 住宅ローン控除をmx_nen_tyoへ直接保存する（保険と同じ、確認しながらその場で
     * 修正できる専用フォーム）。
     */
    public function updateHousingLoanNenTyo(Request $request, int $applicationId): RedirectResponse
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId, true);
        $nenTyo = $this->findOrCreateNenTyoRow($application, $staffId, $targetYear);

        $values = $request->validate([
            'housing_loan_declared_amount' => ['nullable', 'numeric'],
            'jyu_kojyo_kubun' => ['nullable', 'string', 'max:50'],
            'toku_kubun' => ['nullable', 'string', 'max:50'],
            'koujyo_kubun_no' => ['nullable', 'string', 'max:50'],
            'certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [
            'certificate_file.mimes' => '証明書はPDF、JPG、PNGで添付してください。HEICは使用できません。',
            'certificate_file.max' => '証明書は10MB以内で添付してください。',
        ]);

        $payload = [
            'jyu_kari_kou' => $this->nullableMoney($values['housing_loan_declared_amount'] ?? null),
            'jyu_kojyo_kubun' => $this->nullableText($values['jyu_kojyo_kubun'] ?? null),
            'toku_kubun' => $this->nullableText($values['toku_kubun'] ?? null),
            'koujyo_kubun_no' => $this->nullableText($values['koujyo_kubun_no'] ?? null),
        ];

        $file = $request->file('certificate_file');
        if ($file !== null && $file->isValid()) {
            $existingPath = trim((string) ($nenTyo->housing_loan_certificate_file_path ?? ''));
            if ($existingPath !== '') {
                $this->certificateFileService->delete($existingPath);
            }
            $stored = $this->certificateFileService->store(
                $file,
                "year_end/{$targetYear}/{$staffId}/housing_loan",
                'jyutaku_' . date('YmdHis'),
            );
            $payload['housing_loan_certificate_file_path'] = $stored['path'];
            $payload['housing_loan_certificate_original_name'] = $stored['original_name'];
            $payload['housing_loan_certificate_uploaded_at'] = $stored['uploaded_at'];
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $nenTyo->nen_tyo_no)
            ->update($payload);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '住宅ローン控除を保存しました。');
    }

    /**
     * 前職情報をmx_nen_tyoへ直接保存する（保険・住宅ローンと同じ専用フォーム）。
     */
    public function updatePreviousJobNenTyo(Request $request, int $applicationId): RedirectResponse
    {
        [$application, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId, true);
        $nenTyo = $this->findOrCreateNenTyoRow($application, $staffId, $targetYear);

        $values = $request->validate([
            'zen_syamei' => ['nullable', 'string', 'max:60'],
            'zen_add' => ['nullable', 'string', 'max:120'],
            'zen_tai_date' => ['nullable', 'date'],
            'zen_shotoku' => ['nullable', 'numeric'],
            'zen_syaho_kou' => ['nullable', 'numeric'],
            'zen_kyuyo_tax' => ['nullable', 'numeric'],
            'zen_bonus_tax' => ['nullable', 'numeric'],
            'certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [
            'certificate_file.mimes' => '証明書はPDF、JPG、PNGで添付してください。HEICは使用できません。',
            'certificate_file.max' => '証明書は10MB以内で添付してください。',
        ]);

        $zenTaiDate = trim((string) ($values['zen_tai_date'] ?? ''));

        $payload = [
            'zen_syamei' => $this->nullableText($values['zen_syamei'] ?? null),
            'zen_add' => $this->nullableText($values['zen_add'] ?? null),
            'zen_tai_date' => $zenTaiDate !== '' ? date('Y-m-d', strtotime($zenTaiDate)) : null,
            'zen_shotoku' => $this->nullableMoney($values['zen_shotoku'] ?? null),
            'zen_syaho_kou' => $this->nullableMoney($values['zen_syaho_kou'] ?? null),
            'zen_kyuyo_tax' => $this->nullableMoney($values['zen_kyuyo_tax'] ?? null),
            'zen_bonus_tax' => $this->nullableMoney($values['zen_bonus_tax'] ?? null),
        ];

        $file = $request->file('certificate_file');
        if ($file !== null && $file->isValid()) {
            $existingPath = trim((string) ($nenTyo->previous_job_certificate_file_path ?? ''));
            if ($existingPath !== '') {
                $this->certificateFileService->delete($existingPath);
            }
            $stored = $this->certificateFileService->store(
                $file,
                "year_end/{$targetYear}/{$staffId}/previous_job",
                'zenshoku_' . date('YmdHis'),
            );
            $payload['previous_job_certificate_file_path'] = $stored['path'];
            $payload['previous_job_certificate_original_name'] = $stored['original_name'];
            $payload['previous_job_certificate_uploaded_at'] = $stored['uploaded_at'];
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $nenTyo->nen_tyo_no)
            ->update($payload);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '前職情報を保存しました。');
    }

    /**
     * 本人情報（氏名・住所・生年月日・世帯主）のスタッフ申告内容を、事務所側でその場で
     * 訂正できるようにする。mx_staffsへは反映しない（それは既存のreflectApplication()の
     * 役目）。ここはmx_nen_tyoのステージング値（new_系・setai_系の列）を直すだけ。
     */
    public function updatePersonalInfoStaging(Request $request, int $applicationId): RedirectResponse
    {
        $application = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->first();
        abort_unless($application, 404);
        $this->assertContentEditable($application);

        $staffId = trim((string) ($application->staff_id ?? ''));
        $targetYear = (int) \Carbon\Carbon::parse($application->year_end)->format('Y');

        $values = $request->validate([
            'new_staff_name' => ['nullable', 'string', 'max:50'],
            'new_staff_name_furi' => ['nullable', 'string', 'max:50'],
            'new_birthday' => ['nullable', 'date'],
            'new_address' => ['nullable', 'string', 'max:255'],
            'new_address_furi' => ['nullable', 'string', 'max:255'],
            'setai_nushi' => ['nullable', 'string', 'max:50'],
            'setai_zoku_gara' => ['nullable', 'string', 'max:20'],
            'name_change_certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'address_change_certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [
            'name_change_certificate_file.mimes' => '証明書はPDF、JPG、PNGで添付してください。HEICは使用できません。',
            'address_change_certificate_file.mimes' => '証明書はPDF、JPG、PNGで添付してください。HEICは使用できません。',
        ]);

        $payload = [
            'new_staff_name' => $this->nullableText($values['new_staff_name'] ?? null),
            'new_staff_name_furi' => $this->nullableText($values['new_staff_name_furi'] ?? null),
            'new_birthday' => !empty($values['new_birthday']) ? $values['new_birthday'] : null,
            'new_address' => $this->nullableText($values['new_address'] ?? null),
            'new_address_furi' => $this->nullableText($values['new_address_furi'] ?? null),
            'setai_nushi' => $this->nullableText($values['setai_nushi'] ?? null),
            'setai_zoku_gara' => $this->nullableText($values['setai_zoku_gara'] ?? null),
        ];

        $nameFile = $request->file('name_change_certificate_file');
        if ($nameFile !== null && $nameFile->isValid()) {
            $existing = trim((string) ($application->name_change_certificate_file_path ?? ''));
            if ($existing !== '') {
                $this->certificateFileService->delete($existing);
            }
            $stored = $this->certificateFileService->store($nameFile, "year_end/{$targetYear}/{$staffId}/personal_info", 'shimei_' . date('YmdHis'));
            $payload['name_change_certificate_file_path'] = $stored['path'];
            $payload['name_change_certificate_original_name'] = $stored['original_name'];
            $payload['name_change_certificate_uploaded_at'] = $stored['uploaded_at'];
        }

        $addressFile = $request->file('address_change_certificate_file');
        if ($addressFile !== null && $addressFile->isValid()) {
            $existing = trim((string) ($application->address_change_certificate_file_path ?? ''));
            if ($existing !== '') {
                $this->certificateFileService->delete($existing);
            }
            $stored = $this->certificateFileService->store($addressFile, "year_end/{$targetYear}/{$staffId}/personal_info", 'jusho_' . date('YmdHis'));
            $payload['address_change_certificate_file_path'] = $stored['path'];
            $payload['address_change_certificate_original_name'] = $stored['original_name'];
            $payload['address_change_certificate_uploaded_at'] = $stored['uploaded_at'];
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->where('nen_tyo_no', $applicationId)
            ->update($payload);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '本人情報の申告内容を修正しました。');
    }

    /**
     * 扶養情報をmx_fuyoへ直接保存する（保険と同じ、その場で訂正・保存できる専用フォーム）。
     */
    public function updateFuyoRow(Request $request, int $applicationId, int $fuyoNo): RedirectResponse
    {
        [, $staffId, $targetYear] = $this->hokenApplicationContext($applicationId, true);

        $row = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_fuyo')
            ->where('fuyo_no', $fuyoNo)
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
            ->whereYear('registration_date', $targetYear)
            ->first();
        abort_unless($row, 404);

        $values = $request->validate([
            'fuyo_name' => ['nullable', 'string', 'max:50'],
            'fuyo_name_furi' => ['nullable', 'string', 'max:50'],
            'fuyo_relationship' => ['nullable', 'string', 'max:50'],
            'fuyo_birthday' => ['nullable', 'date'],
            'fuyo_address' => ['nullable', 'string', 'max:255'],
            'fuyo_sex' => ['nullable', 'string', 'max:5'],
            'kyojyu' => ['nullable', 'string', 'max:5'],
            'fuyo_shunyu' => ['nullable', 'numeric'],
            'failure_notebook' => ['nullable', 'string', 'max:50'],
            'failure_judgment' => ['nullable', 'string', 'max:50'],
            'certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [
            'certificate_file.mimes' => '証明書はPDF、JPG、PNGで添付してください。HEICは使用できません。',
            'certificate_file.max' => '証明書は10MB以内で添付してください。',
        ]);

        $payload = [
            'fuyo_name' => $this->nullableText($values['fuyo_name'] ?? null),
            'fuyo_name_furi' => $this->nullableText($values['fuyo_name_furi'] ?? null),
            'fuyo_relationship' => $this->nullableText($values['fuyo_relationship'] ?? null),
            'fuyo_birthday' => !empty($values['fuyo_birthday']) ? $values['fuyo_birthday'] : null,
            'fuyo_address' => $this->nullableText($values['fuyo_address'] ?? null),
            'fuyo_sex' => $this->nullableText($values['fuyo_sex'] ?? null),
            'kyojyu' => $this->nullableText($values['kyojyu'] ?? null),
            'fuyo_shunyu' => $this->nullableMoney($values['fuyo_shunyu'] ?? null),
            'deduction_target' => $request->boolean('deduction_target') ? 1 : 0,
            'widow' => $request->boolean('widow') ? 1 : 0,
            'failure_notebook' => $this->nullableText($values['failure_notebook'] ?? null),
            'failure_judgment' => $this->nullableText($values['failure_judgment'] ?? null),
        ];

        $file = $request->file('certificate_file');
        if ($file !== null && $file->isValid()) {
            $existingPath = trim((string) ($row->failure_certificate_file_path ?? ''));
            if ($existingPath !== '') {
                $this->certificateFileService->delete($existingPath);
            }
            $stored = $this->certificateFileService->store(
                $file,
                "year_end/{$targetYear}/{$staffId}/fuyo",
                'fuyo_' . $fuyoNo . '_' . date('YmdHis'),
            );
            $payload['failure_certificate_file_path'] = $stored['path'];
            $payload['failure_certificate_original_name'] = $stored['original_name'];
            $payload['failure_certificate_uploaded_at'] = $stored['uploaded_at'];
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_fuyo')
            ->where('fuyo_no', $fuyoNo)
            ->whereRaw('LTRIM(RTRIM(staff_id)) = ?', [$staffId])
            ->update($payload);

        return redirect()
            ->route('admin.work.year_end_adjustments.show', ['applicationId' => $applicationId])
            ->with('status', '扶養情報を保存しました。');
    }

    /**
     * @return array{0:object,1:string,2:int}
     */
    private function hokenApplicationContext(int $applicationId, bool $forEdit = false): array
    {
        $context = $this->yearEndApplicationContext($applicationId);
        if ($forEdit) $this->assertContentEditable($context[0]);
        return $context;
    }

    private function assertContentEditable(object $application): void
    {
        abort_if((int) ($application->edit_lock ?? 0) === 1 || in_array($this->resolveApplicationStatus($application), ['confirmed', 'finalized'], true), 409, '内容確認済みのため編集できません。必要な場合は計算確定・内容確認を解除してください。');
    }

    private function hokenRowOrFail(int $hokenNo, string $staffId, int $targetYear): object
    {
        $row = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->where('hoken_no', $hokenNo)
            ->where('insurance_staff_no', $staffId)
            ->whereYear('insurance_year', $targetYear)
            ->first();

        abort_unless($row, 404);

        return $row;
    }

    /** @return array<string, mixed> */
    private function validateHokenValues(Request $request): array
    {
        return $request->validate([
            'insurance_company' => ['nullable', 'string', 'max:50'],
            'insurance_type' => ['nullable', 'string', 'max:50'],
            'category' => ['nullable', 'string', 'max:20'],
            'applied_system' => ['nullable', 'string', 'max:20'],
            'declared_amount' => ['nullable', 'numeric'],
            'insurance_period' => ['nullable', 'string', 'max:10'],
            'policy_holder_name' => ['nullable', 'string', 'max:20'],
            'beneficiary_name' => ['nullable', 'string', 'max:20'],
            'beneficiary_relationship' => ['nullable', 'string', 'max:10'],
            'pension_payment_start_date' => ['nullable', 'date'],
            'year_end_insurance_note' => ['nullable', 'string'],
            'certificate_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,xml', 'max:10240'],
        ], [
            'certificate_file.mimes' => '証明書はPDF、JPG、PNG、電子的控除証明書（XML）で添付してください。HEICは使用できません。',
            'certificate_file.max' => '証明書は10MB以内で添付してください。',
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function hokenPayload(array $values): array
    {
        $date = trim((string) ($values['pension_payment_start_date'] ?? ''));

        return [
            'insurance_company' => $this->nullableText($values['insurance_company'] ?? null),
            'insurance_type' => $this->nullableText($values['insurance_type'] ?? null),
            'category' => $this->nullableText($values['category'] ?? null),
            'applied_system' => $this->nullableText($values['applied_system'] ?? null),
            'declared_amount' => $this->nullableMoney($values['declared_amount'] ?? null),
            'insurance_period' => $this->nullableText($values['insurance_period'] ?? null),
            'policy_holder_name' => $this->nullableText($values['policy_holder_name'] ?? null),
            'beneficiary_name' => $this->nullableText($values['beneficiary_name'] ?? null),
            'beneficiary_relationship' => $this->nullableText($values['beneficiary_relationship'] ?? null),
            'pension_payment_start_date' => $date !== '' ? date('Y-m-d', strtotime($date)) : null,
            'year_end_insurance_note' => $this->nullableText($values['year_end_insurance_note'] ?? null),
        ];
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));
        return $text !== '' ? $text : null;
    }

    private function nullableMoney(mixed $value): mixed
    {
        $text = str_replace(',', '', trim((string) ($value ?? '')));
        return $text !== '' ? $text : null;
    }

    private function saveHokenCertificate(Request $request, int $hokenNo, string $staffId, int $targetYear): void
    {
        $payload = $this->storeHokenCertificate($request, $hokenNo, $staffId, $targetYear);
        if ($payload === []) {
            return;
        }

        DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->where('hoken_no', $hokenNo)
            ->update($payload);
    }

    private function deleteHokenCertificateFile(string $path): void
    {
        $path = trim($path);
        if ($path === '' || preg_match('/^https?:\/\//', $path) === 1) {
            return;
        }

        if ($this->certificateFileService->exists($path)) {
            $this->certificateFileService->delete($path);
            return;
        }

        throw \Illuminate\Validation\ValidationException::withMessages(['certificate_file'=>'登録された保存先に削除対象の証憑がありません。別の保存先は削除しません。']);
    }

    private function storeHokenCertificate(Request $request, int $hokenNo, string $staffId, int $targetYear): array
    {
        $file = $request->file('certificate_file');
        if (!$file || !$file->isValid()) {
            return [];
        }

        // 「自動入力」ボタン(parseHokenCertificateXml())を通さず証憑ファイルだけ直接
        // 添付して保存した場合、証明書の年チェックが一度も走らないまま保存できてしまって
        // いた（2026-09-13発覚。年チェック自体は自動入力プレビュー側にしか実装されて
        // おらず、保存の実処理であるここには無かった）。保存の入口となるここでも
        // 同じチェックを行う（スタッフ側`resolveCertificateFields()`と同じ意図）。
        $this->assertHokenCertificateYearMatches($file, $targetYear);

        $stored = $this->certificateFileService->store(
            $file,
            "year_end/{$targetYear}/{$staffId}/insurance",
            'hoken_' . $hokenNo . '_' . date('YmdHis'),
        );

        return [
            'certificate_file_path' => $stored['path'],
            'certificate_original_name' => $stored['original_name'],
            'certificate_uploaded_at' => $stored['uploaded_at'],
        ];
    }

    /**
     * 保険料控除の証憑としてXML（電子的控除証明書）が添付された場合、
     * (1) 証明書の年（WCE00010）が今年の年末調整の対象年と違えば保存させない、
     * (2) 電子署名が検証NG（＝署名は付いているが中身が署名後に書き換わっている）なら
     * 保存させない。どちらもXML以外・パース失敗時は何もしない（PDF/JPG/PNGの証憑や、
     * 対応外の様式のXMLまでは阻害しない）。
     * (2)は2026-09-13追加：証明書の年欄そのものを改ざんして対象年に合わせれば(1)は
     * すり抜けられてしまう（ユーザーが実際に試して発覚）ため、改ざん検知として
     * 電子署名の検証も自動入力・直接添付保存の両方でかけることにした。署名が
     * 存在しない証明書（検証対象外）まではブロックしない。
     */
    private function assertHokenCertificateYearMatches(\Illuminate\Http\UploadedFile $file, int $targetYear): void
    {
        if (strtolower((string) $file->getClientOriginalExtension()) !== 'xml') {
            return;
        }

        $xmlContent = (string) file_get_contents($file->getRealPath());

        $signatureVerification = $this->lifeInsuranceCertificateSignatureVerifier->verify($xmlContent);
        if (!$signatureVerification['verified'] && $signatureVerification['signer'] !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'certificate_file' => 'この証明書は電子署名の検証に失敗しました（発行後に内容が書き換えられている可能性があります）。原本を確認してください。',
            ]);
        }

        try {
            $result = $this->lifeInsuranceCertificateXmlParser->parse($xmlContent);
        } catch (\RuntimeException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['certificate_file'=>'証明書XMLを解析できません。'.$e->getMessage()]);
        }

        $mismatchedYears = collect($result['contracts'])
            ->pluck('certificate_year')
            ->filter(fn($year) => $year !== null && (int) $year !== $targetYear)
            ->unique()
            ->values();
        if ($mismatchedYears->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'certificate_file' => 'この証明書は' . $mismatchedYears->implode('年・') . '年分のため、' . $targetYear . '年の年末調整には使用できません。',
            ]);
        }
    }
    // 用紙が毎年改訂されるとは限らないため、対象年以前の最新原本を使う（承認済み仕様）。
    private function yearEndPdfTemplatePath(int $targetYear, string $templateKey): string
    {
        $fileName = $templateKey . '.pdf';

        for ($year = $targetYear; $year >= 2025; $year--) {
            $path = storage_path("app/templates/year_end/{$year}/{$fileName}");
            if (is_file($path)) {
                return $path;
            }
        }
        abort(404, '年末調整帳票テンプレートが見つかりません。');
    }
    private function fillPdfRect(Fpdi $pdf, float $x, float $y, float $w, float $h, array $rgb): void
    {
        $pdf->SetFillColor((int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
        $pdf->Rect($x, $y, $w, $h, 'F');
    }

    // 会社印（storage/app/templates/seals/配下、mx_companies.seal_image_pathで会社ごとに
    // 切り替え）を帳票へ重ねる。ファイルが無い/未設定の会社は何も書かず静かにスキップする
    // （角印が無い会社があってもエラーにしない）。
    //
    // 画像はそのまま渡す（PNG自体のアルファチャンネルには頼らない。TCPDFがGDのimagecopy()で
    // 半透明部分を黒背景と合成してから色を抜き出す実装になっており、自前でRGB/アルファを
    // 分離してもなお画質が劣化する問題を解決できなかったため）。下の文字を透けさせたい場合は
    // setAlpha()でCSSのopacityのように描画全体へ均一な透明度をかける方式に変更（2026-09-06）。
    private function writePdfCompanySeal(Fpdi $pdf, array $staff, float $x, float $y, float $size): void
    {
        $sealFileName = trim((string) ($staff['company_seal_image_path'] ?? ''));
        if ($sealFileName === '') {
            return;
        }

        $sealPath = storage_path('app/templates/seals/' . $sealFileName);
        if (!is_file($sealPath)) {
            return;
        }

        $pdf->setAlpha(0.6);
        $pdf->Image($sealPath, $x, $y, $size, $size);
        $pdf->setAlpha(1);
    }

    /**
     * チェック用の丸印を描画する。1文字だけを囲む「新・旧」欄などに使う。
     * 文字の「〇」はフォント次第で崩れて見えることがあるため、TCPDFのCircle()で真円を描く。
     * $x,$yは円の中心。$rgb省略時は現在のテキスト色を使う。
     */
    private function drawPdfCircleMark(Fpdi $pdf, float $x, float $y, float $radius, ?array $rgb = null): void
    {
        $rgb ??= [255, 0, 0];
        $pdf->SetDrawColor((int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
        $pdf->SetLineWidth(0.25);
        $pdf->Circle($x, $y, $radius, 0, 360, 'D');
    }

    /**
     * チェック用の楕円印を描画する。「地震」「旧長期」など複数文字の印字済みラベルを
     * 囲む欄で使う（横長になるため真円ではなく楕円が正しい）。$rx=横半径、$ry=縦半径。
     */
    private function drawPdfEllipseMark(Fpdi $pdf, float $x, float $y, float $rx, float $ry, ?array $rgb = null): void
    {
        $rgb ??= [255, 0, 0];
        $pdf->SetDrawColor((int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
        $pdf->SetLineWidth(0.25);
        $pdf->Ellipse($x, $y, $rx, $ry, 0, 0, 360, 'D');
    }

    /**
     * フリガナ専用。半角カタカナ＋濁点(゛)は自然な文字送りだと濁点が離れて浮いて見えるため、
     * 1文字ずつ$pitchで詰めて描画する（2026年8月、扶養控除申告書で実際に確認済みの挙動）。
     * 氏名（漢字）や会社名はこの問題が起きないので writePdfTextSized を使うこと。
     */
    private function writePdfTrackedTextSized(Fpdi $pdf, float $x, float $y, string $text, int|float $fontSize, float $pitch, int $maxChars = 0): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        if ($maxChars > 0 && function_exists('mb_substr')) {
            $text = mb_substr($text, 0, $maxChars, 'UTF-8');
        }

        $pdf->SetFont('kozminproregular', '', $fontSize);
        $chars = function_exists('mb_str_split') ? mb_str_split($text) : preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars ?: [] as $index => $char) {
            $pdf->Text($x + ($index * $pitch), $y, $char);
        }
        $pdf->SetFont('kozminproregular', '', 7);
    }

    private function writePdfTextRightSized(Fpdi $pdf, float $rightX, float $y, string $text, int|float $fontSize, int $maxWidth = 0): void
    {
        $pdf->SetFont('kozminproregular', '', $fontSize);
        $this->writePdfTextRight($pdf, $rightX, $y, $text, $maxWidth);
        $pdf->SetFont('kozminproregular', '', 7);
    }

    private function writePdfTextCenteredSized(Fpdi $pdf, float $centerX, float $y, string $text, int|float $fontSize): void
    {
        if (trim($text) === '') return;
        $pdf->SetFont('kozminproregular', '', $fontSize);
        $pdf->SetXY($centerX - 3.5, $y);
        $pdf->Cell(7, 0, $text, 0, 0, 'C');
        $pdf->SetFont('kozminproregular', '', 7);
    }

    private function writePdfDigitsSized(Fpdi $pdf, float $x, float $y, string $text, float $pitch, int|float $fontSize): void
    {
        $pdf->SetFont('kozminproregular', '', $fontSize);
        $this->writePdfDigits($pdf, $x, $y, $text, $pitch);
        $pdf->SetFont('kozminproregular', '', 7);
    }

    /** 住所等は文字数で切らず、実寸の幅・高さに合わせて折返しとフォントを調整する。 */
    private function writePdfTextInBox(Fpdi $pdf, float $x, float $y, float $width, float $height, string $text, float $fontSize): void
    {
        if (trim($text) === '') {
            return;
        }
        $padding = $pdf->getCellPaddings();
        $ratio = $pdf->getCellHeightRatio();
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->setCellHeightRatio(1.05);
        do {
            $pdf->SetFont('kozminproregular', '', $fontSize);
            $fits = $pdf->getStringHeight($width, $text, false, true, 0, 0) <= $height;
            if (!$fits) {
                $fontSize -= 0.2;
            }
        } while (!$fits && $fontSize > 1.0);
        $pdf->MultiCell($width, $height, $text, 0, 'L', false, 1, $x, $y, true, 0, false, true, $height, 'T', true);
        $pdf->setCellPaddings($padding['L'], $padding['T'], $padding['R'], $padding['B']);
        $pdf->setCellHeightRatio($ratio);
        $pdf->SetFont('kozminproregular', '', 7);
    }

    private function writePdfWrappedTextSized(Fpdi $pdf, float $x, float $y, string $text, int $maxWidth, float $lineHeight, int $maxLines, int|float $fontSize): void
    {
        $pdf->SetFont('kozminproregular', '', $fontSize);
        $this->writePdfWrappedText($pdf, $x, $y, $text, $maxWidth, $lineHeight, $maxLines);
        $pdf->SetFont('kozminproregular', '', 7);
    }
    private function writePdfTextSized(Fpdi $pdf, float $x, float $y, string $text, int|float $fontSize, int $maxWidth = 0): void
    {
        $pdf->SetFont('kozminproregular', '', $fontSize);
        $this->writePdfText($pdf, $x, $y, $text, $maxWidth);
        $pdf->SetFont('kozminproregular', '', 7);
    }
    private function writePdfWrappedText(Fpdi $pdf, float $x, float $y, string $text, int $maxWidth, float $lineHeight = 4.0, int $maxLines = 2): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        if ($maxWidth <= 0 || !function_exists('mb_strimwidth')) {
            $pdf->Text($x, $y, $text);
            return;
        }

        $remaining = $text;
        for ($line = 0; $line < $maxLines && $remaining !== ''; $line++) {
            $suffix = $line === $maxLines - 1 ? '...' : '';
            $part = mb_strimwidth($remaining, 0, $maxWidth, $suffix, 'UTF-8');
            $pdf->Text($x, $y + ($line * $lineHeight), $part);
            $remaining = mb_substr($remaining, mb_strlen(str_replace($suffix, '', $part), 'UTF-8'), null, 'UTF-8');
        }
    }
    private function writePdfText(Fpdi $pdf, float $x, float $y, string $text, int $maxWidth = 0): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        if ($maxWidth > 0 && function_exists('mb_strimwidth')) {
            $text = mb_strimwidth($text, 0, $maxWidth, '...', 'UTF-8');
        }

        $pdf->Text($x, $y, $text);
    }

    private function activeStaffRows(): Collection
    {
        return DB::connection('sqlsrv')
            ->table('dbo.mx_staffs')
            ->select(['staff_id', 'staff_name', 'tai_date', 'staff_division', 'employment', 'section', 'tax_amount'])
            ->where(function ($query): void {
                $query->whereNull('tai_date')
                    ->orWhere(DB::raw("LTRIM(RTRIM(CAST(tai_date AS nvarchar(50))))"), '=', '')
                    ->orWhereDate('tai_date', '>=', date('Y-m-d'));
            })
            ->where(function ($query): void {
                $query->whereNull('staff_division')
                    ->orWhere(DB::raw("CAST(staff_division AS nvarchar(100))"), 'not like', '%業務委託%');
            })
            ->orderBy('staff_id')
            ->get();
    }

    /** @return array<string, string> */
    private function formatApplication(object $application): array
    {
        $status = $this->resolveApplicationStatus($application);

        // 「反映」は氏名・住所等がmx_staffsへ実際に書き込み済みかどうかの目印。
        // 独立ステータスにはせず、confirmed_atより後にreflected_atが無ければ
        // 「確認済だがまだ反映していない」として詳細画面で警告表示する。
        $personalInfoChanged = (int) ($application->personal_info_changed ?? 0) === 1;
        $confirmedAt = $application->confirmed_at ?? null;
        $reflectedAt = $application->reflected_at ?? null;
        $needsReflect = $personalInfoChanged
            && ($reflectedAt === null || ($confirmedAt !== null && strtotime((string) $confirmedAt) > strtotime((string) $reflectedAt)));

        return [
            'application_id' => (string) ($application->nen_tyo_no ?? ''),
            'staff_id' => trim((string) ($application->staff_id ?? '')),
            'target_year' => (string) (!empty($application->year_end) ? \Carbon\Carbon::parse($application->year_end)->format('Y') : ''),
            'nen_tyo_no' => (string) ($application->nen_tyo_no ?? ''),
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'needs_reflect' => $needsReflect,
            'personal_info_changed' => $this->bitLabel($application->personal_info_changed ?? null),
            'dependents_changed' => $this->bitLabel($application->dependents_changed ?? null),
            'insurance_deduction_changed' => $this->bitLabel($application->insurance_deduction_changed ?? null),
            'housing_loan_changed' => $this->bitLabel($application->housing_loan_changed ?? null),
            'previous_job_withholding_changed' => $this->bitLabel($application->previous_job_withholding_changed ?? null),
            'previous_job_already_submitted' => $this->bitLabel($application->previous_job_already_submitted ?? null),
            'special_collection_requested' => $this->bitLabel($application->special_collection_requested ?? null),
            'submitted_at' => $this->dateLabel($application->submitted_at ?? null),
            'confirmed_at' => $this->dateLabel($application->confirmed_at ?? null),
            'reflected_at' => $this->dateLabel($application->reflected_at ?? null),
            'new_address' => trim((string) ($application->new_address ?? '')),
            'new_address_furi' => trim((string) ($application->new_address_furi ?? '')),
            'new_staff_name' => trim((string) ($application->new_staff_name ?? '')),
            'new_staff_name_furi' => trim((string) ($application->new_staff_name_furi ?? '')),
            'new_birthday' => trim((string) ($application->new_birthday ?? '')),
            'setai_nushi' => trim((string) ($application->setai_nushi ?? '')),
            'setai_zoku_gara' => trim((string) ($application->setai_zoku_gara ?? '')),
            'address_change_certificate_original_name' => trim((string) ($application->address_change_certificate_original_name ?? '')),
            'name_change_certificate_original_name' => trim((string) ($application->name_change_certificate_original_name ?? '')),
            'return_note' => trim((string) ($application->return_note ?? '')),
            'spouse_changed' => $this->bitLabel($application->spouse_changed ?? null),
        ];
    }

    /** @return array<string, string> */
    /**
     * $nenTyoSectionは対象年調行(mx_nen_tyo.section、対象者作成時点で固定した所属)。
     * 年調は是正で過去年度をやり直す前提の機能なので、帳票の会社・店舗は「今の」所属
     * (mx_staffs.section)ではなく、対象年度時点の所属で解決する必要がある
     * （転籍した人の過去年度書類が今の会社名で印刷されてしまう不具合を2026-08-24に修正、
     * 給与のmx_kyuyo_shou.sectionと同じ考え方）。呼び出し元は必ずmx_nen_tyo行の
     * sectionを渡すこと。
     */
    private function staffDetail(string $staffId, ?string $nenTyoSection = null): array
    {
        if ($staffId === '') {
            return [];
        }

        $row = DB::connection('sqlsrv')
            ->table('dbo.mx_staffs')
            ->where('staff_id', $staffId)
            ->first();

        if (!$row) {
            return [];
        }

        $detail = $this->objectToArray($row);
        $section = trim((string) ($nenTyoSection ?? ''));
        $storeCode = $section !== '' && ctype_digit($section) ? str_pad($section, 3, '0', STR_PAD_LEFT) : $section;
        if ($storeCode !== '') {
            $company = DB::connection('sqlsrv')
                ->table('dbo.mx_stores as s')
                ->leftJoin('dbo.mx_companies as c', 's.company_id', '=', 'c.company_id')
                ->where('s.store_code', $storeCode)
                ->first([
                    's.store_name',
                    'c.company_id',
                    'c.company_name',
                    'c.company_address',
                    'c.corporate_number',
                    'c.tel',
                    'c.seal_image_path',
                ]);

            if ($company) {
                $detail['store_name'] = trim((string) ($company->store_name ?? ''));
                $detail['company_id'] = trim((string) ($company->company_id ?? ''));
                $detail['company_name'] = trim((string) ($company->company_name ?? ''));
                $detail['company_address'] = trim((string) ($company->company_address ?? ''));
                $detail['corporate_number'] = trim((string) ($company->corporate_number ?? ''));
                $detail['company_tel'] = trim((string) ($company->tel ?? ''));
                $detail['company_seal_image_path'] = trim((string) ($company->seal_image_path ?? ''));
            }
        }

        return $detail;
    }

    /** @return array<string, string> */
    private function nenTyoDetail(object $application, string $staffId, int $targetYear): array
    {
        $query = DB::connection('sqlsrv_payroll')->table('dbo.mx_nen_tyo');
        $nenTyoNo = (int) ($application->nen_tyo_no ?? 0);
        abort_unless($nenTyoNo > 0, 422, '年調レコードIDがありません。別条件での代替検索は行いません。');
        $query->where('nen_tyo_no', $nenTyoNo);

        $row = $query->first();
        abort_unless($row, 404, '指定された年調レコードが存在しません。');
        $nenTyo = $this->objectToArray($row);

        // 生命保険料・地震保険料の内訳（新旧生命保険・介護医療・新旧個人年金・地震・旧長期損害の
        // 各申告額）は mx_nen_tyo ではなく mx_deduction_shou（nen_tyo_noで1:1）に保存されている。
        // ここで合わせて取得し、以降は $nenTyo 配列から他の列と同じように参照できるようにする。
        $deductionRow = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_deduction_shou')
            ->where('nen_tyo_no', (int) ($nenTyo['nen_tyo_no'] ?? 0))
            ->first();
        if ($deductionRow) {
            $nenTyo = array_merge($nenTyo, $this->objectToArray($deductionRow));
        }

        return $nenTyo;
    }

    /** @return list<array<string, string>> */
    private function fuyoRows(string $staffId, int $targetYear): array
    {
        if ($staffId === '') {
            return [];
        }

        $query = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_fuyo')
            ->where('staff_id', $staffId)->whereYear('registration_date', $targetYear)->orderBy('registration_date');

        return $query->orderBy('fuyo_no')->get()->map(fn($row): array => $this->objectToArray($row))->all();
    }

    /** @return list<array<string, string>> */
    private function hokenRows(string $staffId, int $targetYear): array
    {
        if ($staffId === '') {
            return [];
        }

        return DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_hoken')
            ->where('insurance_staff_no', $staffId)
            ->whereYear('insurance_year', $targetYear)
            ->orderBy('hoken_no')
            ->get()
            ->map(fn($row): array => $this->objectToArray($row))
            ->all();
    }

    /** @return array<string, array<string, string>> */
    private function nenTyoSummaryGroups(): array
    {
        return [
            '本人関係' => [
                'minor' => '未成年者',
                'foreigner' => '外国人',
                'death_retire' => '死亡退職',
                'disaster' => '災害者',
                'tax_amount' => '税額欄',
                'hon_shougai_toku' => '本人 特別障害者',
                'hon_shougai_ta' => '本人 一般障害者',
                'ippan_kafu' => '一般寡婦（旧・現在は使用しない）',
                'toku_kafu' => '特別寡婦（旧・現在は使用しない）',
                'hitori_oya' => 'ひとり親',
                'kafu' => '寡婦',
                'student' => '勤労学生',
                'halfway' => '中途',
                'futu_tyoushu' => '普通徴収',
                'fuyo_deduction_report' => '扶養控除申告',
                'nen_tyo_false' => '年調しない',
            ],
            '給与・税額' => [
                'kyuyo_teate_sum' => '給与・手当等',
                'bonus_etc' => '賞与等',
                'bonus_kyuyo_sum' => '計',
                'shotoku_deduction' => '所得控除後',
                'sa_kazei_shotoku' => '差引課税所得',
                'kyuyo_teate_tax' => '給与手当税額',
                'bonus_tax' => '賞与税額',
                'nentyo_shotoku_amo' => '年調所得税額',
                'nentyo_nen_tax' => '年調年税額',
                'sa_excess' => '差引過不足',
            ],
            '社保・控除' => [
                'kyu_syaho_fee_kou' => '給与社会保険料控除',
                'shin_syaho_fee_kou' => '申告社会保険料控除',
                'shun_kigyou_fee_kou' => '小規模共済掛金控除',
                'seimei_fee_kou' => '生命保険料控除',
                'jishun_fee_kou' => '地震保険料控除',
                'deduction_sum' => '控除額合計',
                'kiso_bunrui' => '基礎控除分類',
                'kiso_koujyo' => '基礎控除',
                'tyosei_koujyo' => '調整控除',
                'shotoku_deduction_sum' => '所得控除合計',
            ],
            '配偶者関係' => [
                'haigu_umu' => '配偶者有無',
                'haigu_kou_umu' => '配偶者控除有無',
                'haigu_bunrui' => '配偶者控除分類',
                'haigu_shotoku' => '配偶者所得',
                'haigu_deduction' => '配偶者控除',
                'haigu_toku_deduction' => '配偶者特別控除',
            ],
            '扶養関係' => [
                'toku_fu' => '特定扶養親族',
                'tokutei_shinzoku_tokubetsu_koujo' => '特定親族特別控除',
                'rou_dou' => '老人 同居',
                'rou_dou_gai' => '老人 同居以外',
                'fuyo_ta' => 'その他扶養親族',
                'shougai_dou_toku' => '同居特別障害者',
                'shougai_toku' => '特別障害者',
                'shougai_ta' => 'その他障害者',
                'dependent_under_16' => '16歳未満扶養親族',
                'tyosei_koujyo_select' => '所得金額調整控除',
            ],
            '前職情報' => [
                'zen_shotoku' => '前職所得',
                'zen_syaho_kou' => '前職社会保険',
                'zen_kyuyo_tax' => '前職給与税',
                'zen_bonus_tax' => '前職賞与税',
                'zen_tai_date' => '前職退職日',
                'zen_syamei' => '前職会社名',
                'zen_add' => '前職住所',
            ],
            '住宅・定額減税' => [
                'jyu_kari_kou' => '住宅借入控除',
                'jyu_kojyo_kubun' => '住宅控除区分',
                'toku_kubun' => '特定取得区分',
                'koujyo_kubun_no' => '控除区分番号',
                'teigakugenzai_max' => '定額減税上限',
                'teigakugenzai_sum' => '定額減税額',
            ],
        ];
    }
    /** @return array<string, int> */
    private function nenTyoNoMap(int $targetYear): array
    {
        $rows = DB::connection('sqlsrv_payroll')
            ->table('dbo.mx_nen_tyo')
            ->select(['nen_tyo_no', 'staff_id'])
            ->whereYear('year_end', $targetYear)
            ->orderBy('staff_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $staffId = trim((string) ($row->staff_id ?? ''));
            $nenTyoNo = (int) ($row->nen_tyo_no ?? 0);
            if ($staffId !== '' && $nenTyoNo > 0 && !array_key_exists($staffId, $map)) {
                $map[$staffId] = $nenTyoNo;
            }
        }

        return $map;
    }

    /**
     * @param array<int, mixed> $staffIds
     * @return array<string, array{staff_name:string,nyu_date:string,tai_date:string}>
     */
    private function staffListDetails(array $staffIds): array
    {
        $staffIds = array_values(array_unique(array_filter(array_map(static fn($value): string => trim((string) $value), $staffIds))));
        if ($staffIds === []) {
            return [];
        }

        $details = [];
        $rows = DB::connection('sqlsrv')
            ->table('dbo.mx_staffs')
            ->whereIn('staff_id', $staffIds)
            ->get(['staff_id', 'staff_name', 'nyu_date', 'tai_date', 'tax_amount']);

        foreach ($rows as $row) {
            $staffId = trim((string) ($row->staff_id ?? ''));
            if ($staffId === '') {
                continue;
            }

            $details[$staffId] = [
                'staff_name' => trim((string) ($row->staff_name ?? '')),
                'nyu_date' => $this->valueLabel($row->nyu_date ?? '', 'nyu_date'),
                'tai_date' => $this->valueLabel($row->tai_date ?? '', 'tai_date'),
                'tax_amount' => trim((string) ($row->tax_amount ?? '')),
            ];
        }

        return $details;
    }

    /** @return array<string, string> */
    private function objectToArray(object $row): array
    {
        $values = [];
        foreach (get_object_vars($row) as $key => $value) {
            $values[$key] = $this->valueLabel($value, $key);
        }

        return $values;
    }

    private function valueLabel(mixed $value, string $key = ''): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y/m/d');
        }

        $text = trim((string) $value);
        if ($this->isDateOnlyColumn($key) && preg_match('/^\d{4}-\d{2}-\d{2}/', $text) === 1) {
            return str_replace('-', '/', substr($text, 0, 10));
        }

        if ($this->isDisplayNumber($text, $key)) {
            $number = (float) str_replace(',', '', $text);
            if (abs($number - round($number)) < 0.00001) {
                return number_format($number, 0);
            }

            return rtrim(rtrim(number_format($number, 4, '.', ','), '0'), '.');
        }

        return $text;
    }

    private function isDisplayNumber(string $text, string $key): bool
    {
        if ($text === '' || preg_match('/^-?(?:\d+(?:\.\d+)?|\.\d+)$/', $text) !== 1) {
            return false;
        }

        $key = strtolower($key);
        foreach (['id', 'no', 'code', 'year', 'date', 'birthday', 'birth', 'zip', 'tel', 'phone'] as $part) {
            if (str_contains($key, $part)) {
                return false;
            }
        }

        return true;
    }

    private function isDateOnlyColumn(string $key): bool
    {
        $key = strtolower($key);
        return str_ends_with($key, '_date')
            || str_contains($key, 'birthday')
            || str_contains($key, 'birth')
            || in_array($key, ['registration_date', 'nyu_date', 'tai_date'], true);
    }

    /**
     * 保存済みの申請状態と計算ロックから表示状態を判定する。
     * 申請状態の欠損をロックやマスタから正常な状態へ補完しない。
     */
    /**
     * @param array{tai_date?: string, tax_amount?: string} $staffDetail
     */
    private function resolveApplicationStatus(object $nenTyo, array $staffDetail = []): string
    {
        $status = trim((string) ($nenTyo->application_status ?? ''));
        if ($status === '') return ''; // 未設定を別項目から正常な状態へ補完しない。
        if ((int) ($nenTyo->edit_lock ?? 0) === 1 && in_array($status, ['', 'draft', 'submitted', 'confirmed'], true)) {
            return 'finalized';
        }
        if ($status !== '' && $status !== 'draft') {
            return $status;
        }

        // 保存状態がdraftの場合に限り、就業情報から退職を、年調保存値から乙欄を判定する。
        // 明示的に保存された提出済み・確認済み等の状態は上で返している。
        $taiDate = trim((string) ($staffDetail['tai_date'] ?? ''));
        if ($taiDate !== '') {
            $taiTimestamp = strtotime($taiDate);
            if ($taiTimestamp !== false && $taiTimestamp < time()) {
                return 'retired';
            }
        }

        if (trim((string) ($nenTyo->tax_amount ?? '')) === '乙欄') {
            return 'otsu';
        }

        return 'draft';
    }

    /** @return array<string, string> */
    private function statusOptions(): array
    {
        return [
            'draft' => '未提出',
            'submitted' => '提出済',
            'returned' => '差戻し',
            'confirmed' => '確認済',
            'finalized' => '確定済',
            'excluded' => '対象外',
            'retired' => '退職済',
            'otsu' => '乙欄',
        ];
    }

    private function statusLabel(string $status): string
    {
        return $this->statusOptions()[$status] ?? $status;
    }

    private function bitLabel(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return ((int) $value) === 1 ? 'あり' : 'なし';
    }

    private function dateLabel(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable((string) $value))->format('Y/m/d H:i');
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date'=>'日付の形式が不正です。保存内容を確認してください。']);
        }
    }
}
