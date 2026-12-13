<!DOCTYPE html>
<html lang="ja">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TCPG SYSTEM - シフト変更</title>
    <link rel="stylesheet" href="{{ asset('css/staff_portal/app-shell.css') }}">
    <link rel="stylesheet" href="{{ asset('css/staff_portal/data_table.css') }}">
    <link rel="stylesheet" href="{{ asset('css/staff_portal/daily_table_item_plain.css') }}">

    <style>
        .shift-week-warning {
            margin: 10px 0;
            padding: 10px 12px;
            border: 1px solid #e5aaa5;
            border-radius: 8px;
            background: #fff0ee;
            color: #9c2920;
            font-weight: 700;
        }

        .shift-change-page .data-table tr.shift-week-over-limit>td {
            /* background: #fff0ee; */
        }

        /* スマホ時の行の高さ。共通のmobile-scroll-pageは上下9pxだが、この画面は
           セルに入力欄（input[type=time]・select）が入っていて元から高さがあるため、
           9pxだと行が間延びする（2026-10-13、ユーザー指摘）。この画面だけ詰める。
           月間勤怠は素のテキストセルで9pxがちょうど良いので共通側は変えない。 */
        @media (max-width: 768px) {

            .mobile-scroll-page .data-table th,
            .mobile-scroll-page .data-table td {
                padding-top: 5px;
                padding-bottom: 5px;
            }
        }
    </style>
</head>

{{-- mobile-scroll-page: スマホ時だけ画面高さ固定を解除してページ全体でスクロールさせる。
     定義はapp-shell.cssの「スマホ対応（opt-in）」ブロック。外せば元の挙動に戻る。 --}}

