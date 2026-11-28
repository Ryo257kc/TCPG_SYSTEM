<!DOCTYPE html>
<html lang="ja">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TCPG SYSTEM - スタッフマスタ</title>
    <link rel="stylesheet" href="{{ asset('css/admin_v2/app-frame.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin_v2/app-ui.css') }}">

    <style>
        body {
            font-size: 14px;
        }

        .filter-form {
            margin-top: 0;
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .meta {
            margin: 10px 0 0;
        }

        .meta-count {
            margin: 6px 0 0;
            color: #5b708f;
            line-height: 1.2;
        }

        .staff-layout {
            display: flex;
            gap: 16px;
            margin-top: 14px;
            align-items: flex-start;
        }

        .staff-list-panel {
            flex: 0 0 220px;
            max-width: 220px;
            border: var(--admin-card-border);
            border-radius: 14px;
            background: #fdfefe;
            overflow: hidden;
            min-width: 0;
        }

        .staff-detail-panel {
            flex: 1 1 auto;
            border: var(--admin-card-border);
            border-radius: 14px;
            background: #fdfefe;
            overflow: hidden;
            min-width: 0;
        }

        .panel-title {
            padding: 12px 14px;
            background: var(--admin-heading-bg);
            border-bottom: 1px solid var(--admin-card-accent-color);
            color: #123c73;
            font-weight: 700;
        }

        .staff-list {
            max-height: 70vh;
            overflow: auto;
        }

        .staff-list-item {
            display: block;
            padding: 10px 12px;
            border-bottom: 1px solid #e5edf8;
            text-decoration: none;
            color: #1f2937;
            background: var(--admin-card-bg);
        }

        .staff-list-item:hover {
            background: #f8fbff;
        }

        .staff-list-item-active {
            background: #e8f1ff;
        }

        .staff-list-main {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .staff-list-id {
            font-weight: 700;
            color: #123c73;
            min-width: 40px;
            font-size: 12px;
        }

        .staff-list-name {
            font-weight: 600;
            font-size: 14px;
        }

        .staff-list-sub {
            display: flex;
            gap: 8px;
            align-items: center;
            justify-content: space-between;
            margin-top: 6px;
            font-size: 12px;
            color: #5b708f;
        }

        .staff-tab-bar {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            padding: 12px 14px;
            border-bottom: 1px solid #d3dff0;
            background: #fbfdff;
        }

        .staff-tab {
            display: inline-flex;
            padding: 7px 12px;
            border: 1px solid #c9d7eb;
            border-radius: 999px;
            background: var(--admin-card-bg);
            color: #46658b;
            font-weight: 700;
            text-decoration: none;
        }

        .staff-tab.is-active {
            background: #1f4f8f;
            border-color: #1f4f8f;
            color: #fff;
        }

        .staff-tab-actions {
            margin-left: auto;
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .staff-tab-panels {
            padding: 14px;
            background: var(--admin-surface-bg);
        }

        .detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px;
        }

        .detail-field {
            display: grid;
            grid-template-columns: 80px minmax(0, 1fr);
            gap: 3px;
            align-items: center;
        }

        .detail-field-compact {
            gap: 2px;
        }

        .detail-field-tight {
            grid-template-columns: 56px minmax(0, 1fr);
            gap: 2px;
        }

        .detail-field-work {
            grid-template-columns: 118px minmax(0, 72px);
        }

        .detail-field span {
            font-size: 12px;
            color: #46658b;
            font-weight: 700;
            line-height: 1.2;
        }

        .detail-value-sub {
            margin-top: 2px;
            font-size: 12px;
            color: #5b708f;
            line-height: 1.2;
        }

        /* 和暦付きの日付（（R8）2026/4/1）は狭いセルだと「（R8）」と日付が2行に折り返される。
           Access時代は1行のテキストボックス表示だったため違和感があるとのことで、日付値だけ
           折り返さない（2026-10-01）。付与条件はstaff_info.blade.phpの$valueClass()。 */
        .detail-value-date {
            white-space: nowrap;
        }

        .detail-field-wide {
            grid-column: 1 / -1;
        }

        .detail-field-textarea {
            grid-template-columns: 1fr;
            gap: 6px;
            align-items: stretch;
        }

        .detail-field-textarea-no-label {
            gap: 0;
        }

        .detail-section {
            padding: 8px 10px;
            border: 1px solid #c8d9f0;
            border-radius: 10px;
            background: #eaf2ff;
            margin-top: 6px;
        }

        .detail-section span {
            display: block;
            font-size: 13px;
            color: #123c73;
            font-weight: 800;
            letter-spacing: .02em;
        }

        .detail-value {
            min-height: 24px;
            padding: 2px 0 3px;
            border: 0;
            border-bottom: 1px solid #d3dff0;
            border-radius: 0;
            background: transparent;
            color: #1f2937;
            box-sizing: border-box;
            line-height: 1.25;
            width: 100%;
            font-size: 14px;
        }

        .detail-value-bool {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 20px;
            max-width: 52px;
            padding: 0 4px;
            font-size: 15px;
            line-height: 1;
            background: transparent;
            border: 0;
            border-bottom: 1px solid #d3dff0;
        }

        .detail-value-bool-tight {
            min-height: 24px;
            justify-content: flex-start;
        }

        .detail-value-bool-rights {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 20px;
            width: 20px;
            padding: 0;
            font-size: 15px;
            line-height: 1;
            border: 0;
            background: transparent;
            border-radius: 0;
        }

        .detail-value-textarea {
            min-height: 128px;
            padding: 4px 6px;
            border: 1px solid #d3dff0;
            border-radius: 4px;
            background: #f7f9fc;
            white-space: pre-wrap;
            align-content: flex-start;
            overflow: auto;
            line-height: 1.1;
        }

        .detail-value-empty {
            color: #8ca0ba;
        }

        .staff-display-value {
            min-height: 24px;
            padding: 2px 0 3px;
            border: 0;
            border-bottom: 1px solid #d3dff0;
            border-radius: 0;
            background: transparent;
            color: #1f2937;
            box-sizing: border-box;
            line-height: 1.25;
            width: 100%;
            font-size: 14px;
        }

        .staff-info-form .staff-info-edit {
            display: none !important;
        }

        .staff-info-form.editing .staff-info-view {
            display: none !important;
        }

        .staff-info-form.editing .staff-info-edit {
            display: block !important;
        }

        .detail-actions {
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            margin-top: 14px;
        }

        .staff-edit-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }

        .staff-edit-grid .detail-field-wide {
            grid-column: 1 / -1;
        }

        .staff-edit-grid input,
        .staff-edit-grid select,
        .staff-edit-grid textarea {
            width: 100%;
            box-sizing: border-box;
            font: inherit;
        }

        .staff-edit-grid textarea {
            min-height: 96px;
            resize: vertical;
        }

        .detail-field-textarea textarea {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            box-sizing: border-box;
            display: block;
            min-height: 128px;
            resize: vertical;
        }

        .checkbox-line {
            display: flex;
            align-items: center;
            gap: 8px;
            min-height: 36px;
        }

        .staff-info-sections {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .info-block {
            display: flex;
            flex-direction: column;
            gap: 8px;
            padding: 10px;
            border: var(--admin-card-border);
            border-radius: 10px;
            background: var(--admin-card-bg);
        }

        .info-block-wide {
            grid-column: 1 / -1;
        }

        .info-block-title {
            font-size: 13px;
            font-weight: 800;
            color: #123c73;
            padding-bottom: 6px;
            border-bottom: 2px solid var(--admin-divider-color);
        }

        .info-block-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 4px 8px;
        }

        .name-block-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 4px 8px;
        }

        .name-block-wide {
            grid-column: 1 / -1;
        }

        .detail-pair {
            display: flex;
            flex-direction: column;
            gap: 4px;
            padding: 0;
            border: 0;
            background: transparent;
        }

        .detail-pair-wide {
            grid-column: 1 / -1;
        }

        .detail-pair-inline {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 4px 8px;
        }

        .detail-pair-inline-3 {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 4px 8px;
        }

        .detail-divider {
            height: 1px;
            background: #dbe6f5;
            margin: 2px 0 4px;
        }

        .detail-divider-wide {
            grid-column: 1 / -1;
        }

        .payroll-master-block input[type="text"],
        .payroll-master-block input[type="date"],
        .social-insurance-block input[type="text"],
        .social-insurance-block input[type="date"] {
            max-width: 140px;
            min-width: 0;
            box-sizing: border-box;
        }

        .payroll-master-block .detail-field {
            grid-template-columns: max-content minmax(0, 140px);
        }

        /* max-contentだとラベルの文字数ごとに入力欄の開始位置がズレる（「健保等級」と
           「健保標準報酬月額」で左端が揃わない）。ラベル列を固定幅にして入力欄を縦に
           揃える。100pxは最長ラベル「健保標準報酬月額」(12px×8文字≒96px)が入る幅。 */
        .social-insurance-block .detail-field {
            grid-template-columns: 100px minmax(0, 140px);
        }

        .payroll-master-block .detail-field span,
        .social-insurance-block .detail-field span,
        .resident-tax-block .detail-field span {
            white-space: nowrap;
        }

        .payroll-master-group {
            margin-top: 10px;
            padding: 8px 10px;
            border: 1px solid var(--admin-divider-color);
            border-radius: 8px;
            background: var(--admin-card-inset-bg);
        }

        .payroll-master-group-label {
            font-size: 11px;
            font-weight: 800;
            color: var(--admin-heading-color);
            letter-spacing: 0.04em;
            margin-bottom: 4px;
        }

        .payroll-master-group-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(190px, max-content));
            gap: 4px 16px;
        }

        /* 給与マスタ・社保・住民税・扶養タブ共通：「最新」ブロックは普段読み取り表示、
           編集ボタンで入力欄に切り替える。「新規登録」は普段畳んでおく（2026-08-18、
           給与計算ページの編集トグルと見た目・操作感を揃える）。 */
        .master-editable input,
        .master-editable select,
        .master-editable textarea,
        .master-editable .checkbox-line {
            display: none;
        }

        .master-editable.is-editing input,
        .master-editable.is-editing select {
            display: block;
        }

        .master-editable.is-editing textarea {
            display: block;
            width: 100%;
        }

        .master-editable.is-editing .checkbox-line {
            display: flex;
        }

        .master-editable.is-editing .payroll-master-value,
        .master-editable.is-editing .social-insurance-value,
        .master-editable.is-editing .resident-tax-value,
        .master-editable.is-editing .resident-tax-memo-value,
        .master-editable.is-editing .detail-value {
            display: none;
        }

        /* 和暦ヒント(JSがinputの前に挿す.staff-date-era-field)は.detail-fieldの3つ目の
           グリッド項目になるため、表示モードだとinputが隠れてヒントだけが次の行に残り、
           日付の下に「R6」がぶら下がって見えていた。表示モードは値側(（R6）2024/5/1)に
           和暦が入っているので、ヒントは編集中だけ出す（2026-10-01）。 */
        .master-editable .staff-date-era-field {
            display: none;
        }

        .master-editable.is-editing .staff-date-era-field {
            display: inline-flex;
        }

        .master-edit-actions {
            display: none;
        }

        .master-editable.is-editing .master-edit-actions {
            display: flex;
        }

        .master-edit-btn {
            margin-left: auto;
        }

        .master-create .master-toggle-body {
            display: none;
        }

        .master-create.is-open .master-toggle-body {
            display: block;
            margin-top: 8px;
        }

        .payroll-master-history,
        .social-insurance-history,
        .resident-tax-history {
            background: var(--admin-card-muted-bg);
        }

        .staff-detail-panel .master-editable {
            border-color: var(--admin-card-accent-color);
        }

        .staff-detail-panel .master-create .info-block {
            border-style: dashed;
        }

        .staff-detail-panel .master-toggle-btn {
            background: var(--admin-card-bg);
            border-color: #a7bcd6;
        }

        .staff-detail-panel .info-block + .info-block,
        .staff-detail-panel .master-create + .info-block {
            margin-top: 14px;
        }

        .payroll-master-title-row,
        .social-insurance-title-row,
        .resident-tax-title-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding-bottom: 6px;
            border-bottom: 2px solid var(--admin-divider-color);
        }

        .payroll-master-title,
        .social-insurance-title,
        .resident-tax-title {
            font-size: 16px;
            font-weight: 800;
            color: #bd721c;
        }

        .payroll-master-badge,
        .social-insurance-badge,
        .resident-tax-badge {
            display: inline-flex;
            align-items: center;
            min-height: 20px;
            padding: 0 8px;
            border-radius: 999px;
            background: #1f4f8f;
            color: #fff;
            font-size: 12px;
            font-weight: 800;
        }

        .payroll-master-value,
        .social-insurance-value,
        .resident-tax-value {
            min-height: 24px;
            padding: 2px 0 3px;
            border-bottom: 1px solid #d3dff0;
            color: #1f2937;
            font-size: 15px;
            font-weight: 700;
            text-align: right;
            /* 和暦付きの日付（（R6）2024/12/25）が列幅ぎりぎりで折り返さないように。
               ここに入る値は日付・金額・加入/未加入など短いものだけ。 */
            white-space: nowrap;
            background: var(--admin-card-bg);
        }

        .address-block-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 6px;
        }

        .address-block-wide {
            grid-column: 1 / -1;
        }

        .contract-block-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 6px;
        }

        .contract-block-wide {
            grid-column: 1 / -1;
        }

        .contract-inline-field {
            align-items: start;
        }

        .contract-inline-values {
            display: flex;
            gap: 8px;
            align-items: center;
            min-width: 0;
        }

        .contract-inline-text {
            flex: 1 1 auto;
            min-width: 0;
        }

        .related-card {
            border: var(--admin-card-border);
            border-radius: 12px;
            background: var(--admin-card-bg);
            overflow: hidden;
        }

        .related-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 14px;
            background: var(--admin-heading-bg);
            border-bottom: 1px solid var(--admin-card-accent-color);
            color: #46658b;
        }

        .related-header h3 {
            margin: 0;
            font-size: 14px;
            color: #123c73;
        }

        .staff-content-table-wrap {
            overflow: auto;
        }

        .staff-content-table-wrap table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }

        .staff-content-table-wrap th,
        .staff-content-table-wrap td {
            border: 1px solid #d3dff0;
            padding: 6px;
            white-space: nowrap;
            text-align: center;
        }

        .staff-content-table-wrap th {
            background: var(--admin-heading-bg);
            color: var(--admin-heading-color);
        }

        .staff-content-table-wrap td {
            background: var(--admin-card-bg);
        }

        .staff-empty {
            padding: 18px;
            color: #5b708f;
        }

        .staff-date-era-field {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            min-width: 0;
        }

        .staff-date-era-field input[type="date"] {
            width: 132px;
            min-width: 0;
            max-width: 132px;
        }

        .staff-date-era-hint {
            display: inline-flex;
            align-items: center;
            justify-content: flex-end;
            min-width: 28px;
            color: #1f4f8f;
            font-size: 12px;
            font-weight: 800;
            white-space: nowrap;
        }

        @media (max-width: 760px) {
            .staff-layout {
                display: block;
            }

            .staff-list-panel {
                max-width: none;
                width: 100%;
                margin-bottom: 16px;
            }

            .staff-list {
                max-height: none;
            }

            .detail-grid,
            .staff-info-sections,
            .info-block-grid,
            .name-block-grid,
            .address-block-grid,
            .contract-block-grid {
                grid-template-columns: 1fr;
            }

            .contract-inline-values {
                flex-direction: column;
                align-items: stretch;
            }

            .detail-field {
                grid-template-columns: 1fr;
                gap: 3px;
            }
        }
    </style>
