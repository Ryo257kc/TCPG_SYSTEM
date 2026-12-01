<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class YearEndInsuranceAttachmentDisplayTest extends TestCase
{
    public function test_staff_master_current_year_dependents_remain_editable_with_next_year_rows(): void
    {
        DB::shouldReceive('connection')->never();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01'));
        $html = view('admin_v2.master.staff.tabs.dependents', [
            'selectedStaffId' => 'TEST', 'keyword' => '', 'employmentFilter' => 'active', 'companyFilter' => '',
            'fuyoRows' => [
                ['fuyo_no' => 1, '_registration_year' => '2027', 'fuyo_name' => '翌年'],
                ['fuyo_no' => 2, '_registration_year' => '2026', 'fuyo_name' => '今年A'],
                ['fuyo_no' => 3, '_registration_year' => '2026', 'fuyo_name' => '今年B'],
                ['fuyo_no' => 4, '_registration_year' => '2025', 'fuyo_name' => '前年'],
            ],
        ])->render();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        foreach ([1, 2, 3] as $id) {
            self::assertCount(1, $xpath->query('//form[contains(@class,"master-editable")][input[@name="fuyo_no" and @value="'.$id.'"]]'));
        }
        self::assertCount(0, $xpath->query('//form[input[@name="fuyo_no" and @value="4"]]'));
        $ids = [];
        foreach ($xpath->query('//form[contains(@class,"master-editable")]') as $form) {
            $ids[] = $form->getAttribute('id');
            self::assertCount(1, $xpath->query('.//button[@data-edit-target="'.$form->getAttribute('id').'"]', $form));
        }
        self::assertSame($ids, array_values(array_unique($ids)));
        $this->travelBack();
    }

    private function renderAdmin(array $nenTyo = [], array $hokenRows = [], array $fuyoRows = [], array $state = []): string
    {
        DB::shouldReceive('connection')->never();
        $reflection = new \ReflectionClass(\App\Http\Controllers\Admin\V2\YearEndAdjustmentV2Controller::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $application = $reflection->getMethod('formatApplication')->invoke($controller, (object) ($state + ['application_status' => 'submitted']));
        return view('admin_v2.work.year_end_adjustments.show', [
            'applicationId' => 1, 'targetYear' => 2026, 'application' => $application,
            'staff' => [], 'nenTyo' => $nenTyo, 'nenTyoSummaryGroups' => [],
            'kisoBracketOptions' => [], 'fuyoRows' => $fuyoRows, 'hokenRows' => $hokenRows,
            'spouseFuyoRow' => null, 'spouseComputedIncomePreview' => null,
            'errors' => new \Illuminate\Support\ViewErrorBag(),
        ])->render();
    }

    public function test_content_confirmation_locks_content_but_keeps_calculation_and_previews_available(): void
    {
        $html = $this->renderAdmin(['nen_tyo_no' => '1', 'edit_lock' => 0], [
            ['hoken_no' => 20, 'certificate_file_path' => 'a.pdf'],
        ], [], ['application_status' => 'confirmed', 'edit_lock' => 0]);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        self::assertCount(4, $xpath->query('//fieldset[@disabled]'));
        self::assertCount(1, $xpath->query('//button[@id="nen-tyo-edit-toggle-btn" and not(@disabled)]'));
        self::assertCount(1, $xpath->query('//button[@id="nen-tyo-lock-toggle-btn" and not(@disabled)]'));
        self::assertStringContainsString('内容確認を解除', $html);
        self::assertStringContainsString('/hoken/20/certificate-preview?insurance_number=1', $html);
        $html = $this->renderAdmin(['nen_tyo_no' => '1', 'edit_lock' => 1], [], [], ['application_status' => 'confirmed', 'edit_lock' => 1]);
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($dom);
        self::assertCount(1, $xpath->query('//button[@id="nen-tyo-edit-toggle-btn" and @disabled]'));
        self::assertStringContainsString('計算の確定を解除', $html);
        self::assertStringNotContainsString('>内容確認を解除</button>', $html);
        self::assertStringContainsString('year-end-status-finalized', $html);
    }

    public function test_admin_insurance_amounts_show_commas_and_strip_them_on_submit(): void
    {
        $html = $this->renderAdmin([], [
            ['hoken_no' => 1, 'declared_amount' => '130,003'],
            ['hoken_no' => 2, 'declared_amount' => '250000'],
        ]);
        self::assertStringContainsString('name="declared_amount" value="130,003"', $html);
        self::assertStringContainsString('name="declared_amount" value="250,000"', $html);
        self::assertSame(3, substr_count($html, "this.elements.declared_amount.value.replace(/,/g, '')"));
        self::assertStringNotContainsString('type="number" name="declared_amount"', $html);
    }

    public function test_admin_insurance_numbers_follow_list_order_and_are_passed_to_preview(): void
    {
        $html = $this->renderAdmin([], [
            ['hoken_no' => 20, 'insurance_company' => '保険会社A', 'declared_amount' => 100, 'certificate_file_path' => 'a.pdf'],
            ['hoken_no' => 80, 'insurance_company' => '保険会社B', 'declared_amount' => 200, 'certificate_file_path' => 'b.pdf'],
        ]);
        self::assertStringContainsString('保険1　保険会社A', $html);
        self::assertStringContainsString('保険2　保険会社B', $html);
        self::assertStringContainsString('/hoken/20/certificate-preview?insurance_number=1', $html);
        self::assertStringContainsString('/hoken/80/certificate-preview?insurance_number=2', $html);
        self::assertStringContainsString('保険1 証明書を開く', $html);
        $this->app->instance('request', \Illuminate\Http\Request::create('/?insurance_number=2'));
        $preview = view('admin_v2.work.year_end_adjustments.certificate_preview', [
            'fileName' => 'b.pdf', 'fileUrl' => '/b.pdf', 'extension' => 'pdf',
            'isImage' => false, 'isPdf' => true, 'isXml' => false,
            'xmlParsed' => null, 'signatureVerification' => null,
            'hokenNo' => 80, 'applicationId' => 1, 'targetYear' => 2026,
        ])->render();
        self::assertStringContainsString('保険2　証明書プレビュー：b.pdf', $preview);
    }

    public function test_reviewed_empty_housing_and_previous_job_add_controls_are_hidden(): void
    {
        foreach (['submitted', 'confirmed', 'finalized'] as $status) {
            foreach ([false, true] as $hasContent) {
                $html = $this->renderAdmin($hasContent ? [
                    'jyu_kari_kou' => 100000, 'zen_syamei' => '前職会社',
                    'housing_loan_certificate_file_path' => 'housing.pdf',
                    'previous_job_certificate_file_path' => 'previous.pdf',
                ] : [], [], [], ['application_status' => $status]);
                $dom = new \DOMDocument();
                @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
                $xpath = new \DOMXPath($dom);
                foreach (['housing-loan-section', 'previous-job-section'] as $section) {
                    $hidden = $status !== 'submitted' && !$hasContent;
                    self::assertCount($hidden ? 1 : 0, $xpath->query('//section[@id="'.$section.'"]//details[@hidden]'));
                    self::assertCount($hasContent ? 1 : 0, $xpath->query('//section[@id="'.$section.'"]//details[@open]'));
                    self::assertCount($hasContent ? 1 : 0, $xpath->query('//section[@id="'.$section.'"]//a[@target="_blank"]'));
                }
            }
        }
    }

    public function test_admin_previous_job_retirement_date_uses_valid_date_input_format(): void
    {
        foreach (['2026/10/31', '2026-10-31', '2026-10-31 00:00:00', null] as $date) {
            $html = $this->renderAdmin(['zen_tai_date' => $date]);
            $expected = $date === null ? '' : '2026-10-31';
            self::assertStringContainsString('name="zen_tai_date" value="'.$expected.'"', $html);
        }
    }

    public function test_admin_previous_job_amounts_show_commas_and_strip_them_on_submit(): void
    {
        $html = $this->renderAdmin([
            'zen_shotoku' => '1234567', 'zen_syaho_kou' => '123,456',
            'zen_kyuyo_tax' => '12000', 'zen_bonus_tax' => 0,
        ]);
        foreach (['zen_shotoku' => '1,234,567', 'zen_syaho_kou' => '123,456', 'zen_kyuyo_tax' => '12,000', 'zen_bonus_tax' => '0'] as $field => $value) {
            self::assertStringContainsString('type="text" inputmode="decimal" name="'.$field.'" value="'.$value.'"', $html);
        }
        self::assertStringContainsString("['zen_shotoku', 'zen_syaho_kou', 'zen_kyuyo_tax', 'zen_bonus_tax'].forEach", $html);
        self::assertStringContainsString("this.elements[name].value.replace(/,/g, '')", $html);
        $empty = $this->renderAdmin();
        self::assertStringContainsString('name="zen_shotoku" value=""', $empty);
    }

    public function test_admin_dependent_birthdays_use_valid_date_input_format(): void
    {
        $html = $this->renderAdmin([], [], [
            ['fuyo_no' => 1, 'fuyo_relationship' => '配偶者', 'fuyo_birthday' => '1990/04/05', 'fuyo_shunyu' => '1,030,000'],
            ['fuyo_no' => 2, 'fuyo_relationship' => '子', 'fuyo_birthday' => '2020-06-07'],
            ['fuyo_no' => 3, 'fuyo_birthday' => null],
        ]);
        self::assertStringContainsString('name="fuyo_birthday" value="1990-04-05"', $html);
        self::assertStringContainsString('name="fuyo_birthday" value="2020-06-07"', $html);
        self::assertStringContainsString('name="fuyo_birthday" value=""', $html);
        self::assertStringContainsString('name="fuyo_shunyu" value="1,030,000"', $html);
        self::assertStringContainsString("this.elements.fuyo_shunyu.value.replace(/,/g, '')", $html);
        self::assertStringContainsString('title="2026年12月31日時点">36歳</span>', $html);
        self::assertStringContainsString('title="2026年12月31日時点">6歳</span>', $html);
        self::assertSame(2, substr_count($html, 'title="2026年12月31日時点"'));
    }

    public function test_admin_empty_forms_are_collapsed_and_saved_attachments_remain_visible_without_filenames(): void
    {
        $empty = $this->renderAdmin();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$empty);
        $xpath = new \DOMXPath($dom);
        self::assertCount(3, $xpath->query('//details[not(@open)]'));
        $saved = $this->renderAdmin([
            'previous_job_certificate_file_path' => 'previous.pdf',
            'housing_loan_certificate_file_path' => 'housing.pdf',
            'disability_certificate_file_path' => 'disability.pdf',
            'name_change_certificate_file_path' => 'name.pdf',
            'address_change_certificate_file_path' => 'address.pdf',
        ]);
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$saved);
        $xpath = new \DOMXPath($dom);
        self::assertCount(2, $xpath->query('//details[@open]'));
        foreach (['previous-job', 'housing-loan'] as $section) {
            self::assertCount(1, $xpath->query('//section[@id="'.$section.'-section"]//a[contains(@href,"certificate")]'));
        }
        self::assertStringContainsString('本人の障害者手帳を開く', $saved);
        self::assertStringContainsString('氏名変更の添付を開く', $saved);
        self::assertStringContainsString('住所変更の添付を開く', $saved);
    }

    private function renderInsurance(array $rows, bool $editable = true): string
    {
        $rows = array_map(fn(array $row): array => $row + ['declared_amount' => null], $rows);
        DB::shouldReceive('connection')->never();
        $application = array_fill_keys([
            'personal_info_changed', 'previous_job_withholding_changed', 'spouse_changed',
            'dependents_changed', 'insurance_deduction_changed', 'housing_loan_changed',
        ], 0);
        return view('staff_portal.year_end.index', [
            'errors' => new \Illuminate\Support\ViewErrorBag(),
            'displayName' => 'テスト', 'targetYear' => 2026, 'editable' => $editable,
            'statusLabel' => '下書き', 'application' => $application, 'currentNenTyo' => [],
            'currentAddress' => '', 'currentAddressFuri' => '', 'currentStaffName' => '',
            'currentStaffNameFuri' => '', 'currentBirthday' => '', 'currentHeadHouse' => '',
            'currentRelationship' => '', 'dependentRows' => [], 'spouseFuyoRow' => null,
            'hokenRows' => $rows, 'hasPreviousYearInsurance' => false,
        ])->render();
    }

    public function test_saved_paths_clear_warnings_even_when_original_filename_is_missing(): void
    {
        $html = $this->renderInsurance([
            ['hoken_no' => 1, 'certificate_file_path' => 'insurance/one.pdf', 'certificate_original_name' => '証明書.pdf'],
            ['hoken_no' => 2, 'certificate_file_path' => 'insurance/two.pdf', 'certificate_original_name' => null],
        ]);
        self::assertStringNotContainsString('証憑未添付あり', $html);
        self::assertStringNotContainsString('証憑ファイルが未添付です', $html);
        self::assertStringContainsString('現在のファイル', $html);
        self::assertStringContainsString('/staff/year-end-adjustment/certificate/insurance/1', $html);
        self::assertStringContainsString('保存済みの添付をプレビュー', $html);
    }

    public function test_one_missing_path_keeps_header_and_row_warning_even_if_filename_exists(): void
    {
        $html = $this->renderInsurance([
            ['hoken_no' => 1, 'certificate_file_path' => 'insurance/one.pdf'],
            ['hoken_no' => 2, 'certificate_file_path' => null, 'certificate_original_name' => '名前だけ.pdf'],
        ]);
        self::assertStringContainsString('証憑未添付あり', $html);
        self::assertSame(1, substr_count($html, '証憑ファイルが未添付です'));
    }

    public function test_no_insurance_rows_do_not_show_attachment_warning(): void
    {
        $html = $this->renderInsurance([]);
        self::assertStringNotContainsString('証憑未添付あり', $html);
        self::assertStringNotContainsString('証憑ファイルが未添付です', $html);
    }

    public function test_submitted_insurance_hides_actions_but_keeps_attachment_preview(): void
    {
        $rows = [['hoken_no' => 1, 'certificate_file_path' => 'insurance/one.pdf']];
        $submitted = $this->renderInsurance($rows, false);
        self::assertStringNotContainsString('class="year-end-row-actions"', $submitted);
        self::assertStringContainsString('/staff/year-end-adjustment/certificate/insurance/1', $submitted);
        self::assertStringContainsString('class="year-end-row-actions"', $this->renderInsurance($rows));
    }

    public function test_draft_button_is_added_only_to_the_insurance_form(): void
    {
        $html = $this->renderInsurance([]);
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($dom);
        $buttons = $xpath->query('//button[@name="insurance_save_mode"]');
        self::assertCount(2, $buttons);
        foreach ($buttons as $button) {
            self::assertStringContainsString('/insurance', $xpath->query('ancestor::form', $button)->item(0)->getAttribute('action'));
        }
        self::assertStringContainsString('value="draft"', $html);
        self::assertStringContainsString('value="complete"', $html);
        self::assertStringNotContainsString('insuranceYes.checked', $html);
    }
}