<body class="mobile-scroll-page">
    <main class="container shift-change-page">
        @php
        $showPunchColumns = (bool) ($showPunchColumns ?? false);
        $isSelfOnly = (bool) ($isSelfOnly ?? false);
        $updateRouteName = (string) ($updateRouteName ?? 'admin.shift.inline_update');
        $confirmedMessage = '勤怠確定済';
        // 基本シフトの「戻る」は、来た側（店舗管理側/事務所側）へ戻す必要がある。固定で
        // admin.shift.change に戻していたため、事務所側（isPaymentCheckのみ・isStoreManager
        // 権限なし）から来た人が「戻る」を押すと403になっていた（2026-08-24発覚）。
        $basicShiftBackRoute = $updateRouteName === 'office.attendance.update' ? 'office.attendance' : 'admin.shift.change';
        @endphp
        @include('staff_portal.shared.app_header', ['displayName' => $displayName, 'hidePayrollLinks' => $hidePayrollLinks ?? false])
        @include('shared.status_message')
        @if ($hasWeeklyShiftExcess ?? false)
        <!-- <div class="shift-week-warning" role="status">⚠ 週40h超の予定があります</div> -->
        @endif

        <section class="panel content-panel staff-viewport-panel">
            <div class="content-head">
                <h2 class="content-title">シフト変更</h2>
            </div>
            <form method="get" class="filter-row">
                <label for="month">月</label>
                <input id="month" type="month" name="month" value="{{ $selectedMonth }}">
                <label for="staff_id" @if($isSelfOnly) style="display:none" @endif>スタッフ:</label>
                <select id="staff_id" name="staff_id" @if($isSelfOnly) style="display:none" @endif>
                    <option value="" @selected($selectedStaffId==='' )>--</option>
                    @foreach ($staffOptions as $staff)
                    <option value="{{ $staff['staff_id'] }}" @selected($staff['staff_id']===$selectedStaffId)}>
                        {{ $staff['staff_id'] }} {{ $staff['staff_name'] }}
                    </option>
                    @endforeach
                </select>
                <button type="submit">表示</button>
            </form>
            @if ($selectedStaffName !== '')
            <div class="staff-title-row">
                <div class="staff-title">氏名: {{ $selectedStaffName }}</div>
                <a class="btn staff-basic-btn" href="{{ route('admin.basic-shift', ['month' => $selectedMonth, 'staff_id' => $selectedStaffId, 'back_route' => $basicShiftBackRoute]) }}">基本シフト</a>
            </div>
            @endif

            @if ($rowCount === 0)
            <div class="empty">シフトが登録されていません。</div>
            @else
            <div class="table-wrap staff-viewport-list-wrap">
                <table class="data-table">
                    <colgroup>
                        <col style="width: 60px;">
                        <col style="width: 60px;">
                        @if ($showPunchColumns)
                        <col style="width: 50px;">
                        <col style="width: 50px;">
                        <col style="width: 50px;">
                        <col style="width: 50px;">
                        @endif
                        <col style="width: 50px;">
                        <col style="width: 50px;">
                        <col style="width: 50px;">
                        <col style="width: 50px;">
                        <col style="width: 40px;">
                        <col style="width: 80px;">
                        <col style="width: 110px;">
                    </colgroup>

                    <thead>
                        <tr>
                            <th>日付</th>
                            <th>休日区分</th>
                            @if ($showPunchColumns)
                            <th>始業</th>
                            <th>退出</th>
                            <th>入出</th>
                            <th>終業</th>
                            @endif
                            <th>始業</th>
                            <th>退出</th>
                            <th>入出</th>
                            <th>終業</th>
                            <th>所定</th>
                            <th>店舗</th>
                            <th class="action-cell"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                        @php
                        $formId = 'shift-row-' . $row['time_no'];
                        $isConfirmedRow = !empty($row['is_confirmed']);
                        @endphp
                        <tr @class(['holiday'=> in_array($row['holiday_category'] ?? '', ['休日', '祝日', '法休'], true), 'shift-week-over-limit' => !empty($row['is_over_weekly_limit'])]) data-row-form="{{ $formId }}">
                            <td>{{ $row['date_label'] }}</td>
                            <td>
                                <span class="display-value">{{ $row['holiday_category'] }}</span>
                                <select form="{{ $formId }}" class="inline-input" name="holiday_category" @disabled($isConfirmedRow)>
                                    <option value="" @selected(($row['holiday_category'] ?? '' )==='' )>--</option>
                                    <option value="平日" @selected(($row['holiday_category'] ?? '' )==='平日' )>平日</option>
                                    <option value="休日" @selected(($row['holiday_category'] ?? '' )==='休日' )>休日</option>
                                    <option value="祝日" @selected(($row['holiday_category'] ?? '' )==='祝日' )>祝日</option>
                                    <option value="法休" @selected(($row['holiday_category'] ?? '' )==='法休' )>法休</option>
                                </select>
                            </td>
                            @if ($showPunchColumns)
                            <td>{{ $row['actual_start'] ?? '' }}</td>
                            <td>{{ $row['actual_exit'] ?? '' }}</td>
                            <td>{{ $row['actual_in_out'] ?? '' }}</td>
                            <td>{{ $row['actual_end'] ?? '' }}</td>
                            @endif
                            <td>
                                <span class="display-value">{{ $row['shift_start'] }}</span>
                                <input form="{{ $formId }}" class="inline-input" type="time" name="shift_start" @disabled($isConfirmedRow) step="900" value="{{ $row['shift_start'] }}">
                            </td>
                            <td>
                                <span class="display-value">{{ $row['shift_exit'] }}</span>
                                <input form="{{ $formId }}" class="inline-input" type="time" name="shift_exit" @disabled($isConfirmedRow) step="900" value="{{ $row['shift_exit'] }}">
                            </td>
                            <td>
                                <span class="display-value">{{ $row['shift_in_out'] }}</span>
                                <input form="{{ $formId }}" class="inline-input" type="time" name="shift_in_out" @disabled($isConfirmedRow) step="900" value="{{ $row['shift_in_out'] }}">
                            </td>
                            <td>
                                <span class="display-value">{{ $row['shift_end'] }}</span>
                                <input form="{{ $formId }}" class="inline-input" type="time" name="shift_end" @disabled($isConfirmedRow) step="900" value="{{ $row['shift_end'] }}">
                            </td>
                            <td>
                                <span class="scheduled-hours-preview"></span>
                            </td>
                            <td>
                                <span class="display-value">{{ $row['shop_name'] }}</span>
                                <select form="{{ $formId }}" class="inline-input" name="shop_code" @disabled($isConfirmedRow)>
                                    <option value="" @selected($row['shop_code']==='' || $row['shop_code']===null)>-- 店舗選択 --</option>
                                    @foreach (($storeOptions ?? []) as $store)
                                    <option value="{{ $store['store_code'] }}" @selected($row['shop_code']===$store['store_code'])>{{ $store['label'] }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td class="action-cell">
                                @if ($isConfirmedRow)
                                <span class="status-text">{{ $confirmedMessage }}</span>
                                @else
                                <form id="{{ $formId }}" class="row-form" method="post" action="{{ route($updateRouteName, ['timeNo' => $row['time_no']]) }}">
                                    @csrf
                                    <input type="hidden" name="month" value="{{ $selectedMonth }}">
                                    @if (!$isSelfOnly)
                                    <input type="hidden" name="staff_id" value="{{ $selectedStaffId }}">
                                    @endif
                                </form>
                                <button type="button" class="btn_small edit-trigger">編集</button>
                                <button form="{{ $formId }}" type="submit" name="_action" value="register" class="btn_small edit-only">登録</button>
                                <button type="button" class="btn_small edit-only cancel-trigger">戻す</button>
                                <button form="{{ $formId }}" type="submit" name="_action" value="clear" class="btn_small edit-only" formnovalidate>クリア</button>
                                @endif

                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
            <div>
                <a href="{{ route('dashboard') }}" class="btn btn_back">戻る</a>
            </div>
        </section>


    </main>
    <script>
        (function() {
            // 所定時間の計算はApp\Support\AttendanceTime::scheduledHours()と同じ式にする
            // （始業〜退出 + 入出〜終業。退出/入出のどちらか片方しか無ければ始業〜終業のみ）。
            function parseMinutes(value) {
                if (!value) return null;
                var parts = value.split(':');
                if (parts.length < 2) return null;
                var h = parseInt(parts[0], 10);
                var m = parseInt(parts[1], 10);
                if (isNaN(h) || isNaN(m)) return null;
                if (h === 0 && m === 0) return null;
                return (h * 60) + m;
            }

            function minutesBetween(startMinutes, endMinutes) {
                if (endMinutes < startMinutes) endMinutes += 24 * 60;
                return Math.max(0, endMinutes - startMinutes);
            }

            function scheduledHours(startValue, leaveValue, breakOutValue, endValue) {
                var startMinutes = parseMinutes(startValue);
                var endMinutes = parseMinutes(endValue);
                if (startMinutes === null || endMinutes === null) return 0;

                var leaveMinutes = parseMinutes(leaveValue);
                var breakOutMinutes = parseMinutes(breakOutValue);

                if (leaveMinutes !== null && breakOutMinutes !== null) {
                    return (minutesBetween(startMinutes, leaveMinutes) + minutesBetween(breakOutMinutes, endMinutes)) / 60;
                }

                return minutesBetween(startMinutes, endMinutes) / 60;
            }

            function formatHours(num) {
                if (Math.abs(num - Math.round(num)) < 0.00001) return String(Math.round(num));
                return String(Math.round(num * 100) / 100);
            }

            var rows = document.querySelectorAll('tr[data-row-form]');
            rows.forEach(function(row) {
                var editBtn = row.querySelector('.edit-trigger');
                var cancelBtn = row.querySelector('.cancel-trigger');
                var formId = row.getAttribute('data-row-form');
                var selectorBase = '[form="' + formId + '"]';
                var start = document.querySelector('input[name="shift_start"]' + selectorBase);
                var exit = document.querySelector('input[name="shift_exit"]' + selectorBase);
                var inOut = document.querySelector('input[name="shift_in_out"]' + selectorBase);
                var end = document.querySelector('input[name="shift_end"]' + selectorBase);
                var shop = document.querySelector('select[name="shop_code"]' + selectorBase);
                var preview = row.querySelector('.scheduled-hours-preview');

                if (start && exit && inOut && end && preview) {
                    var updatePreview = function() {
                        var startMinutes = parseMinutes(start.value);
                        var endMinutes = parseMinutes(end.value);
                        if (startMinutes === null || endMinutes === null) {
                            preview.textContent = '';
                            return;
                        }
                        preview.textContent = formatHours(scheduledHours(start.value, exit.value, inOut.value, end.value));
                    };
                    [start, exit, inOut, end].forEach(function(el) {
                        el.addEventListener('input', updatePreview);
                        el.addEventListener('change', updatePreview);
                    });
                    updatePreview();
                    row.updateScheduledHoursPreview = updatePreview;
                }

                // 編集・登録操作はこの行が確定済みでない場合だけ存在する（is_confirmed）。
                if (!editBtn || !start || !exit || !inOut || !end || !shop) return;

                var initial = {
                    start: start.value,
                    exit: exit.value,
                    inOut: inOut.value,
                    end: end.value,
                    shop: shop.value
                };

                function syncRequired() {
                    var hasAny = !!(start.value || exit.value || inOut.value || end.value);
                    shop.required = hasAny;
                    shop.setCustomValidity(hasAny && !shop.value ? '時間を登録する場合は、店舗を選択してください。' : '');

                    var needEnd = !!start.value;
                    end.required = needEnd;
                    end.setCustomValidity(needEnd && !end.value ? '始業を入力した場合は、終業を入力してください。' : '');

                    var needInOut = !!exit.value;
                    inOut.required = needInOut;
                    inOut.setCustomValidity(needInOut && !inOut.value ? '退出を入力した場合は、入出を入力してください。' : '');
                }

                function setEditing(on) {
                    if (on) row.classList.add('is-editing');
                    else row.classList.remove('is-editing');
                    syncRequired();
                }

                editBtn.addEventListener('click', function() {
                    setEditing(true);
                });
                if (cancelBtn) {
                    cancelBtn.addEventListener('click', function() {
                        start.value = initial.start;
                        exit.value = initial.exit;
                        inOut.value = initial.inOut;
                        end.value = initial.end;
                        shop.value = initial.shop;
                        setEditing(false);
                        if (row.updateScheduledHoursPreview) row.updateScheduledHoursPreview();
                    });
                }

                [start, exit, inOut, end, shop].forEach(function(el) {
                    el.addEventListener('input', syncRequired);
                    el.addEventListener('change', syncRequired);
                });
                syncRequired();
            });
        })();
    </script>
</body>

</html>
