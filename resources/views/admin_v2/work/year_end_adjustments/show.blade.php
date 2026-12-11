<!DOCTYPE html>
<html lang="ja">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TCPG SYSTEM - 年末調整詳細</title>
    <link rel="stylesheet" href="{{ asset('css/admin_v2/app-frame.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin_v2/app-ui.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin_v2/data_table.css') }}">
    <style>
        .year-end-content-fields {
            border: 0;
            padding: 0;
            margin: 0;
            min-width: 0;
        }

        .year-end-content-fields:disabled button,
        .year-end-content-fields:disabled input[type="file"] {
            display: none;
        }

        .wrap>.panel {
            border: var(--admin-card-border);
            background: var(--admin-surface-bg);
        }

        .wrap>.panel+.panel {
            margin-top: 20px;
        }

        .wrap>.panel>.section-title {
            color: var(--admin-heading-color);
        }

        .wrap .year-end-table td {
            background: var(--admin-card-bg);
        }

        .year-end-insurance-proof a,
        .wrap a[href*="/certificate"] {
            color: #174f86;
            background: #e7f1ff;
            border: 1px solid #8eafd4;
            border-radius: 6px;
            padding: 6px 10px;
            display: inline-block;
            font-weight: 700;
        }

        .year-end-insurance-proof a:hover,
        .wrap a[href*="/certificate"]:hover {
            background: #d6e7fc;
            border-color: #426e9d;
        }

        .year-end-detail-grid {
            display: grid;
            grid-template-columns: repeat(12, minmax(0, 1fr));
            gap: 10px;
        }

        .year-end-detail-card {
            box-sizing: border-box;
            min-width: 0;
            border: 1px solid #d3dff0;
            border-radius: 8px;
            background: var(--admin-card-bg);
            padding: 10px 12px;
        }

        .year-end-detail-card h2 {
            margin: 0 0 8px;
            font-size: 15px;
        }

        .year-end-fields {
            display: grid;
            grid-template-columns: minmax(60px, max-content) minmax(0, 1fr);
            gap: 6px 10px;
            font-size: 13px;
        }

        .year-end-fields dt {
            color: #667085;
            font-weight: 700;
        }

        .year-end-fields dd {
            margin: 0;
            overflow-wrap: anywhere;
        }

        .year-end-table-wrap {
            max-width: 100%;
            overflow: auto;
        }

        .year-end-table {
            min-width: 900px;
        }

        .year-end-status {
            display: inline-flex;
            min-width: 70px;
            justify-content: center;
            border-radius: 999px;
            padding: 4px 8px;
            background: #eef4ff;
            color: #1f4f8f;
            font-size: 12px;
            font-weight: 800;
        }

        .year-end-summary-blocks {
            display: grid;
            grid-template-columns: repeat(12, minmax(0, 1fr));
            gap: 10px;
        }

        .year-end-summary-block {
            box-sizing: border-box;
            min-width: 0;
            border: 1px solid #d3dff0;
            border-radius: 8px;
            background: var(--admin-card-bg);
            padding: 10px 12px;
        }

        .year-end-summary-block h3 {
            margin: 0 0 10px;
            font-size: 14px;
        }

        .year-end-insurance-list {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(420px, 1fr));
            gap: 18px;
        }

        .year-end-insurance-item {
            min-width: 0;
            border: var(--admin-card-border);
            border-radius: 8px;
            background: var(--admin-card-bg);
            padding: 14px;
        }

        .year-end-insurance-head {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            align-items: flex-start;
            gap: 8px;
            margin-bottom: 12px;
            padding-bottom: 10px;
            border-bottom: 2px solid var(--admin-divider-color);
        }

        .year-end-insurance-title {
            min-width: 0;
            overflow-wrap: anywhere;
            font-size: 14px;
            font-weight: 800;
            color: #1f2937;
        }

        .year-end-insurance-meta {
            margin-top: 3px;
            color: #667085;
            font-size: 12px;
        }

        .year-end-insurance-amount {
            min-width: 80px;
            text-align: right;
            color: #0f766e;
            font-size: 16px;
            font-weight: 800;
            white-space: nowrap;
        }

        .year-end-insurance-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px 12px;
            font-size: 13px;
        }

        .year-end-insurance-field dt {
            color: #667085;
            font-size: 12px;
            font-weight: 700;
        }

        .year-end-insurance-field dd {
            margin: 2px 0 0;
            overflow-wrap: anywhere;
        }

        .year-end-insurance-proof {
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px solid var(--admin-card-accent-color);
            font-size: 13px;
        }

        .year-end-proof-missing {
            color: #b42318;
            font-weight: 800;
        }

        .year-end-hoken-form {
            display: grid;
            gap: 8px;
            min-width: 0;
        }

        .year-end-hoken-edit-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 6px 10px;
            min-width: 0;
        }

        .year-end-hoken-field {
            display: grid;
            grid-template-columns: 92px minmax(0, 1fr);
            align-items: center;
            gap: 6px;
            min-width: 0;
            font-size: 12px;
            font-weight: 700;
            color: #667085;
        }

        .year-end-hoken-field input,
        .year-end-hoken-field textarea {
            width: 100%;
            min-width: 0;
            border: 1px solid #cfd8e3;
            border-radius: 4px;
            background: var(--admin-card-bg);
            padding: 4px 6px;
            color: #111827;
            font-size: 13px;
            font-weight: 400;
            box-sizing: border-box;
        }

        .year-end-hoken-field-wide {
            grid-column: 1 / -1;
        }

        .year-end-birthday-value {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            min-width: 0;
        }

        .year-end-birthday-value input {
            flex: 1 1 130px;
        }

        .year-end-birthday-value span {
            white-space: nowrap;
            color: #254568;
        }

        .year-end-hoken-field-narrow input {
            max-width: 140px;
        }

        .year-end-hoken-field textarea {
            min-height: 42px;
            resize: vertical;
        }

        .year-end-hoken-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin-top: 2px;
        }

        .year-end-hoken-delete-form {
            margin: 0;
        }

        .year-end-hoken-delete-btn {
            color: #b42318;
            border-color: #f3c6c1;
        }

        .year-end-hoken-delete-btn:hover {
            background: #fef3f2;
            border-color: #b42318;
            color: #b42318;
        }

        .year-end-hoken-add {
            margin-top: 14px;
            border: 2px dashed #a7b7cc;
            border-radius: 8px;
            background: var(--admin-card-muted-bg);
            padding: 10px;
        }

        .year-end-hoken-add[open]>summary,
        #housing-loan-section details[open]>summary,
        #previous-job-section details[open]>summary {
            margin-bottom: 12px;
        }

        .btn-primary_year {
            background: #dd7119;
            border-color: #a86c12;
            color: #fff;
        }

        @media (max-width: 560px) {
            .year-end-insurance-list {
                grid-template-columns: 1fr;
            }

            .year-end-hoken-edit-grid {
                grid-template-columns: 1fr;
            }

            .year-end-hoken-field {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 1000px) {
            .year-end-detail-grid {
                grid-template-columns: 1fr;
            }
        }

        /* 計算結果サマリー：給与画面と同じ「編集ボタン→保存」の見せ方 */
        #nen-tyo-summary .actions {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }

        #nen-tyo-summary .actions .section-title {
            margin: 0;
        }

        #nen-tyo-summary .actions form {
            margin: 0;
        }

        #nen-tyo-summary .actions .btn:disabled {
            opacity: 0.45;
            cursor: not-allowed;
        }

        .year-end-summary-edit-input {
            width: 100%;
            box-sizing: border-box;
            border: 1px solid #cfd8e3;
            border-radius: 4px;
            background: var(--admin-card-bg);
            padding: 2px 4px;
            font-size: 13px;
        }

        .edit-only {
            display: none;
        }

        .year-end-summary-edit-input[type="checkbox"] {
            width: auto;
            padding: 0;
        }

        .is-editing .edit-only {
            display: inline-block;
        }

        .is-editing .view-only {
            display: none;
        }

        .year-end-changed-badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 12px;
        }

        .year-end-changed-badge.is-changed {
            background: #ffe3e3;
            color: #c53030;
        }

        .year-end-changed-badge.is-unchanged {
            background: #eee;
            color: #888;
        }
    </style>
