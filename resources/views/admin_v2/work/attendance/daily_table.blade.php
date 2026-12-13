@if (!empty($detailStaff))
@php
$hasStaffApproval = collect($dailyRows)->contains(static fn ($row) => ($row['has_staff_approval'] ?? '0') === '1');
$hasManagerApproval = collect($dailyRows)->contains(static fn ($row) => ($row['has_manager_approval'] ?? '0') === '1');
@endphp
<div class="">
    <div class="daily-head">
        <div class="daily-title">{{ $detailStaff['staff_id'] }} {{ $detailStaff['staff_name'] }} の日別</div>
        <div class="daily-statuses">
            <span @class(['daily-status-badge', 'is-on'=> $hasStaffApproval])>本人承認: {!! $hasStaffApproval ? '有' : '無' !!}</span>
            <span @class(['daily-status-badge', 'is-on'=> $hasManagerApproval])>管理者承認: {!! $hasManagerApproval ? '有' : '無' !!}</span>
            @if (!$isAttendanceChecked)
            <button
                class="btn"
                type="submit"
                form="{{ $confirmFormId }}-cancel">承認解除</button>
            <form id="{{ $confirmFormId }}-cancel" method="post" action="{{ route('admin.attendance.cancel-confirm') }}">
                @csrf
                <input type="hidden" name="month" value="{{ $selectedMonth }}">
                <input type="hidden" name="company_id" value="{{ $selectedCompanyId }}">
                <input type="hidden" name="staff_id" value="{{ $detailStaff['staff_id'] }}">
            </form>
            @endif
        </div>
    </div>
    @if (!empty($dailySummary))
    <div class="daily-summary">
        <div class="daily-summary-group">
            <div class="daily-summary-title">日数</div>
            <div class="daily-summary-row">
                <div class="daily-summary-label">出勤日数</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['work_days'] ?? 0), 0) }}</div>
                <div class="daily-summary-label">欠勤日数</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['absence_days'] ?? 0), 1) }}</div>
                <div class="daily-summary-label">休出日数</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['holiday_work_days'] ?? 0), 0) }}</div>
                <div class="daily-summary-label">遅早日数</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['late_early_days'] ?? 0), 0) }}</div>
                <div class="daily-summary-label">有休日数</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['paid_leave_days'] ?? 0), 1) }}</div>
            </div>
        </div>
        <div class="daily-summary-group">
            <div class="daily-summary-title">所定</div>
            <div class="daily-summary-row">
                <div class="daily-summary-label">シフト所定</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['shift_scheduled_total'] ?? 0), 2) }}</div>
                <div class="daily-summary-label">打刻所定</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['actual_scheduled_total'] ?? 0), 2) }}</div>
                <div class="daily-summary-label">変更実績所定</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['change_scheduled_total'] ?? 0), 2) }}</div>
            </div>
        </div>
        <div class="daily-summary-group">
            <div class="daily-summary-title">時間</div>
            <div class="daily-summary-row">
                <div class="daily-summary-label">残業集計</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['overtime_total'] ?? 0), 2) }}</div>
                <div class="daily-summary-label">深夜集計</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['night_overtime_total'] ?? 0), 2) }}</div>
                <div class="daily-summary-label">休出時間</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['holiday_work_time'] ?? 0), 2) }}</div>
                <div class="daily-summary-label">遅早時間</div>
                <div class="daily-summary-value">{{ number_format((float) ($dailySummary['late_early_time'] ?? 0), 2) }}</div>
                {{-- 休出時間は上のholiday_work_time（change_scheduledベースの自動計算値）を使うため、
                ここでは除く（work_type_time直読みのcategory_totals['休出']は手入力欄が空だと
                値が入らず信頼できないため2026-09-14に切替、admin_v2/work/attendance/index.blade.php
                の一覧側「休出時間」列と同じ修正）。 --}}
                @foreach (($dailySummary['category_totals'] ?? []) as $category => $total)
                @continue(in_array($category, ['休出', '遅刻', '早退', '遅早'], true))
                <div class="daily-summary-label">{{ $category }}時間</div>
                <div class="daily-summary-value">{{ number_format((float) $total, 2) }}</div>
                @endforeach
            </div>
        </div>
    </div>
    @endif
    @if (!empty($dailyRows))
    @php
    $isEditable = false;
    @endphp
    <div class="daily-wrap">
        <table class="data-table f_size12 center word">
            <colgroup>
                <col style="width: 20px;">
                <col style="width: 20px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 25px;">
                <col style="width: 30px;">
                <col style="width: 40px;">
                <col style="width: 40px;">
            </colgroup>
            <thead>
                <tr class="center">
                    <!-- <th rowspan="2">操作</th> -->
                    <th rowspan="2">日付</th>
                    <th colspan="3">勤怠</th>
                    <th class="f-sen" rowspan="2">有休<br>取得</th>
                    <th class="daily-group-start f-sen" colspan="5">打刻</th>
                    <th class="daily-group-start f-sen" colspan="5">シフト</th>
                    <th class="daily-group-start f-sen" colspan="7">変更実績</th>
                    <th class="f-sen daily-group-start daily-work-store-col" rowspan="2">勤務店舗</th>
                    <th class="f-sen" colspan="3">備考</th>

                </tr>
                <tr>
                    <th>休日</th>
                    <th>区分</th>
                    <th>時間</th>
                    <th class="daily-group-start">始業</th>
                    <th>退出</th>
                    <th>入出</th>
                    <th>終業</th>
                    <th class="f-sen">所定</th>
                    <th class="daily-group-start">始業</th>
                    <th>退出</th>
                    <th>入出</th>
                    <th>終業</th>
                    <th class="f-sen">所定</th>
                    <th class="daily-group-start">始業</th>
                    <th>退出</th>
                    <th>入出</th>
                    <th>終業</th>
                    <th>所定</th>
                    <th>残業</th>
                    <th class="f-sen">深夜</th>
                    <th class="">勤怠</th>
                    <th colspan="2" class="f-sen">差戻し</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($dailyRows as $row)
                @php
                $hasShift = collect([
                $row['shift_start'] ?? '',
                $row['shift_leave'] ?? '',
                $row['shift_break_out'] ?? '',
                $row['shift_end'] ?? '',
                ])->contains(static fn ($value) => trim((string) $value) !== '');
                $isDimmedRow = !$hasShift;
                $shiftScheduled = (float) ($row['shift_scheduled_hours'] !== '' ? $row['shift_scheduled_hours'] : 0);
                $changeScheduled = (float) ($row['change_scheduled'] !== '' ? $row['change_scheduled'] : 0);
                $isChangeScheduledOver = $shiftScheduled > 0 && $changeScheduled > $shiftScheduled;
                $isChangeScheduledUnder = $shiftScheduled > 0 && $changeScheduled > 0 && $changeScheduled < $shiftScheduled;
                $formId = 'attendance-daily-' . str_replace('-', '', (string) $row['work_date']);
                @endphp
                <!-- <tr @class(['attendance-daily-row', 'daily-row-muted'=> $isDimmedRow])> -->
                <tr @class(['attendance-daily-row', 'row-holiday'=> ($row['is_holiday'] ?? '0') === '1'])>
                    <td class="">
                        <div class="daily-actions daily-view">
                            {{-- 要確認：ここが常にクリックできて、保存はサーバー側（勤怠確定済みなら
                            AttendanceV2Controller::updateDaily()で弾く）でしか止まらず、上に出るメッセージに
                            気づかないと何度も保存を押してしまう不具合があった。ボタン自体を確定済みなら
                            無効化する（2026-08-17） --}}
                            <button
                                class="btn btn-small daily-btn-muted"
                                type="button"
                                data-action="edit"
                                {{ $isAttendanceChecked ? 'disabled' : '' }}
                                title="{{ $isAttendanceChecked ? '勤怠確定済のため編集できません。先に確定を解除してください。' : '' }}"
                                >{{ $row['date_label'] }}</button>
                        </div>
                        <div class="daily-actions daily-edit">
                            <button class="btn btn-small" type="submit" form="{{ $formId }}">保存</button>
                            <button class="btn btn-small daily-btn-muted" type="button" data-action="cancel">取消</button>
                        </div>
                        <form id="{{ $formId }}" method="post" action="{{ route('admin.attendance.update-daily') }}">
                            @csrf
                            <input type="hidden" name="month" value="{{ $selectedMonth }}">
                            <input type="hidden" name="company_id" value="{{ $selectedCompanyId }}">
                            <input type="hidden" name="staff_id" value="{{ $selectedStaffId }}">
                            <input type="hidden" name="time_card_key" value="{{ $row['time_card_key'] }}">
                            <input type="hidden" name="work_date" value="{{ $row['work_date'] }}">
                        </form>
                    </td>
                    <!-- <td>{{ $row['date_label'] }}</td> -->
                    <td>
                        <span class="daily-view">{{ $row['holiday_category'] }}</span>
                        <select class="daily-edit"
                            name="holiday_category"
                            form="{{ $formId }}"
                            data-original="{{ $row['holiday_category'] }}">
                            <option value=""></option>
                            <option value="平日" @selected($row['holiday_category']==='平日' )>平日</option>
                            <option value="半日" @selected($row['holiday_category']==='半日' )>半日</option>
                            <option value="休日" @selected($row['holiday_category']==='休日' )>休日</option>
                            <option value="祝日" @selected($row['holiday_category']==='祝日' )>祝日</option>
                        </select>
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['attendance_category'] }}</span>
                        <select class="daily-edit daily-edit-input-category" name="attendance_category" form="{{ $formId }}" data-original="{{ $row['attendance_category'] }}">
                            <option value="">--</option>
                            @foreach ($attendanceCategories as $attendanceCategory)
                            <option value="{{ $attendanceCategory }}" @selected($row['attendance_category']===$attendanceCategory)>{{ $attendanceCategory }}</option>
                            @endforeach
                        </select>
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['category_time'] }}</span>
                        <input class="daily-edit daily-edit-input daily-edit-input-num" type="text" step="0.01" name="category_time" value="{{ $row['category_time'] }}" form="{{ $formId }}" data-original="{{ $row['category_time'] }}">
                    </td>
                    <td class="f-sen">
                        <span class="daily-view">{{ $row['paid_leave_used'] }}</span>
                        <input class="daily-edit daily-edit-input daily-edit-input-num" type="text" step="0.01" name="paid_leave_used" value="{{ $row['paid_leave_used'] }}" form="{{ $formId }}" data-original="{{ $row['paid_leave_used'] }}">
                    </td>
                    <td class="daily-group-start">{{ $row['actual_start'] }}</td>
                    <td>{{ $row['actual_leave'] }}</td>
                    <td>{{ $row['actual_break_out'] }}</td>
                    <td>{{ $row['actual_end'] }}</td>
                    <td class="f-sen">{{ $row['actual_scheduled_hours'] }}</td>
                    <td class="daily-group-start">
                        <span class="daily-view">{{ $row['shift_start'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="shift_start" value="{{ $row['shift_start'] }}" form="{{ $formId }}" data-original="{{ $row['shift_start'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['shift_leave'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="shift_leave" value="{{ $row['shift_leave'] }}" form="{{ $formId }}" data-original="{{ $row['shift_leave'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['shift_break_out'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="shift_break_out" value="{{ $row['shift_break_out'] }}" form="{{ $formId }}" data-original="{{ $row['shift_break_out'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['shift_end'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="shift_end" value="{{ $row['shift_end'] }}" form="{{ $formId }}" data-original="{{ $row['shift_end'] }}">
                    </td>
                    <td class="f-sen">{{ $row['shift_scheduled_hours'] }}</td>
                    <td class="daily-group-start">
                        <span class="daily-view">{{ $row['change_start'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="change_start" value="{{ $row['change_start'] }}" form="{{ $formId }}" data-original="{{ $row['change_start'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['change_leave'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="change_leave" value="{{ $row['change_leave'] }}" form="{{ $formId }}" data-original="{{ $row['change_leave'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['change_break_out'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="change_break_out" value="{{ $row['change_break_out'] }}" form="{{ $formId }}" data-original="{{ $row['change_break_out'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['change_end'] }}</span>
                        <input class="daily-edit daily-edit-input" type="text" name="change_end" value="{{ $row['change_end'] }}" form="{{ $formId }}" data-original="{{ $row['change_end'] }}">
                    </td>
                    <td @class(['daily-value-alert'=> $isChangeScheduledOver || ($row['is_rest_scheduled_mismatch'] ?? '0') === '1', 'daily-value-under'=> $isChangeScheduledUnder])>
                        <span class="daily-view">{{ $row['change_scheduled'] }}</span>
                        <input class="daily-edit daily-edit-input daily-edit-input-num" type="text" name="change_scheduled" value="{{ $row['change_scheduled'] }}" form="{{ $formId }}" data-original="{{ $row['change_scheduled'] }}">
                    </td>
                    <td>
                        <span class="daily-view">{{ $row['overtime'] }}</span>
                        <input class="daily-edit daily-edit-input daily-edit-input-num" type="text" step="0.01" name="overtime" value="{{ $row['overtime'] }}" form="{{ $formId }}" data-original="{{ $row['overtime'] }}">
                    </td>
                    <td class="f-sen">
                        <span class="daily-view">{{ $row['night_overtime'] }}</span>
                        <input class="daily-edit daily-edit-input daily-edit-input-num" type="text" step="0.01" name="night_overtime" value="{{ $row['night_overtime'] }}" form="{{ $formId }}" data-original="{{ $row['night_overtime'] }}">
                    </td>
                    <td class="f-sen daily-group-start daily-work-store-col">
                        <span class="daily-view">{{ $row['work_store'] }}</span>
                        <select class="daily-edit daily-edit-input daily-edit-input-store" name="work_store" form="{{ $formId }}" data-original="{{ $row['work_store'] }}">
                            <option value="">--</option>
                            @foreach (($storeOptions ?? []) as $storeOption)
                            <option value="{{ $storeOption['value'] }}" @selected($row['work_store']===$storeOption['value'])>{{ $storeOption['label'] }}</option>
                            @endforeach
                        </select>
                    </td>
                    <td class="daily-note-first daily-note-cell" title="{{ $row['timecard_note'] }}" ondblclick="openDailyNoteEditor(this)">
                        <span class="daily-view daily-note-text">{{ $row['timecard_note'] }}</span>
                        <textarea class="daily-note-textarea" name="timecard_note" form="{{ $formId }}" data-original="{{ $row['timecard_note'] }}">{{ $row['timecard_note'] }}</textarea>
                    </td>
                    <td>
                        {{-- 表示用 --}}
                        <span class="daily-view">
                            <input type="checkbox" disabled {{ !empty($row['is_returned']) ? 'checked' : '' }}>
                        </span>

                        {{-- 編集用 --}}
                        <input type="hidden" name="is_returned" value="0" form="{{ $formId }}">
                        <input class="daily-edit"
                            type="checkbox"
                            name="is_returned"
                            value="1"
                            form="{{ $formId }}"
                            {{ !empty($row['is_returned']) ? 'checked' : '' }}>
                    </td>
                    <td class="daily-note-cell f-sen" title="{{ $row['return_note'] }}" ondblclick="openDailyNoteEditor(this)">
                        <span class="daily-view daily-note-text">{{ $row['return_note'] }}</span>
                        <textarea class="daily-note-textarea" name="return_note" form="{{ $formId }}" data-original="{{ $row['return_note'] }}">{{ $row['return_note'] }}</textarea>
                    </td>

                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if (!empty($weeklySummary))
    <section class="attendance-weekly-summary" aria-label="週別勤務時間">
        <h3 class="daily-summary-title">週別勤務時間（日曜〜土曜）</h3>
        <div class="attendance-weekly-list">
            @foreach ($weeklySummary as $week)
            <div class="attendance-weekly-card">
                <div class="daily-summary-label">{{ \Carbon\Carbon::parse($week['start'])->format('n/j') }}〜{{ \Carbon\Carbon::parse($week['end'])->format('n/j') }}</div>
                <div class="daily-summary-value">{{ number_format($week['hours'], 2) }}時間</div>
                @if ($week['over_40'] > 0)
                <div class="attendance-weekly-excess">40h超 ＋{{ number_format($week['over_40'], 2) }}h</div>
                @endif
            </div>
            @endforeach
        </div>
    </section>
    @endif
    <script>
        function openDailyNoteEditor(cell) {
            const row = cell.closest('.attendance-daily-row');
            if (!row) {
                return;
            }

            row.classList.add('is-editing');
            cell.classList.add('note-editing');

            const textarea = cell.querySelector('.daily-note-textarea');
            if (textarea) {
                textarea.focus();
                textarea.setSelectionRange(textarea.value.length, textarea.value.length);
            }
        }

        document.querySelectorAll('.attendance-daily-row').forEach((row) => {
            const editButton = row.querySelector('[data-action="edit"]');
            const cancelButton = row.querySelector('[data-action="cancel"]');
            const fields = row.querySelectorAll('[data-original]');
            const noteCells = row.querySelectorAll('.daily-note-cell');

            if (editButton) {
                editButton.addEventListener('click', () => row.classList.add('is-editing'));
            }

            if (cancelButton) {
                cancelButton.addEventListener('click', () => {
                    fields.forEach((field) => {
                        field.value = field.dataset.original ?? '';
                    });
                    noteCells.forEach((cell) => cell.classList.remove('note-editing'));
                    row.classList.remove('is-editing');
                });
            }

            // 要確認：休出/法出は実働時間をchange_scheduled（シフト変更側）から計算するため、
            // ここの時間欄(category_time/work_type_time)は使われない。入れても計算に
            // 反映されず紛らわしいので、休出/法出を選んでいる間はグレーアウトする（2026-08-17）。
            const categorySelect = row.querySelector('.daily-edit-input-category');
            const categoryTimeInput = row.querySelector('.daily-edit-input-num[name="category_time"]');
            if (categorySelect && categoryTimeInput) {
                const unusedCategories = ["休出", "法出"];
                const syncCategoryTimeLock = () => {
                    categoryTimeInput.disabled = unusedCategories.includes(categorySelect.value);
                };
                categorySelect.addEventListener('change', syncCategoryTimeLock);
                syncCategoryTimeLock();
            }

            // 変更実績の時刻を直したら、変更所定を計算し直して入力欄に反映する。
            // 以前は表示用に自動計算された値がそのまま<input>に入って送信されるため、
            // 打刻を間違えた日（退勤を20時のつもりで2時と入力→14時間）を後から直しても
            // change_scheduledには14が保存されたままになり、手で入れ直すしかなかった
            // （2026-10-13、ユーザー報告）。時刻を触ったら常に再計算する方針
            // （手で別の値にしたい場合は、時刻を触った後に入力欄を直せば従来どおり優先される）。
            const changeTimeInputs = [
                row.querySelector('.daily-edit-input[name="change_start"]'),
                row.querySelector('.daily-edit-input[name="change_leave"]'),
                row.querySelector('.daily-edit-input[name="change_break_out"]'),
                row.querySelector('.daily-edit-input[name="change_end"]'),
            ];
            // シフト側の時刻も対象にする。変更実績が無い日は表示側がシフトから所定を出すため、
            // シフトを消したのに変更所定が残ると「休みなのに所定8時間」が焼き付く
            // （2026-10-14、休日のシフトを消したら消す前の8が保存された件）。
            const shiftTimeInputs = [
                row.querySelector('.daily-edit-input[name="shift_start"]'),
                row.querySelector('.daily-edit-input[name="shift_leave"]'),
                row.querySelector('.daily-edit-input[name="shift_break_out"]'),
                row.querySelector('.daily-edit-input[name="shift_end"]'),
            ];
            const changeScheduledInput = row.querySelector('.daily-edit-input-num[name="change_scheduled"]');

            if (changeScheduledInput && changeTimeInputs.every((input) => input !== null) && shiftTimeInputs.every((input) => input !== null)) {
                // 計算式は App\Support\AttendanceTime::scheduledHours() と揃える。
                // 始業〜退出 + 入出〜終業。退出/入出のどちらかが欠けていれば始業〜終業のみ。
                const parseMinutes = (value) => {
                    const text = String(value ?? '').trim();
                    if (text === '') return null;

                    if (/^\d+(\.\d+)?$/.test(text)) {
                        const numeric = Number(text);
                        if (numeric === 0) return null;
                        if (numeric <= 24) return Math.round(numeric * 60);
                    }

                    const parts = text.split(':');
                    if (parts.length >= 2) {
                        const h = Number(parts[0]);
                        const m = Number(parts[1]);
                        if (!Number.isNaN(h) && !Number.isNaN(m)) {
                            if (h === 0 && m === 0) return null;
                            return (h * 60) + m;
                        }
                    }

                    const digits = text.replace(/\D+/g, '');
                    if (/^\d{3,4}$/.test(digits)) {
                        const h = Number(digits.slice(0, digits.length - 2));
                        const m = Number(digits.slice(-2));
                        if (h === 0 && m === 0) return null;
                        return (h * 60) + m;
                    }

                    return null;
                };

                const minutesBetween = (start, end) => {
                    let to = end;
                    if (to < start) to += 24 * 60;
                    return Math.max(0, to - start);
                };

                const scheduledHours = (inputs) => {
                    const [start, leave, breakOut, end] = inputs.map((input) => parseMinutes(input.value));
                    if (start === null || end === null) {
                        return null;
                    }

                    const minutes = (leave !== null && breakOut !== null)
                        ? minutesBetween(start, leave) + minutesBetween(breakOut, end)
                        : minutesBetween(start, end);

                    return minutes / 60;
                };

                // 参照する時刻の優先順位は表示側（AttendanceV2DailyTableItemBuilder）と揃える。
                // 変更実績があればそれ、無ければシフトから出す。どちらも空なら空欄にする。
                const recalcChangeScheduled = () => {
                    const hasChangeTime = changeTimeInputs.some((input) => parseMinutes(input.value) !== null);
                    const hours = hasChangeTime ? scheduledHours(changeTimeInputs) : scheduledHours(shiftTimeInputs);

                    if (hours === null) {
                        changeScheduledInput.value = '';
                        return;
                    }

                    changeScheduledInput.value = Math.abs(hours - Math.round(hours)) < 0.0001
                        ? String(Math.round(hours))
                        : String(Math.round(hours * 100) / 100);
                };

                [...changeTimeInputs, ...shiftTimeInputs].forEach((input) => {
                    input.addEventListener('input', recalcChangeScheduled);
                    input.addEventListener('change', recalcChangeScheduled);
                });
            }
        });
    </script>
    @else
    <div class="daily-empty">
        <div class="daily-empty-title">日別データが見つかりません</div>
        <p class="daily-empty-text">
            該当スタッフの対象月データが見つかりませんでした。
        </p>
    </div>

    @endif
</div>
@endif
