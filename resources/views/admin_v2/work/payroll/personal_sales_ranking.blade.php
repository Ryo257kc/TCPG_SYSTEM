<!DOCTYPE html>
<html lang="ja">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $year }}年度 半期個人売上ランキング</title>
    <link rel="stylesheet" href="{{ asset('css/admin_v2/app-frame.css') }}">
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 20px;
            color: #172238;
            background: #e5e7eb;
            font-family: "Yu Gothic", Meiryo, sans-serif;
        }

        .toolbar {
            padding: 16px;
            border: var(--admin-card-border);
            background: var(--admin-surface-bg);
            border-radius: 8px;
            margin-bottom: 20px;
        }

        form {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
        }

        input,
        select,
        button {
            font: inherit;
            padding: 6px 10px;
        }

        input {
            width: 100px;
        }

        .sheet-scroll {
            overflow-x: auto;
        }

        .sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 0 auto;
            padding: 10mm;
            background: #fff;
            box-shadow: 0 2px 10px #0002;
        }

        h1 {
            font-size: 20px;
            text-align: center;
            margin: 0 0 14px;
        }

        .meta {
            display: flex;
            justify-content: space-between;
            font-size: 14px;
            margin-bottom: 8px;
        }

        table {
            border-collapse: collapse;
            width: 100%;
            font-size: 16px;
            table-layout: fixed;
        }

        th,
        td {
            padding: 7px 5px;
            border: 1px solid #a6b5c8;
            text-align: right;
            font-variant-numeric: tabular-nums;
        }

        th {
            background: #e4edf8;
        }

        .name {
            text-align: left;
            width: 20%;
        }

        .division { width: 10%; text-align: center; font-size: 12px; }

        .no {
            width: 6%;
            text-align: center;
        }

        .total {
            font-weight: bold;
            background: #edf2f8;
            width: 13%;
        }

        tfoot {
            font-weight: bold;
        }

        .note {
            font-size: 11px;
            color: #526078;
            margin-top: 10px;
        }

        @page {
            size: A4 portrait;
            margin: 10mm;
        }

        @media print {
            body {
                margin: 0;
                background: #fff;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .toolbar {
                display: none;
            }

            .sheet-scroll {
                overflow: visible;
            }

            .sheet {
                width: auto;
                min-height: 0;
                padding: 0;
                box-shadow: none;
            }

            tr {
                break-inside: avoid;
            }

            thead {
                display: table-header-group;
            }
        }
    </style>
</head>

<body>
    <div class="toolbar">
        <form method="get" action="{{ route('admin.payroll.personal-sales-ranking') }}">
            <label>年度 <input type="number" name="year" value="{{ $year }}" min="2000" max="2098" required></label>
            <label>期間 <select name="half">
                    <option value="first" @selected($half==='first' )>上期（4〜9月）</option>
                    <option value="second" @selected($half==='second' )>下期（10〜翌3月）</option>
                </select></label>
            <button type="submit">表示</button>
            <button type="button" onclick="window.print()">印刷・PDF保存</button>
        </form>
    </div>
    <div class="sheet-scroll">
        <main class="sheet">
            <h1>半期個人売上ランキング</h1>
            <div class="meta"><span>{{ $year }}年{{ $half === 'first' ? '4月〜9月' : '10月〜'.($year + 1).'年3月' }}</span><span>単位：千円（未満切捨）</span></div>
            @php $money = static fn($value): string => number_format((int) ((float) $value / 1000)); @endphp
            <table>
                <thead>
                    <tr>
                        <th class="no">No</th>
                        <th class="name">名前</th><th class="division">区分</th>@foreach($ranking['months'] as $month)<th>{{ $month['label'] }}</th>@endforeach<th class="total">半期合計</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($ranking['rows'] as $row)
                    <tr>
                        <td class="no">{{ $loop->iteration }}</td>
                        <td class="name">{{ $row['staff_name'] !== '' ? $row['staff_name'] : $row['staff_id'] }}</td><td class="division">{{ match($row['division'] ?? '') { '正社員' => '社員', '業務委託' => '委託', '' => '—', default => $row['division'] } }}</td>@foreach($ranking['months'] as $month)<td>{{ $money($row['months'][$month['key']] ?? 0) }}</td>@endforeach<td class="total">{{ $money($row['total']) }}</td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="10" style="text-align:center">対象期間の売上データがありません。</td>
                    </tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="3" class="name">合計</th>@foreach($ranking['months'] as $month)<td>{{ $money($ranking['totals'][$month['key']]) }}</td>@endforeach<td class="total">{{ $money($ranking['total']) }}</td>
                    </tr>
                </tfoot>
            </table>
            <!-- <p class="note">店舗の保険・自費売上と訪問売上の合計です。売上月で集計し、各月の千円未満を切り捨ててから合計しています。半期合計の高い順に表示しています。</p> -->
        </main>
    </div>
</body>

</html>