</head>

<body>
    @php
    $contentLocked = in_array($application['status'], ['confirmed', 'finalized'], true) || (int) ($nenTyo['edit_lock'] ?? 0) === 1;
    @endphp
    @include('admin_v2.shared.global_nav')

    <div class="wrap">
        @include('shared.status_message')
        <div class="top">
            <h1 class="title">{{ $targetYear }}年　年末調整詳細</h1>
            <a href="{{ route('admin.work.year_end_adjustments', ['target_year' => $targetYear]) }}" class="btn btn-outline">一覧へ戻る</a>
            <a href="{{ route('admin.work.year_end_adjustments.hoken.preview', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">保険料控除申告書</a>
            <a href="{{ route('admin.work.year_end_adjustments.kiso.preview', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">基礎控除申告書</a>
            <a href="{{ route('admin.work.year_end_adjustments.fuyo.preview', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">扶養控除申告書</a>
            <a href="{{ route('admin.work.year_end_adjustments.gensen_bo.preview', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">源泉徴収簿</a>
            <a href="{{ route('admin.work.year_end_adjustments.gensen_hyou.preview', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">源泉徴収票</a>
        </div>

        <section class="panel">
            <div class="year-end-detail-grid">

                <div class="year-end-detail-card" style="grid-column: span 5;">
                    <h2>スタッフ情報</h2>
                    <dl class="year-end-fields">
                        <dt>スタッフID</dt>
                        <dd>{{ $application['staff_id'] }}</dd>
                        <dt>氏名カナ</dt>
                        <dd>{{ $staff['staff_name_furi'] ?? '---' }}</dd>
                        <dt>氏名</dt>
                        <dd class="f_size18"><b>{{ $staff['staff_name'] ?? '---' }}</b></dd>
                        <dt>生年月日</dt>
                        <dd>{{ $staff['birthday'] ?? '---' }}</dd>
                        <dt>性別</dt>
                        <dd>{{ $staff['sex'] ?? '---' }}</dd>
                        <dt>住所</dt>
                        <dd>{{ $staff['address'] ?? '---' }}</dd>
                        <dt>住所フリガナ</dt>
                        <dd>{{ $staff['address_furi'] ?? '---' }}</dd>
                        <dt>雇用区分</dt>
                        <dd>{{ $staff['employment'] ?? '---' }}</dd>
                        <dt>税区分</dt>
                        <dd>{{ !empty($nenTyo['tax_amount']) ? $nenTyo['tax_amount'] : '未設定' }}</dd>
                    </dl>
                </div>

                <div class="year-end-detail-card" style="grid-column: span 3;">
                    <h2>申請状況</h2>
                    <dl class="year-end-fields">
                        <dt>状態</dt>
                        <dd>
                            <span class="year-end-status year-end-status-{{ $application['status'] }}">{{ $application['status_label'] }}</span>
                            @if ($application['needs_reflect'] ?? false)
                            <span class="year-end-status year-end-status-draft-started">反映待ち</span>
                            @endif
                        </dd>
                        <dt>計算処理</dt>
                        <dd>{{ isset($nenTyo['edit_lock']) && in_array((string) $nenTyo['edit_lock'], ['1', 'true', 'True'], true) ? '処理済' : '未処理' }}</dd>
                        <dt>特徴希望</dt>
                        <dd>{{ $application['special_collection_requested'] !== '' ? $application['special_collection_requested'] : '未回答' }}</dd>
                        <dt>普通徴収</dt>
                        <dd>{{ $nenTyo['futu_tyoushu'] ?? '---' }}</dd>
                        <dt>処理済</dt>
                        <dd>{{ isset($nenTyo['edit_lock']) && in_array((string) $nenTyo['edit_lock'], ['1', 'true', 'True'], true) ? '済' : '未' }}</dd>
                    </dl>
                </div>

                <div class="year-end-detail-card" style="grid-column: span 4;">
                    <h2>変更申告</h2>
                    <dl class="year-end-fields">
                        <dt>個人情報</dt>
                        <dd>{{ $application['personal_info_changed'] !== '' ? $application['personal_info_changed'] : '未回答' }}</dd>
                        <dt>扶養</dt>
                        <dd>{{ $application['dependents_changed'] !== '' ? $application['dependents_changed'] : '未回答' }}</dd>
                        <dt>保険料控除</dt>
                        <dd>{{ $application['insurance_deduction_changed'] !== '' ? $application['insurance_deduction_changed'] : '未回答' }}</dd>
                        <dt>住宅ローン</dt>
                        <dd>{{ $application['housing_loan_changed'] !== '' ? $application['housing_loan_changed'] : '未回答' }}</dd>
                        <dt>前職源泉</dt>
                        <dd>{{ $application['previous_job_withholding_changed'] !== '' ? $application['previous_job_withholding_changed'] : '未回答' }}</dd>
                        <dt>提出日時</dt>
                        <dd>{{ $application['submitted_at'] !== '' ? $application['submitted_at'] : '---' }}</dd>
                        <dt>確認日時</dt>
                        <dd>{{ $application['confirmed_at'] !== '' ? $application['confirmed_at'] : '---' }}</dd>
                    </dl>
                </div>

            </div>
        </section>

        @if ($application['personal_info_changed'] === 'あり' || $application['dependents_changed'] === 'あり' || $application['spouse_changed'] === 'あり' || $application['insurance_deduction_changed'] === 'あり' || $application['previous_job_withholding_changed'] === 'あり' || $application['housing_loan_changed'] === 'あり' || in_array($application['status'], ['submitted', 'confirmed', 'finalized', 'returned'], true))
        <section class="panel" id="personal-info-section">
            <h2 class="section-title">スタッフ申告内容の確認</h2>
            <p class="year-end-note">氏名・住所・生年月日・世帯主情報はスタッフマスタにしか無く上書きされたら戻せないため、下の表で現在の登録内容と申告内容を見比べ、証憑を確認したうえで「実データへ反映」してください。それ以外（扶養・配偶者・保険料控除・住宅ローン・前職・本人状況）はスタッフの保存と同時に実データへ反映済みです。詳細確認・修正は各項目のリンク先で行えます。</p>

            @if ($application['personal_info_changed'] === 'あり' || !empty($nenTyo['name_change_certificate_file_path']) || !empty($nenTyo['address_change_certificate_file_path']))
            <h3>本人情報（申告内容・添付の確認）</h3>
            <form method="post" action="{{ route('admin.work.year_end_adjustments.personal_info.update', ['applicationId' => $applicationId]) }}" enctype="multipart/form-data">
                @csrf
                <fieldset class="year-end-content-fields" @disabled($contentLocked)>
                    <div class="year-end-table-wrap f_size12">
                        <table class="data-table year-end-table">
                            <thead>
                                <tr>
                                    <th>項目</th>
                                    <th>現在の登録（マスタ）</th>
                                    <th>申告内容（訂正可）</th>
                                    <th>証憑</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>氏名</td>
                                    <td>{{ $staff['staff_name'] ?? '---' }}</td>
                                    <td><input type="text" name="new_staff_name" value="{{ $application['new_staff_name'] }}" maxlength="50"></td>
                                    <td rowspan="2">
                                        @if (!empty($nenTyo['name_change_certificate_file_path']))
                                        <a href="{{ route('admin.work.year_end_adjustments.personal_info.certificate_file', ['applicationId' => $applicationId, 'type' => 'name']) }}" target="_blank" rel="noopener">{{ $application['name_change_certificate_original_name'] ?: '氏名変更の添付を開く' }}</a><br>
                                        @endif
                                        <input type="file" name="name_change_certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                                    </td>
                                </tr>
                                <tr>
                                    <td>フリガナ（氏名）</td>
                                    <td>{{ $staff['staff_name_furi'] ?? '---' }}</td>
                                    <td><input type="text" name="new_staff_name_furi" value="{{ $application['new_staff_name_furi'] }}" maxlength="50"></td>
                                </tr>
                                <tr>
                                    <td>生年月日</td>
                                    <td>{{ $staff['birthday'] ?? '---' }}</td>
                                    <td><input type="date" name="new_birthday" value="{{ substr($application['new_birthday'], 0, 10) }}"></td>
                                    <td>---</td>
                                </tr>
                                <tr>
                                    <td>住所</td>
                                    <td>{{ $staff['address'] ?? '---' }}</td>
                                    <td><input type="text" name="new_address" value="{{ $application['new_address'] }}" maxlength="255"></td>
                                    <td rowspan="2">
                                        @if (!empty($nenTyo['address_change_certificate_file_path']))
                                        <a href="{{ route('admin.work.year_end_adjustments.personal_info.certificate_file', ['applicationId' => $applicationId, 'type' => 'address']) }}" target="_blank" rel="noopener">{{ $application['address_change_certificate_original_name'] ?: '住所変更の添付を開く' }}</a><br>
                                        @endif
                                        <input type="file" name="address_change_certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                                    </td>
                                </tr>
                                <tr>
                                    <td>フリガナ（住所）</td>
                                    <td>{{ $staff['address_furi'] ?? '---' }}</td>
                                    <td><input type="text" name="new_address_furi" value="{{ $application['new_address_furi'] }}" maxlength="255"></td>
                                </tr>
                                <tr>
                                    <td>世帯主の氏名</td>
                                    <td>{{ ($staff['head_house'] ?? '') !== '' ? $staff['head_house'] : '---' }}</td>
                                    <td><input type="text" name="setai_nushi" value="{{ $application['setai_nushi'] }}" maxlength="50"></td>
                                    <td>---</td>
                                </tr>
                                <tr>
                                    <td>世帯主との続柄</td>
                                    <td>{{ ($staff['relationship'] ?? '') !== '' ? $staff['relationship'] : '---' }}</td>
                                    <td><input type="text" name="setai_zoku_gara" value="{{ $application['setai_zoku_gara'] }}" maxlength="20"></td>
                                    <td>---</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="year-end-hoken-actions">
                        <button type="submit" class="btn btn-primary">申告内容を訂正して保存</button>
                    </div>
                </fieldset>
            </form>
            @endif

            <h3 style="margin-top:16px;">その他の申告内容（実データ反映済み・各リンク先で確認・修正）</h3>
            @if (!empty($nenTyo['disability_certificate_file_path']))
            <p><a href="{{ route('admin.work.year_end_adjustments.personal_info.certificate_file', ['applicationId' => $applicationId, 'type' => 'disability']) }}" target="_blank" rel="noopener" class="btn btn-outline">本人の障害者手帳を開く{{ !empty($nenTyo['disability_certificate_original_name']) ? '（'.$nenTyo['disability_certificate_original_name'].'）' : '' }}</a></p>
            @endif
            @php
            $statusIcon = fn(string $key) => '<span class="year-end-changed-badge ' . ($application[$key] === 'あり' ? 'is-changed">●変更あり' : 'is-unchanged">変更なし') . '</span>';
            @endphp
            <dl class="year-end-fields">
                <dt>本人状況（障害者・ひとり親・寡婦・勤労学生）</dt>
                <dd>{!! $statusIcon('personal_info_changed') !!}　<a href="#nen-tyo-summary">計算結果サマリーで確認・修正</a></dd>
                <dt>扶養親族</dt>
                <dd>{!! $statusIcon('dependents_changed') !!}　<a href="#fuyo-section">扶養情報で確認・訂正</a></dd>
                <dt>配偶者</dt>
                <dd>
                    {!! $statusIcon('spouse_changed') !!}　<a href="#fuyo-section">扶養情報で確認・訂正</a>
                    （配偶者控除等申告書の有無：{{ $nenTyo['haigu_umu'] ?? '---' }} / 配偶者の所得（換算後）：{{ $nenTyo['haigu_shotoku'] ?? '---' }}{{ $spouseComputedIncomePreview !== null ? '　参考：換算所得 ' . number_format($spouseComputedIncomePreview) : '' }}）
                </dd>
                <dt>保険料控除</dt>
                <dd>{!! $statusIcon('insurance_deduction_changed') !!}　<a href="#hoken-section">保険料控除情報で確認・修正</a></dd>
                <dt>住宅ローン控除</dt>
                <dd>{!! $statusIcon('housing_loan_changed') !!}　<a href="#housing-loan-section">住宅ローン控除で確認・修正</a></dd>
                <dt>前職情報</dt>
                <dd>
                    {!! $statusIcon('previous_job_withholding_changed') !!}　<a href="#previous-job-section">前職情報で確認・修正</a>
                    @if ($application['previous_job_already_submitted'] === 'あり')
                    （入社時に提出済みと申告。詳細は未入力のため入社時の書類を確認してください）
                    @endif
                </dd>
            </dl>

            @if ($application['status'] === 'returned' && $application['return_note'] !== '')
            <p><strong>差戻し理由：</strong>{{ $application['return_note'] }}</p>
            @endif

            @if ($application['status'] === 'confirmed')
            <form method="post" action="{{ route('admin.work.year_end_adjustments.unconfirm', ['applicationId' => $applicationId]) }}" onsubmit="return confirm('内容確認を解除して、申告内容を編集可能に戻します。よろしいですか？');">
                @csrf
                <button class="btn" type="submit">内容確認を解除</button>
            </form>
            @endif
            @if ($application['status'] === 'submitted')
            <div class="actions">
                <form method="post" action="{{ route('admin.work.year_end_adjustments.confirm', ['applicationId' => $applicationId]) }}" style="display:inline-block" onsubmit="return confirm('確認済みにします。よろしいですか？');">
                    @csrf
                    <button class="btn btn-primary_year" type="submit">内容を確認済みにする</button>
                </form>
            </div>
            <form method="post" action="{{ route('admin.work.year_end_adjustments.return', ['applicationId' => $applicationId]) }}" onsubmit="return confirm('差し戻します。よろしいですか？');" style="margin-top:8px;">
                @csrf
                <label>差戻し理由</label>
                <textarea name="return_note" maxlength="2000" rows="2" style="width:100%;" required></textarea>
                <button class="btn" type="submit">差し戻す</button>
            </form>
            @endif

            @if ($application['status'] === 'confirmed' && $application['personal_info_changed'] === 'あり')
            @if ($application['needs_reflect'] ?? false)
            <div class="actions">
                <form method="post" action="{{ route('admin.work.year_end_adjustments.reflect', ['applicationId' => $applicationId]) }}" onsubmit="return confirm('スタッフマスタ（氏名・生年月日・住所）へ反映します。扶養・配偶者・保険料控除・住宅ローン・前職・本人状況は既に実データへ反映済みです。よろしいですか？');">
                    @csrf
                    <button class="btn btn-primary" type="submit">実データへ反映</button>
                </form>
            </div>
            @else
            <p>反映済み（{{ $application['reflected_at'] }}）</p>
            @endif
            @endif
        </section>
        @endif

        @php
        $isNenTyoLocked = isset($nenTyo['edit_lock']) && in_array((string) $nenTyo['edit_lock'], ['1', 'true', 'True'], true);
        $hasNenTyoNo = ($nenTyo['nen_tyo_no'] ?? '') !== '';
        @endphp
        <section class="panel" id="nen-tyo-summary">
            <div class="actions">
                <h2 class="section-title">計算結果サマリー</h2>
                <span class="year-end-status {{ $isNenTyoLocked ? 'year-end-status-finalized' : 'year-end-status-draft' }}" id="nen-tyo-lock-status">{{ $isNenTyoLocked ? '確定済' : '未確定' }}</span>
                <button class="btn" type="button" id="nen-tyo-edit-toggle-btn" @disabled($isNenTyoLocked || !$hasNenTyoNo)>編集</button>
                <button class="btn edit-only" type="button" id="nen-tyo-edit-cancel-btn">取消</button>
                <button class="btn btn-primary" type="button" id="nen-tyo-lock-toggle-btn" data-locked="{{ $isNenTyoLocked ? '1' : '0' }}" @disabled(!$hasNenTyoNo || (!$isNenTyoLocked && $application['status'] !=='confirmed' ))>{{ $isNenTyoLocked ? '計算の確定を解除' : '計算を確定する' }}</button>
                <form method="post" action="{{ route('admin.work.year_end_adjustments.calculate', ['applicationId' => $applicationId]) }}" onsubmit="return confirm('{{ $targetYear >= 2026 ? '保険明細から控除額を集計し、年末調整を再計算して保存します。よろしいですか？' : 'この対象者を再計算します。よろしいですか？' }}');">
                    @csrf
                    <button type="submit" class="btn" @disabled($isNenTyoLocked)>再計算</button>
                </form>
            </div>
            @php
            // グループごとの幅（12分割グリッドの何マス分か）。項目数や値の長さに応じてここで
            // 個別に調整する（画面幅が変わっても行の列位置が揃うよう、px直接指定ではなく
            // grid-column: span Nにしている）。
            $summaryBlockSpans = [
            '本人関係' => 3,
            '給与・税額' => 4,
            '社保・控除' => 5,
            '配偶者関係' => 3,
            '扶養関係' => 3,
            '前職情報' => 3,
            '住宅・定額減税' => 3,
            ];
            @endphp
            <div class="year-end-summary-blocks">
                @foreach ($nenTyoSummaryGroups as $groupLabel => $items)
                <div class="year-end-summary-block" style="grid-column: span {{ $summaryBlockSpans[$groupLabel] ?? 3 }};">
                    <h3>{{ $groupLabel }}</h3>
                    <dl class="year-end-fields">
                        @foreach ($items as $key => $label)
                        <dt>{{ $label }}</dt>
                        @if ($key === 'tax_amount')
                        @php
                        $taxAmountValue = (string) ($nenTyo[$key] ?? '');
                        @endphp
                        <dd>
                            <span class="view-only">{{ $taxAmountValue !== '' ? $taxAmountValue : '未設定' }}</span>
                            <select class="year-end-summary-edit-input edit-only" data-key="{{ $key }}" required>
                                @if (!in_array($taxAmountValue, ['甲欄', '乙欄'], true))
                                <option value="{{ $taxAmountValue }}" selected disabled>{{ $taxAmountValue !== '' ? $taxAmountValue . '（設定を確認してください）' : '未設定（選択してください）' }}</option>
                                @endif
                                <option value="甲欄" @selected($taxAmountValue === '甲欄')>甲欄</option>
                                <option value="乙欄" @selected($taxAmountValue === '乙欄')>乙欄</option>
                            </select>
                        </dd>
                        @elseif (in_array($key, ['minor', 'foreigner', 'death_retire', 'disaster', 'hon_shougai_toku', 'hon_shougai_ta', 'ippan_kafu', 'toku_kafu', 'hitori_oya', 'kafu', 'student', 'halfway', 'futu_tyoushu', 'fuyo_deduction_report', 'nen_tyo_false', 'haigu_umu', 'haigu_kou_umu'], true))
                        @php
                        $flagValue = (string) ($nenTyo[$key] ?? '');
                        $flagIsSet = in_array($flagValue, ['0', '1'], true);
                        @endphp
                        <dd>
                            <span class="view-only">{{ $flagIsSet ? ($flagValue === '1' ? 'あり' : 'なし') : ($flagValue !== '' ? $flagValue . '（設定を確認してください）' : '未設定') }}</span>
                            <label class="edit-only">
                                <input class="year-end-summary-edit-input" type="checkbox" data-key="{{ $key }}" data-unset="{{ $flagIsSet ? '0' : '1' }}" @checked($flagValue === '1') aria-label="{{ $label }}">
                                {{ $flagIsSet ? '該当する' : '該当する（未設定）' }}
                            </label>
                        </dd>
                        @elseif (in_array($key, ['kiso_bunrui', 'haigu_bunrui'], true))
                        @php
                        $bunruiValue = (string) ($nenTyo[$key] ?? '');
                        $symbolKey = $key === 'haigu_bunrui' ? 'haiguBunruiSymbol' : 'kisoBunruiSymbol';
                        // 所得の細かい表（kisoBracketOptions）をそのまま選択肢にする。値は旧Access側と
                        // 同じ細かい所得区分のラベル（例:「655万円超900万円以下」）そのものを保存する。
                        // 選択肢の見た目には記号（A/B/C・①②③）・金額も一緒に出す。
                        $bunruiOptionsForSelect = [];
                        $bunruiMatchedExisting = false;
                        foreach (($kisoBracketOptions ?? []) as $bracket) {
                        $isSelected = !$bunruiMatchedExisting && $bunruiValue !== '' && $bunruiValue === $bracket['label'];
                        if ($isSelected) { $bunruiMatchedExisting = true; }
                        $bunruiOptionsForSelect[] = [
                        'value' => $bracket['label'],
                        'text' => $bracket['label'] . '　' . $bracket[$symbolKey] . '　' . number_format($bracket['amount']) . '円',
                        'selected' => $isSelected,
                        ];
                        }
                        // 保存値が上の選択肢のどれにも一致しない場合（未計算・旧データ等）に
                        // 選択肢を開いた瞬間に空欄扱いで保存されてしまわないよう、現在値をそのまま
                        // 選択肢の先頭に足して選択させておく。
                        if ($bunruiValue !== '' && !$bunruiMatchedExisting) {
                        array_unshift($bunruiOptionsForSelect, ['value' => $bunruiValue, 'text' => $bunruiValue . '（保存されている値）', 'selected' => true]);
                        }
                        array_unshift($bunruiOptionsForSelect, ['value' => '', 'text' => '（空欄）', 'selected' => $bunruiValue === '']);
                        @endphp
                        <dd>
                            <span class="view-only">{{ $bunruiValue !== '' ? $bunruiValue : '---' }}</span>
                            <select class="year-end-summary-edit-input edit-only" data-key="{{ $key }}">
                                @foreach ($bunruiOptionsForSelect as $opt)
                                <option value="{{ $opt['value'] }}" @selected($opt['selected'])>{{ $opt['text'] }}</option>
                                @endforeach
                            </select>
                        </dd>
                        @else
                        <dd>
                            <span class="view-only">{{ ($nenTyo[$key] ?? '') !== '' ? $nenTyo[$key] : '---' }}</span>
                            <input class="year-end-summary-edit-input edit-only" type="text" value="{{ $nenTyo[$key] ?? '' }}" data-key="{{ $key }}">
                        </dd>
                        @endif
                        @endforeach
                    </dl>
                </div>
                @endforeach
            </div>
        </section>
        <section class="panel" id="fuyo-section">
            <h2 class="section-title">扶養情報</h2>
            <fieldset class="year-end-content-fields" @disabled($contentLocked)>
                <div class="year-end-insurance-list">
                    @forelse ($fuyoRows as $row)
                    @php
                    $fuyoNo = (int) ($row['fuyo_no'] ?? 0);
                    $fuyoBirthdayInput = str_replace('/', '-', substr((string) ($row['fuyo_birthday'] ?? ''), 0, 10));
                    $fuyoIncomeInput = str_replace(',', '', (string) ($row['fuyo_shunyu'] ?? ''));
                    @endphp
                    <article class="year-end-insurance-item">
                        <form method="post" action="{{ route('admin.work.year_end_adjustments.fuyo.update', ['applicationId' => $applicationId, 'fuyoNo' => $fuyoNo]) }}" enctype="multipart/form-data" class="year-end-hoken-form" onsubmit="this.elements.fuyo_shunyu.value = this.elements.fuyo_shunyu.value.replace(/,/g, '');">
                            @csrf
                            <div class="year-end-insurance-head">
                                <div>
                                    <div class="year-end-insurance-title">{{ $row['fuyo_name'] ?? '氏名未登録' }}（{{ $row['fuyo_relationship'] ?? '続柄未登録' }}）</div>
                                    <div class="year-end-insurance-meta">No.{{ $fuyoNo }} / 登録日 {{ $row['registration_date'] ?? '---' }}</div>
                                </div>
                            </div>

                            <div class="year-end-hoken-edit-grid">
                                <label class="year-end-hoken-field">
                                    氏名
                                    <input type="text" name="fuyo_name" value="{{ $row['fuyo_name'] ?? '' }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field">
                                    フリガナ
                                    <input type="text" name="fuyo_name_furi" value="{{ $row['fuyo_name_furi'] ?? '' }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field">
                                    続柄
                                    <input type="text" name="fuyo_relationship" value="{{ $row['fuyo_relationship'] ?? '' }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field">
                                    生年月日
                                    <div class="year-end-birthday-value">
                                        <input type="date" name="fuyo_birthday" value="{{ $fuyoBirthdayInput }}">
                                        @if ($fuyoBirthdayInput !== '')
                                        <span title="{{ $targetYear }}年12月31日時点">{{ app(\App\Services\Admin\V2\YearEndAdjustment\YearEndCalculationService::class)->ageAtYearEnd($fuyoBirthdayInput, $targetYear) }}歳</span>
                                        @endif
                                    </div>
                                </label>
                                <label class="year-end-hoken-field">
                                    性別
                                    <select name="fuyo_sex">
                                        <option value="" @selected(($row['fuyo_sex'] ?? '' )==='' )>選択</option>
                                        <option value="男" @selected(($row['fuyo_sex'] ?? '' )==='男' )>男</option>
                                        <option value="女" @selected(($row['fuyo_sex'] ?? '' )==='女' )>女</option>
                                    </select>
                                </label>
                                <label class="year-end-hoken-field">
                                    同居／別居
                                    <select name="kyojyu">
                                        <option value="" @selected(($row['kyojyu'] ?? '' )==='' )>選択</option>
                                        <option value="同居" @selected(($row['kyojyu'] ?? '' )==='同居' )>同居</option>
                                        <option value="別居" @selected(($row['kyojyu'] ?? '' )==='別居' )>別居</option>
                                    </select>
                                </label>
                                <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                    年間収入見込み
                                    <input type="text" inputmode="decimal" name="fuyo_shunyu" value="{{ $fuyoIncomeInput !== '' && is_numeric($fuyoIncomeInput) ? number_format((float) $fuyoIncomeInput, 0) : $fuyoIncomeInput }}">
                                    @if ($spouseFuyoRow !== null && (int) $spouseFuyoRow['fuyo_no'] === $fuyoNo)
                                    <span>給与所得換算（参考）：{{ $spouseComputedIncomePreview !== null ? number_format($spouseComputedIncomePreview) . '円' : '未設定' }}</span>
                                    <span>年調保存済みの配偶者所得：{{ isset($nenTyo['haigu_shotoku']) && $nenTyo['haigu_shotoku'] !== '' ? number_format((float) $nenTyo['haigu_shotoku']) . '円' : '未設定' }}</span>
                                    @endif
                                </label>
                                <label class="year-end-hoken-field year-end-hoken-field-wide">
                                    住所
                                    <input type="text" name="fuyo_address" value="{{ $row['fuyo_address'] ?? '' }}" maxlength="255">
                                </label>
                                <label class="year-end-hoken-field">
                                    障害者手帳の種類
                                    <input type="text" name="failure_notebook" value="{{ $row['failure_notebook'] ?? '' }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field">
                                    障害の程度
                                    <input type="text" name="failure_judgment" value="{{ $row['failure_judgment'] ?? '' }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field" style="flex-direction:row;align-items:center;gap:6px;">
                                    <input type="checkbox" name="deduction_target" value="1" @checked(((int) ($row['deduction_target'] ?? 0))===1)>
                                    控除の対象にする
                                </label>
                                <label class="year-end-hoken-field" style="flex-direction:row;align-items:center;gap:6px;">
                                    <input type="checkbox" name="widow" value="1" @checked(((int) ($row['widow'] ?? 0))===1)>
                                    寡婦・ひとり親に該当
                                </label>
                            </div>

                            <div class="year-end-insurance-proof">
                                @if (!empty($row['failure_certificate_file_path']))
                                <a href="{{ route('admin.work.year_end_adjustments.fuyo.certificate_file', ['applicationId' => $applicationId, 'fuyoNo' => $fuyoNo]) }}" target="_blank" rel="noopener" class="btn btn-outline">障害者手帳を開く{{ !empty($row['failure_certificate_original_name']) ? '（'.$row['failure_certificate_original_name'].'）' : '' }}</a>
                                @else
                                <span class="year-end-proof-missing">障害者手帳の写し未添付</span>
                                @endif
                            </div>

                            <label class="year-end-hoken-field">
                                障害者手帳の写し添付（差し替える場合のみ選択）
                                <input type="file" name="certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                            </label>

                            <div class="year-end-hoken-actions">
                                <button type="submit" class="btn btn-primary">保存</button>
                            </div>
                        </form>
                    </article>
                    @empty
                    <div class="empty">扶養情報がありません。</div>
                    @endforelse
                </div>
            </fieldset>
        </section>

        <section class="panel" id="hoken-section">
            <h2 class="section-title">保険料控除情報</h2>
            <fieldset class="year-end-content-fields" @disabled($contentLocked)>
                <div class="year-end-insurance-list">
                    @forelse ($hokenRows as $row)
                    @php
                    $insuranceNumber = $loop->iteration;
                    $company = $row['insurance_company'] ?? '';
                    $type = $row['insurance_type'] ?? '';
                    $category = $row['category'] ?? '';
                    $amount = $row['declared_amount'] ?? '';
                    $period = $row['insurance_period'] ?? '';
                    $contractor = $row['policy_holder_name'] ?? '';
                    $recipient = $row['beneficiary_name'] ?? '';
                    $recipientRelation = $row['beneficiary_relationship'] ?? '';
                    $system = $row['applied_system'] ?? '';
                    $pensionStart = $row['pension_payment_start_date'] ?? '';
                    $pensionInput = $pensionStart !== '' ? str_replace('/', '-', substr($pensionStart, 0, 10)) : '';
                    $note = $row['year_end_insurance_note'] ?? '';
                    $proofPath = $row['certificate_file_path'] ?? '';
                    $proofName = $row['certificate_original_name'] ?? '';
                    $proofUrl = '';
                    if ($proofPath !== '') {
                    $proofUrl = preg_match('/^https?:\/\//', $proofPath) === 1 ? $proofPath : asset(ltrim($proofPath, '/'));
                    }
                    @endphp
                    <article class="year-end-insurance-item">
                        <form method="post" action="{{ route('admin.work.year_end_adjustments.hoken.update', ['applicationId' => $applicationId, 'hokenNo' => $row['hoken_no'] ?? 0]) }}" enctype="multipart/form-data" class="year-end-hoken-form" onsubmit="this.elements.declared_amount.value = this.elements.declared_amount.value.replace(/,/g, '');">
                            @csrf
                            <div class="year-end-insurance-head">
                                <div>
                                    <div class="year-end-insurance-title">保険{{ $insuranceNumber }}　{{ $company !== '' ? $company : '保険会社未入力' }}</div>
                                    <div class="year-end-insurance-meta">
                                        No.{{ $row['hoken_no'] ?? '---' }} / {{ $row['insurance_year'] ?? $targetYear }} / {{ $type !== '' ? $type : '種類未入力' }} / {{ ((int) ($row['checked_flag'] ?? 0)) === 1 ? '確認済' : '未確認' }}
                                    </div>
                                </div>
                                <div class="year-end-insurance-amount">{{ $amount !== '' ? $amount : '---' }}</div>
                            </div>

                            <div class="year-end-hoken-edit-grid">
                                <label class="year-end-hoken-field">
                                    保険会社
                                    <input type="text" name="insurance_company" value="{{ $company }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field">
                                    保険種類
                                    <input type="text" name="insurance_type" value="{{ $type }}" maxlength="50">
                                </label>
                                <label class="year-end-hoken-field">
                                    区分
                                    <select name="category">
                                        <option value="">選択</option>
                                        @foreach (['一般保険', '介護保険', '社会保険', '地震保険', '年金保険', '小規模企業共済（機構）', '企業型年金（DC）', '個人型年金（iDeCo）'] as $categoryOption)
                                        <option value="{{ $categoryOption }}" {{ $category === $categoryOption ? 'selected' : '' }}>{{ $categoryOption }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="year-end-hoken-field">
                                    適用制度
                                    <select name="applied_system">
                                        <option value="">選択</option>
                                        @foreach (['新制度', '旧制度'] as $systemOption)
                                        <option value="{{ $systemOption }}" {{ $system === $systemOption ? 'selected' : '' }}>{{ $systemOption }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                    申告額
                                    <input type="text" inputmode="decimal" name="declared_amount" value="{{ $amount !== '' && is_numeric(str_replace(',', '', (string) $amount)) ? number_format((float) str_replace(',', '', (string) $amount), 0) : $amount }}">
                                </label>
                                <label class="year-end-hoken-field">
                                    保険期間
                                    <input type="text" name="insurance_period" value="{{ $period }}" maxlength="10">
                                </label>
                                <label class="year-end-hoken-field">
                                    契約者
                                    <input type="text" name="policy_holder_name" value="{{ $contractor }}" maxlength="20">
                                </label>
                                <label class="year-end-hoken-field">
                                    受取人
                                    <input type="text" name="beneficiary_name" value="{{ $recipient }}" maxlength="20">
                                </label>
                                <label class="year-end-hoken-field">
                                    受取人続柄
                                    <input type="text" name="beneficiary_relationship" value="{{ $recipientRelation }}" maxlength="10">
                                </label>
                                <label class="year-end-hoken-field">
                                    年金支払開始日
                                    <input type="date" name="pension_payment_start_date" value="{{ $pensionInput }}">
                                </label>
                                <label class="year-end-hoken-field year-end-hoken-field-wide">
                                    備考
                                    <textarea name="year_end_insurance_note" rows="2">{{ $note }}</textarea>
                                </label>
                            </div>

                            <div class="year-end-insurance-proof">
                                @if ($proofUrl !== '')
                                <a href="{{ route('admin.work.year_end_adjustments.hoken.certificate_preview', ['applicationId' => $applicationId, 'hokenNo' => $row['hoken_no'] ?? 0, 'insurance_number' => $insuranceNumber]) }}" target="_blank" rel="noopener" class="btn btn-outline">保険{{ $insuranceNumber }} 証明書を開く{{ $proofName !== '' ? ' ('.$proofName.')' : '' }}</a>
                                @else
                                <span class="year-end-proof-missing">証明書未添付</span>
                                @endif
                            </div>

                            <label class="year-end-hoken-field">
                                証明書添付
                                <input type="file" name="certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                            </label>

                            <div class="year-end-hoken-actions">
                                <button type="submit" class="btn btn-primary">保存</button>
                                <button type="submit" form="year-end-hoken-delete-{{ $row['hoken_no'] ?? 0 }}" class="btn year-end-hoken-delete-btn">削除</button>
                            </div>
                        </form>
                        <form method="post" id="year-end-hoken-delete-{{ $row['hoken_no'] ?? 0 }}" action="{{ route('admin.work.year_end_adjustments.hoken.delete', ['applicationId' => $applicationId, 'hokenNo' => $row['hoken_no'] ?? 0]) }}" class="year-end-hoken-delete-form" onsubmit="return confirm('この保険情報を削除します。よろしいですか？');">
                            @csrf
                        </form>
                    </article>
                    @empty
                    <div class="empty">保険料控除情報がありません。</div>
                    @endforelse
                </div>

                <details class="year-end-hoken-add" @if($contentLocked) hidden @endif>
                    <summary class="btn btn-outline">保険情報を追加</summary>
                    <label class="year-end-hoken-field year-end-hoken-field-wide">
                        電子的控除証明書（XML）から自動入力
                        <input type="file" id="admin-hoken-xml-input" accept=".xml,text/xml,application/xml">
                    </label>
                    <p class="year-end-note" id="admin-hoken-xml-status"></p>
                    <p class="year-end-note">保険会社等から届いた証明書がXML形式の場合、ここに選択すると内容を読み取ります（証明書が本人ではなく事務所へ直接届いた場合用）。契約が1件なら下のフォームに自動入力するので内容を確認して「追加」を押してください。複数契約が入っている場合は、確認を挟まずまとめて全件登録します。</p>
                    <form method="post" action="{{ route('admin.work.year_end_adjustments.hoken.create', ['applicationId' => $applicationId]) }}" enctype="multipart/form-data" class="year-end-hoken-form" id="admin-hoken-add-form" onsubmit="this.elements.declared_amount.value = this.elements.declared_amount.value.replace(/,/g, '');">
                        @csrf
                        <div class="year-end-hoken-edit-grid">
                            <label class="year-end-hoken-field">
                                保険会社
                                <input type="text" name="insurance_company" maxlength="50">
                            </label>
                            <label class="year-end-hoken-field">
                                保険種類
                                <input type="text" name="insurance_type" maxlength="50">
                            </label>
                            <label class="year-end-hoken-field">
                                区分
                                <select name="category">
                                    <option value="">選択</option>
                                    @foreach (['一般保険', '介護保険', '社会保険', '地震保険', '年金保険', '小規模企業共済（機構）', '企業型年金（DC）', '個人型年金（iDeCo）'] as $categoryOption)
                                    <option value="{{ $categoryOption }}">{{ $categoryOption }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="year-end-hoken-field">
                                適用制度
                                <select name="applied_system">
                                    <option value="">選択</option>
                                    @foreach (['新制度', '旧制度'] as $systemOption)
                                    <option value="{{ $systemOption }}">{{ $systemOption }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                申告額
                                <input type="text" inputmode="decimal" name="declared_amount">
                            </label>
                            <label class="year-end-hoken-field">
                                保険期間
                                <input type="text" name="insurance_period" maxlength="10">
                            </label>
                            <label class="year-end-hoken-field">
                                契約者
                                <input type="text" name="policy_holder_name" maxlength="20">
                            </label>
                            <label class="year-end-hoken-field">
                                受取人
                                <input type="text" name="beneficiary_name" maxlength="20">
                            </label>
                            <label class="year-end-hoken-field">
                                受取人続柄
                                <input type="text" name="beneficiary_relationship" maxlength="10">
                            </label>
                            <label class="year-end-hoken-field">
                                年金支払開始日
                                <input type="date" name="pension_payment_start_date">
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-wide">
                                備考
                                <textarea name="year_end_insurance_note" rows="2"></textarea>
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-wide">
                                証明書添付
                                <input type="file" name="certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                            </label>
                        </div>
                        <div class="year-end-hoken-actions">
                            <button type="submit" class="btn btn-primary">追加</button>
                        </div>
                    </form>
                </details>
            </fieldset>
        </section>

        @php
        // 保存済みの入力・添付があれば必ず開く。金額の初期値0だけは未入力として扱う。
        $hasSectionValues = static fn(array $keys): bool => collect($keys)->contains(function ($key) use ($nenTyo) {
        $value = trim((string) ($nenTyo[$key] ?? ''));
        return $value !== '' && (!is_numeric($value) || (float) $value != 0);
        });
        $hasHousingLoan = $hasSectionValues(['jyu_kari_kou', 'jyu_kojyo_kubun', 'toku_kubun', 'koujyo_kubun_no', 'housing_loan_certificate_file_path', 'housing_loan_certificate_original_name']) || (int) ($nenTyo['housing_loan_changed'] ?? 0) === 1;
        $hasPreviousJob = $hasSectionValues(['zen_syamei', 'zen_add', 'zen_tai_date', 'zen_shotoku', 'zen_syaho_kou', 'zen_kyuyo_tax', 'zen_bonus_tax', 'previous_job_certificate_file_path', 'previous_job_certificate_original_name']) || (int) ($nenTyo['previous_job_withholding_changed'] ?? 0) === 1 || (int) ($nenTyo['previous_job_already_submitted'] ?? 0) === 1;
        @endphp
        <section class="panel" id="housing-loan-section">
            <h2 class="section-title">住宅ローン控除</h2>
            <fieldset class="year-end-content-fields" @disabled($contentLocked)>
                @if($contentLocked && !$hasHousingLoan)
                <p class="year-end-note">登録なし</p>
                @endif
                <details @if($hasHousingLoan) open @endif @if($contentLocked && !$hasHousingLoan) hidden @endif>
                    <summary class="btn btn-outline">{{ $hasHousingLoan ? '住宅ローン控除の登録内容' : '住宅ローン控除を追加' }}</summary>
                    <form method="post" action="{{ route('admin.work.year_end_adjustments.housing_loan.update', ['applicationId' => $applicationId]) }}" enctype="multipart/form-data" class="year-end-hoken-form">
                        @csrf
                        <div class="year-end-hoken-edit-grid">
                            <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                控除額
                                <input type="number" name="housing_loan_declared_amount" value="{{ str_replace(',', '', (string) ($nenTyo['jyu_kari_kou'] ?? '')) }}" step="1">
                            </label>
                            <label class="year-end-hoken-field">
                                住宅控除区分
                                <input type="text" name="jyu_kojyo_kubun" value="{{ $nenTyo['jyu_kojyo_kubun'] ?? '' }}" maxlength="50">
                            </label>
                            <label class="year-end-hoken-field">
                                特定取得区分
                                <input type="text" name="toku_kubun" value="{{ $nenTyo['toku_kubun'] ?? '' }}" maxlength="50">
                            </label>
                            <label class="year-end-hoken-field">
                                控除区分番号
                                <input type="text" name="koujyo_kubun_no" value="{{ $nenTyo['koujyo_kubun_no'] ?? '' }}" maxlength="50">
                            </label>
                        </div>

                        <div class="year-end-insurance-proof">
                            @if (!empty($nenTyo['housing_loan_certificate_file_path']))
                            <a href="{{ route('admin.work.year_end_adjustments.housing_loan.certificate_file', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">証明書を開く{{ !empty($nenTyo['housing_loan_certificate_original_name']) ? '（'.$nenTyo['housing_loan_certificate_original_name'].'）' : '' }}</a>
                            @else
                            <span class="year-end-proof-missing">証明書未添付</span>
                            @endif
                        </div>

                        <label class="year-end-hoken-field">
                            証明書添付（差し替える場合のみ選択）
                            <input type="file" name="certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                        </label>

                        <div class="year-end-hoken-actions">
                            <button type="submit" class="btn btn-primary">保存</button>
                        </div>
                    </form>
                </details>
            </fieldset>
        </section>

        <section class="panel" id="previous-job-section">
            <h2 class="section-title">前職情報</h2>
            <fieldset class="year-end-content-fields" @disabled($contentLocked)>
                @if($contentLocked && !$hasPreviousJob)
                <p class="year-end-note">登録なし</p>
                @endif
                <details @if($hasPreviousJob) open @endif @if($contentLocked && !$hasPreviousJob) hidden @endif>
                    <summary class="btn btn-outline">{{ $hasPreviousJob ? '前職の登録内容' : '前職情報を追加' }}</summary>
                    @if ((int) ($nenTyo['previous_job_already_submitted'] ?? 0) === 1)
                    <p class="year-end-note">源泉徴収票は入社時に提出済みと申告されています。保管書類も確認してください。</p>
                    @endif
                    <form method="post" action="{{ route('admin.work.year_end_adjustments.previous_job.update', ['applicationId' => $applicationId]) }}" enctype="multipart/form-data" class="year-end-hoken-form" onsubmit="['zen_shotoku', 'zen_syaho_kou', 'zen_kyuyo_tax', 'zen_bonus_tax'].forEach(name => { this.elements[name].value = this.elements[name].value.replace(/,/g, ''); });">
                        @csrf
                        <div class="year-end-hoken-edit-grid">
                            <label class="year-end-hoken-field">
                                前職の会社名
                                <input type="text" name="zen_syamei" value="{{ $nenTyo['zen_syamei'] ?? '' }}" maxlength="60">
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-wide">
                                前職の所在地
                                <input type="text" name="zen_add" value="{{ $nenTyo['zen_add'] ?? '' }}" maxlength="120">
                            </label>
                            <label class="year-end-hoken-field">
                                退職日
                                <input type="date" name="zen_tai_date" value="{{ str_replace('/', '-', substr((string) ($nenTyo['zen_tai_date'] ?? ''), 0, 10)) }}">
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                前職の給与収入額
                                <input type="text" inputmode="decimal" name="zen_shotoku" value="{{ isset($nenTyo['zen_shotoku']) && is_numeric(str_replace(',', '', (string) $nenTyo['zen_shotoku'])) ? number_format((float) str_replace(',', '', (string) $nenTyo['zen_shotoku']), 0) : ($nenTyo['zen_shotoku'] ?? '') }}">
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                前職の社会保険料等
                                <input type="text" inputmode="decimal" name="zen_syaho_kou" value="{{ isset($nenTyo['zen_syaho_kou']) && is_numeric(str_replace(',', '', (string) $nenTyo['zen_syaho_kou'])) ? number_format((float) str_replace(',', '', (string) $nenTyo['zen_syaho_kou']), 0) : ($nenTyo['zen_syaho_kou'] ?? '') }}">
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                前職の源泉徴収税額
                                <input type="text" inputmode="decimal" name="zen_kyuyo_tax" value="{{ isset($nenTyo['zen_kyuyo_tax']) && is_numeric(str_replace(',', '', (string) $nenTyo['zen_kyuyo_tax'])) ? number_format((float) str_replace(',', '', (string) $nenTyo['zen_kyuyo_tax']), 0) : ($nenTyo['zen_kyuyo_tax'] ?? '') }}">
                            </label>
                            <label class="year-end-hoken-field year-end-hoken-field-narrow">
                                前職の賞与分源泉徴収税額
                                <input type="text" inputmode="decimal" name="zen_bonus_tax" value="{{ isset($nenTyo['zen_bonus_tax']) && is_numeric(str_replace(',', '', (string) $nenTyo['zen_bonus_tax'])) ? number_format((float) str_replace(',', '', (string) $nenTyo['zen_bonus_tax']), 0) : ($nenTyo['zen_bonus_tax'] ?? '') }}">
                            </label>
                        </div>

                        <div class="year-end-insurance-proof">
                            @if (!empty($nenTyo['previous_job_certificate_file_path']))
                            <a href="{{ route('admin.work.year_end_adjustments.previous_job.certificate_file', ['applicationId' => $applicationId]) }}" target="_blank" rel="noopener" class="btn btn-outline">証明書を開く{{ !empty($nenTyo['previous_job_certificate_original_name']) ? '（'.$nenTyo['previous_job_certificate_original_name'].'）' : '' }}</a>
                            @else
                            <span class="year-end-proof-missing">証明書未添付</span>
                            @endif
                        </div>

                        <label class="year-end-hoken-field">
                            証明書添付（差し替える場合のみ選択）
                            <input type="file" name="certificate_file" accept=".pdf,.jpg,.jpeg,.png">
                        </label>

                        <div class="year-end-hoken-actions">
                            <button type="submit" class="btn btn-primary">保存</button>
                        </div>
                    </form>
                </details>
            </fieldset>
        </section>
    </div>

    <script>
        (function() {
            var editBtn = document.getElementById('nen-tyo-edit-toggle-btn');
            var cancelBtn = document.getElementById('nen-tyo-edit-cancel-btn');
            var root = document.getElementById('nen-tyo-summary');
            if (!editBtn || !root) return;

            var saveUrl = @json(route('admin.work.year_end_adjustments.nen_tyo.update', ['applicationId' => $applicationId]));
            var csrf = @json(csrf_token());

            root.querySelectorAll('input[type="checkbox"][data-key]').forEach(function(input) {
                input.addEventListener('change', function() {
                    input.dataset.edited = '1';
                });
            });

            if (cancelBtn) {
                cancelBtn.addEventListener('click', function() {
                    // 入力欄の値を保存せずに表示モードへ戻す。値そのものはページ再読み込みで
                    // 元の保存値に戻すのが一番確実（入力途中の値をDOM上で個別に巻き戻さない）。
                    location.reload();
                });
            }

            editBtn.addEventListener('click', function() {
                if (!root.classList.contains('is-editing')) {
                    root.classList.add('is-editing');
                    editBtn.textContent = '保存';
                    return;
                }

                editBtn.disabled = true;
                var values = {};
                root.querySelectorAll('.year-end-summary-edit-input[data-key]').forEach(function(input) {
                    var key = (input.getAttribute('data-key') || '').trim();
                    if (!key) return;
                    if (input.type === 'checkbox') {
                        if (input.dataset.unset === '1' && input.dataset.edited !== '1') return;
                        values[key] = input.checked ? '1' : '0';
                    } else {
                        values[key] = input.value;
                    }
                });

                fetch(saveUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            values: values
                        })
                    })
                    .then(function(res) {
                        return res.json();
                    })
                    .then(function(json) {
                        if (!json || json.ok !== true) {
                            throw new Error(json && json.message ? json.message : 'save failed');
                        }
                        root.classList.remove('is-editing');
                        editBtn.textContent = '編集';
                        location.reload();
                    })
                    .catch(function(err) {
                        alert(err && err.message ? err.message : '保存に失敗しました。');
                    })
                    .finally(function() {
                        editBtn.disabled = false;
                    });
            });
        })();

        (function() {
            var lockBtn = document.getElementById('nen-tyo-lock-toggle-btn');
            if (!lockBtn) return;

            var toggleUrl = @json(route('admin.work.year_end_adjustments.nen_tyo.lock_toggle', ['applicationId' => $applicationId]));
            var csrf = @json(csrf_token());

            lockBtn.addEventListener('click', function() {
                var confirmMessage = lockBtn.getAttribute('data-locked') === '1' ?
                    '計算の確定を解除します。内容確認済みの状態は残ります。よろしいですか？' :
                    '確定します。確定後はこのレコードを編集できなくなります。よろしいですか？';
                if (!confirm(confirmMessage)) return;

                lockBtn.disabled = true;
                fetch(toggleUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json'
                        },
                        body: '{}'
                    })
                    .then(function(res) {
                        return res.json();
                    })
                    .then(function(json) {
                        if (!json || json.ok !== true) {
                            throw new Error(json && json.message ? json.message : 'failed');
                        }
                        location.reload();
                    })
                    .catch(function(err) {
                        alert(err && err.message ? err.message : '処理に失敗しました。');
                    })
                    .finally(function() {
                        lockBtn.disabled = false;
                    });
            });
        })();

        (function() {
            var xmlInput = document.getElementById('admin-hoken-xml-input');
            var xmlStatus = document.getElementById('admin-hoken-xml-status');
            var addForm = document.getElementById('admin-hoken-add-form');
            if (!xmlInput || !xmlStatus || !addForm) return;

            var parseUrl = @json(route('admin.work.year_end_adjustments.hoken.parse_xml', ['applicationId' => $applicationId]));
            var createUrl = @json(route('admin.work.year_end_adjustments.hoken.create', ['applicationId' => $applicationId]));
            var csrf = @json(csrf_token());

            xmlInput.addEventListener('change', function() {
                var file = xmlInput.files && xmlInput.files[0];
                if (!file) return;

                xmlStatus.textContent = '読み込み中…';

                var formData = new FormData();
                formData.append('certificate_file', file);
                formData.append('_token', csrf);

                fetch(parseUrl, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                }).then(function(res) {
                    return res.json().then(function(data) {
                        return {
                            ok: res.ok,
                            data: data
                        };
                    });
                }).then(function(result) {
                    if (!result.ok) {
                        xmlStatus.textContent = (result.data && result.data.error) || '読み込みに失敗しました。';
                        return;
                    }

                    var contracts = result.data.contracts || [];
                    if (contracts.length === 0) {
                        xmlStatus.textContent = '契約情報を読み取れませんでした。';
                        return;
                    }

                    if (contracts.length === 1) {
                        fillAddForm(contracts[0], file);
                        xmlStatus.textContent = '内容を読み取り、自動入力しました。内容を確認して「追加」ボタンを押してください。';
                        xmlInput.value = '';
                        return;
                    }

                    // 複数契約：確認の手間より登録漏れを防ぐことを優先し、全件まとめて登録する。
                    xmlStatus.textContent = contracts.length + '件の契約が見つかりました。まとめて登録しています…';
                    registerAllContracts(contracts, file);
                }).catch(function() {
                    xmlStatus.textContent = '通信に失敗しました。時間をおいて再度お試しください。';
                });
            });

            function registerAllContracts(contracts, file) {
                var chain = Promise.resolve();
                var succeeded = 0;
                contracts.forEach(function(contract) {
                    chain = chain.then(function() {
                        return createHokenRow(contract, file).then(function() {
                            succeeded++;
                        });
                    });
                });
                chain.then(function() {
                    xmlStatus.textContent = succeeded + '件を登録しました。ページを再読み込みします…';
                    location.reload();
                }).catch(function(err) {
                    xmlStatus.textContent = succeeded + '件登録した時点でエラーが発生しました（' + (err && err.message ? err.message : '不明なエラー') + '）。ページを再読み込みして内容を確認してください。';
                });
            }

            function createHokenRow(contract, file) {
                var formData = new FormData();
                formData.append('_token', csrf);
                formData.append('insurance_company', contract.insurance_company || '');
                formData.append('category', contract.category || '');
                formData.append('applied_system', contract.applied_system || '');
                formData.append('declared_amount', contract.declared_amount || '');
                formData.append('insurance_type', contract.insurance_type || '');
                formData.append('policy_holder_name', contract.policy_holder_name || '');
                formData.append('beneficiary_name', contract.beneficiary_name || '');
                formData.append('beneficiary_relationship', contract.beneficiary_relationship || '');
                if (contract.pension_payment_start_date) {
                    formData.append('pension_payment_start_date', contract.pension_payment_start_date);
                }
                formData.append('year_end_insurance_note', contract.year_end_insurance_note || '');
                formData.append('certificate_file', file);

                return fetch(createUrl, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                }).then(function(res) {
                    if (!res.ok) {
                        throw new Error('登録に失敗しました');
                    }
                    return res.json();
                });
            }

            function fillAddForm(contract, file) {
                setFieldValue('insurance_company', contract.insurance_company);
                setFieldValue('category', contract.category);
                setFieldValue('applied_system', contract.applied_system);
                setFieldValue('declared_amount', contract.declared_amount);
                setFieldValue('insurance_type', contract.insurance_type);
                setFieldValue('policy_holder_name', contract.policy_holder_name);
                setFieldValue('beneficiary_name', contract.beneficiary_name);
                setFieldValue('beneficiary_relationship', contract.beneficiary_relationship);
                setFieldValue('pension_payment_start_date', contract.pension_payment_start_date);
                setFieldValue('year_end_insurance_note', contract.year_end_insurance_note);

                var fileInput = addForm.querySelector('[name="certificate_file"]');
                if (fileInput && typeof DataTransfer !== 'undefined') {
                    var dataTransfer = new DataTransfer();
                    dataTransfer.items.add(file);
                    fileInput.files = dataTransfer.files;
                }
            }

            function setFieldValue(name, value) {
                if (value === null || value === undefined) return;
                var el = addForm.querySelector('[name="' + name + '"]');
                if (el) {
                    el.value = value;
                }
            }
        })();
    </script>
</body>

</html>
