<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>勤怠票 {{ $month }} {{ $staff['staff_name'] ?? '' }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: "Yu Gothic", Meiryo, sans-serif; color: #111; margin: 20px; font-size: 12px; background: #e5e7eb; }
        .sheet-scroll { overflow-x: auto; padding-bottom: 16px; }
        .sheet { width: 210mm; min-height: 297mm; padding: 8mm; margin: 0 auto; background: #fff; box-shadow: 0 2px 10px #0002; font-size: 10px; }
        .toolbar { padding: 16px; background: #edf2f8; border: 2px solid #b8c9df; border-radius: 8px; margin-bottom: 20px; }
        form { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
        button, input, select { font: inherit; padding: 6px; }
        h1 { text-align: center; margin: 0 0 10px; font-size: 20px; }
        .identity { display: flex; justify-content: space-between; gap: 12px; margin: 3mm 0; font-size: 11px; }
        table { border-collapse: collapse; width: 100%; table-layout: fixed; }
        th, td { border: 1px solid #666; padding: .6mm 0; text-align: center; height: 6.3mm; white-space: nowrap; }
        th { background: #e9edf2; font-weight: normal; }
        .holiday td { background: #e3e3e3; }
        .date { width: 10%; }
        .category { width: 7%; }
        .totals { display: flex; justify-content: space-between; gap: 8px; border-bottom: 1px solid #666; padding: 6px 0; }
        .summary { width: 75%; margin: 8px auto 0; }
        .summary th, .summary td { height: 6mm; }
        @page { size: A4 portrait; margin: 8mm; }
        @media print {
            body { margin: 0; background: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .toolbar { display: none; }
            .sheet-scroll { overflow: visible; padding: 0; }
            .sheet { width: auto; min-height: 0; padding: 0; margin: 0; box-shadow: none; }
            table { break-inside: avoid; }
            tr { break-inside: avoid; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <form method="get" action="{{ route('admin.attendance.print') }}">
            <label>対象月 <input type="month" name="month" value="{{ $month }}" required onchange="this.form.querySelector('[name=staff_id]').value=''; this.form.submit();"></label>
            <label>スタッフ <select name="staff_id" required>
                <option value="">選択してください</option>
                @foreach($staffs as $option)
                <option value="{{ $option['staff_id'] }}" @selected($staffId === $option['staff_id'])>{{ $option['staff_id'] }} {{ $option['staff_name'] }}</option>
                @endforeach
            </select></label>
            <button type="submit">プレビュー</button>
            @if($staff)<button type="button" onclick="window.print()">印刷・PDF保存</button>@endif
        </form>
        <p>PDFは印刷画面で「PDFに保存」を選択してください。勤怠未作成月は、会社カレンダーを基に休日以外を欠勤として表示します。データの登録は行いません。</p>
    </div>
    @if($staff)
    <div class="sheet-scroll"><main class="sheet">
    <h1>{{ str_replace('-', '年', $month) }}月 勤怠票</h1>
    <div class="identity"><span>{{ $staff['company_name'] }}　{{ $staff['store_name'] }}</span><span>氏名：{{ $staff['staff_name'] }}（{{ $staff['staff_id'] }}）</span></div>
    <table>
        <thead>
            <tr><th rowspan="2" class="date">日付</th><th rowspan="2" class="category">区分</th><th colspan="5">シフト</th><th colspan="6">変更実績</th></tr>
            <tr>
                <th>始業</th><th>退出</th><th>入出</th><th>終業</th><th>所定</th>
                <th>始業</th><th>退出</th><th>入出</th><th>終業</th><th>残業</th><th>所定</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $row)
            <tr @class(['holiday' => ($row['is_holiday'] ?? '0') === '1'])>
                <td>{{ $row['date_label'] ?? '' }}</td>
                <td>{{ ($row['attendance_category'] ?? '') !== '' ? $row['attendance_category'] : ($row['holiday_category'] ?? '') }}</td>
                <td>{{ $row['shift_start'] ?? '' }}</td><td>{{ $row['shift_leave'] ?? '' }}</td><td>{{ $row['shift_break_out'] ?? '' }}</td><td>{{ $row['shift_end'] ?? '' }}</td><td>{{ $row['shift_scheduled_hours'] ?? '' }}</td>
                <td>{{ $row['change_start'] ?? '' }}</td><td>{{ $row['change_leave'] ?? '' }}</td><td>{{ $row['change_break_out'] ?? '' }}</td><td>{{ $row['change_end'] ?? '' }}</td><td>{{ $row['overtime'] ?? '' }}</td><td>{{ $row['change_scheduled'] ?? '' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @php
        $number = static fn($value): string => \App\Support\AttendanceTime::formatNumber($value ?? 0);
    @endphp
    <div class="totals">
        <span>予定 {{ $shiftDays }}日勤務　{{ $number($summary['shift_scheduled_total']) }}時間</span>
        <span>出勤 {{ $number($summary['work_days']) }}日　実働 {{ $number($summary['change_scheduled_total']) }}時間</span>
        <span>時間外 {{ $number($summary['overtime_total']) }}時間</span>
    </div>
    <table class="summary">
        <tbody>
            <tr><th>有給休暇</th><td>{{ $number($summary['paid_leave_days']) }}日</td><th>欠勤日数</th><td>{{ $number($summary['absence_days']) }}日</td></tr>
            <tr><th>振休</th><td>{{ $substituteDays }}日</td><th>遅刻・早退</th><td>{{ $number($summary['late_early_days']) }}回 ／ {{ $number($summary['late_early_time']) }}時間</td></tr>
            <tr><th>休日出勤</th><td>{{ $number($summary['holiday_work_days']) }}日</td><th>休出時間</th><td>{{ $number($summary['holiday_work_time']) }}時間</td></tr>
        </tbody>
    </table>
    </main></div>
    @endif
</body>
</html>