</head>

<body>
    @include('admin_v2.shared.global_nav')
    <div class="wrap">
        @include('shared.status_message')
        <div class="top">
            <div class="title">TCPG SYSTEM スタッフマスタ</div>
        </div>
        <section class="panel">
            <form method="get" class="filter-form">
                <input type="text" name="q" value="{{ $keyword }}" placeholder="ID / 氏名 / 店舗コードで検索">
                <select name="employment_filter">
                    <option value="active" {{ ($employmentFilter ?? 'active') === 'active' ? 'selected' : '' }}>在籍</option>
                    <option value="all" {{ ($employmentFilter ?? 'active') === 'all' ? 'selected' : '' }}>すべて</option>
                    <option value="retired" {{ ($employmentFilter ?? 'active') === 'retired' ? 'selected' : '' }}>退職</option>
                </select>
                <select name="company_filter">
                    <option value="">会社すべて</option>
                    @foreach(($companyOptions ?? []) as $company)
                    <option value="{{ $company['company_id'] }}" @selected((string)($companyFilter ?? '' )===(string)$company['company_id'])>{{ $company['company_name'] !== '' ? $company['company_name'] : $company['company_id'] }}</option>
                    @endforeach
                </select>
                <button type="submit">検索</button>

                <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'new' => 1]) }}" class="btn btn-primary">新規登録</a>
                <a href="{{ route('admin.master.staff.permissions') }}" class="btn btn-secondary">権限一覧</a>
            </form>
            <p class="meta-count">件数: {{ number_format($rowCount) }}</p>

            <div class="staff-layout">
                <div class="staff-list-panel">
                    <div class="panel-title">スタッフ一覧</div>
                    <div class="staff-list">
                        @forelse($rows as $row)
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $row['staff_id'], 'tab' => $selectedTab]) }}" class="staff-list-item {{ $selectedStaffId === $row['staff_id'] ? 'staff-list-item-active' : '' }}">
                            <div class="staff-list-main">
                                <span class="staff-list-id">{{ $row['staff_id'] }}</span>
                                <span class="staff-list-name">{{ $row['staff_name'] }}</span>
                            </div>
                            <div class="staff-list-sub">
                                <span>{{ $row['store_name'] !== '' ? $row['store_name'] : '---' }}</span>
                                <span>{{ $row['employment_status'] !== '' ? $row['employment_status'] : '---' }}</span>
                            </div>
                        </a>
                        @empty
                        <div class="staff-empty">スタッフがいません</div>
                        @endforelse
                    </div>
                </div>

                <div class="staff-detail-panel">
                    <div class="panel-title">スタッフ詳細</div>
                    @if($selectedRow)
                    <div class="staff-tab-bar">
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $selectedStaffId, 'tab' => 'staff']) }}" class="staff-tab {{ $selectedTab === 'staff' ? 'is-active' : '' }}">スタッフ情報</a>
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $selectedStaffId, 'tab' => 'shift']) }}" class="staff-tab {{ $selectedTab === 'shift' ? 'is-active' : '' }}">基本シフト</a>
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $selectedStaffId, 'tab' => 'kihon']) }}" class="staff-tab {{ $selectedTab === 'kihon' ? 'is-active' : '' }}">給与マスタ</a>
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $selectedStaffId, 'tab' => 'shaho']) }}" class="staff-tab {{ $selectedTab === 'shaho' ? 'is-active' : '' }}">社保・雇保</a>
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $selectedStaffId, 'tab' => 'resident']) }}" class="staff-tab {{ $selectedTab === 'resident' ? 'is-active' : '' }}">住民税</a>
                        <a href="{{ route('admin.master.staff', ['q' => $keyword, 'employment_filter' => $employmentFilter, 'company_filter' => $companyFilter, 'staff_id' => $selectedStaffId, 'tab' => 'fuyo']) }}" class="staff-tab {{ $selectedTab === 'fuyo' ? 'is-active' : '' }}">扶養</a>
                        @if($selectedTab === 'staff')
                        <div class="staff-tab-actions">
                            <button type="button" class="btn-secondary staff-tab-edit-button staff-tab-edit-only" onclick="toggleStaffInfoEdit(true)">編集</button>
                            <button type="submit" form="staff-info-form" class="btn-primary staff-tab-edit-button staff-tab-save-only" hidden>保存</button>
                            <button type="button" class="btn-secondary staff-tab-edit-button staff-tab-save-only" hidden onclick="toggleStaffInfoEdit(false)">取消</button>
                        </div>
                        @endif
                    </div>
                    <div class="staff-tab-panels">
                        @if($selectedTab === 'staff')
                        @include('admin_v2.master.staff.tabs.staff_info')
                        @elseif($selectedTab === 'shift')
                        @include('admin_v2.master.staff.tabs.basic_shifts')
                        @elseif($selectedTab === 'kihon')
                        @include('admin_v2.master.staff.tabs.payroll_master')
                        @elseif($selectedTab === 'shaho')
                        @include('admin_v2.master.staff.tabs.social_insurance')
                        @elseif($selectedTab === 'fuyo')
                        @include('admin_v2.master.staff.tabs.dependents')
                        @else
                        @include('admin_v2.master.staff.tabs.resident_tax')
                        @endif
                    </div>
                    @else
                    <div class="staff-empty">表示対象のスタッフがありません</div>
                    @endif
                </div>
            </div>
        </section>
    </div>
    @include('admin_v2.master.staff.page_script')
</body>

</html>
