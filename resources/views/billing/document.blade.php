{{--
    A Banij invoice or receipt, as an A4 PDF (App\Domain\Billing\Documents\BillingPdf).

    Laid out with tables and floats only: the PDF engine has no flexbox or grid.
    Every value is escaped, and every figure is the server's own formatted
    amount — nothing is added up here.

    @var array<string, mixed> $document  App\Domain\Billing\Documents\BillingDocument
--}}
@php
    $issuer = $document['issuer'];
    $customer = $document['customer'];
    $accent = $issuer['accent'];

    // A pale wash of the accent for headings and the details band.
    [$r, $g, $b] = sscanf($accent, '#%02x%02x%02x') ?: [234, 122, 48];
    $tint = sprintf('#%02x%02x%02x', (int) round($r + (255 - $r) * 0.9), (int) round($g + (255 - $g) * 0.9), (int) round($b + (255 - $b) * 0.9));

    $tones = [
        'paid' => ['#15803d', '#dcfce7'],
        'due' => ['#b45309', '#fef3c7'],
        'refunded' => ['#475569', '#e2e8f0'],
        'test' => ['#b91c1c', '#fee2e2'],
    ];
    [$toneText, $toneBg] = $tones[$document['status']['tone']] ?? $tones['paid'];

    // A plain path: dompdf does not decode %20, and these file names have spaces.
    $font = fn (string $style) => 'file://'.public_path("fonts/Li Ador Noirrit {$style}.ttf");

    $registrations = array_filter([
        $issuer['bin'] ? __('package.document.bin').': '.$issuer['bin'] : null,
        $issuer['tin'] ? __('package.document.tin').': '.$issuer['tin'] : null,
        $issuer['trade_licence'] ? __('package.document.trade_licence').': '.$issuer['trade_licence'] : null,
    ]);

    // Two short lines rather than a stack, so the head stays compact.
    $contactLine = implode('  ·  ', array_filter([$issuer['phone'], $issuer['email']]));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $document['title'] }} {{ $document['number'] }}</title>
    <style>
        @font-face { font-family: 'Noirrit'; font-weight: normal; font-style: normal; src: url('{{ $font('Regular') }}') format('truetype'); }
        @font-face { font-family: 'Noirrit'; font-weight: bold; font-style: normal; src: url('{{ $font('Bold') }}') format('truetype'); }

        @page { margin: 0; }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 0;
            font-family: 'Noirrit', 'DejaVu Sans', sans-serif;
            font-size: 9pt;
            line-height: 1.2;
            color: #1f2329;
        }

        .page { padding: 28px 44px 90px; }
        .band { height: 8px; background: {{ $accent }}; }

        table { width: 100%; border-collapse: separate; border-spacing: 0; }
        td, th { vertical-align: top; padding: 0; border: 0; }

        .muted { color: #6b7280; }
        .mono { font-family: 'DejaVu Sans Mono', monospace; font-size: 8pt; font-weight: normal; }
        .right { text-align: right; }
        .label {
            font-size: 7.5pt;
            font-weight: bold;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            color: {{ $accent }};
            margin-bottom: 5px;
        }

        .logo { max-height: 46px; max-width: 200px; }
        .doc-title { font-size: 26pt; font-weight: bold; letter-spacing: 3px; color: #111827; line-height: 1; }
        .doc-number { margin-top: 6px; font-size: 10pt; color: #374151; }
        .status {
            display: inline-block;
            margin-top: 8px;
            padding: 3px 12px;
            border-radius: 10px;
            font-size: 8pt;
            font-weight: bold;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: {{ $toneText }};
            background: {{ $toneBg }};
        }

        .rule { height: 1px; background: #e5e7eb; margin: 16px 0; }

        .registrations {
            margin-top: 14px;
            padding: 6px 10px;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            font-size: 8pt;
            color: #374151;
        }

        .party-name { font-size: 11.5pt; font-weight: bold; color: #111827; }
        .party-sub { color: #4b5563; }
        .party-line { color: #4b5563; margin-top: 1px; }

        .details { background: {{ $tint }}; border-radius: 8px; padding: 9px 14px; margin-top: 16px; }
        .details td { width: 33.33%; padding: 4px 8px 4px 0; }
        .details .k { font-size: 7.5pt; text-transform: uppercase; letter-spacing: .8px; color: #6b7280; }
        .details .v { font-weight: bold; color: #111827; }
        .details .v.mono { font-weight: normal; }

        .lines-head { margin-top: 18px; background: #1f2329; border-radius: 4px; }
        .lines-head th {
            text-align: left;
            font-size: 7.5pt;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #ffffff;
            padding: 7px 12px;
        }
        .lines-head th.right { text-align: right; }
        .lines td { padding: 7px 12px; border-bottom: 1px solid #eef0f3; }
        .lines tr.alt td { background: #fafafa; }
        .lines td.n { color: #9ca3af; }
        .deduction { color: #15803d; }

        .summary { margin-top: 12px; }
        .total td { padding: 5px 12px; }
        .total.grand { background: {{ $accent }}; border-radius: 4px; margin: 2px 0; }
        .total.grand td {
            color: #ffffff;
            font-weight: bold;
            font-size: 12pt;
            padding: 8px 12px;
        }

        .stamp {
            display: inline-block;
            margin-top: 10px;
            padding: 5px 14px;
            border: 3px solid {{ $toneText }};
            border-radius: 6px;
            color: {{ $toneText }};
            font-size: 18pt;
            font-weight: bold;
            letter-spacing: 4px;
            text-transform: uppercase;
            transform: rotate(-8deg);
        }

        .sub-table { margin-top: 6px; }
        .sub-table td { padding: 5px 12px; border-bottom: 1px solid #eef0f3; font-size: 8.5pt; }

        .note {
            margin-top: 12px;
            padding: 8px 14px;
            border-left: 3px solid {{ $accent }};
            background: #f9fafb;
            color: #374151;
            font-size: 8.5pt;
        }

        .watermark {
            position: fixed;
            top: 46%;
            left: 0;
            width: 100%;
            text-align: center;
            font-size: 64pt;
            font-weight: bold;
            letter-spacing: 6px;
            color: #fdeaea;
            transform: rotate(-30deg);
            z-index: -1;
        }

        .footer {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            padding: 14px 44px 18px;
            border-top: 1px solid #e5e7eb;
            font-size: 7.5pt;
            color: #6b7280;
            text-align: center;
        }
        .footer strong { color: #374151; }
    </style>
</head>
<body>
    @if ($document['is_sandbox'])
        <div class="watermark">{{ __('package.document.test_watermark') }}</div>
    @endif

    <div class="footer">
        <div>
            <strong>{{ $issuer['legal_name'] }}</strong>@if ($issuer['trading_as']) · {{ __('package.document.trading_as', ['name' => $issuer['trading_as']]) }}@endif
            @if ($registrations) · {{ implode(' · ', $registrations) }}@endif
        </div>
        <div style="margin-top: 3px;">{{ __('package.document.computer_generated') }}</div>
    </div>

    <div class="band"></div>

    <div class="page">
        {{-- Head: who is billing, and what this is. --}}
        <table>
            <tr>
                <td style="width: 55%;">
                    @if ($issuer['logo'])
                        <img class="logo" src="{{ $issuer['logo'] }}" alt="{{ $issuer['trading_name'] }}">
                    @else
                        <div class="doc-title" style="font-size: 18pt; letter-spacing: 1px;">{{ $issuer['trading_name'] }}</div>
                    @endif
                </td>
                <td class="right" style="width: 45%;">
                    <div class="doc-title">{{ mb_strtoupper($document['title']) }}</div>
                    <div class="doc-number mono">{{ $document['number'] }}</div>
                    <div class="status">{{ $document['status']['label'] }}</div>
                </td>
            </tr>
        </table>

        <div class="rule"></div>

        {{-- From and to. --}}
        <table>
            <tr>
                <td style="width: 50%; padding-right: 24px;">
                    <div class="label">{{ __('package.document.from') }}</div>
                    <div class="party-name">{{ $issuer['legal_name'] }}</div>
                    @if ($issuer['trading_as'])
                        <div class="party-sub">{{ __('package.document.trading_as', ['name' => $issuer['trading_as']]) }}</div>
                    @endif
                    @if ($issuer['address'])
                        <div class="party-line">{!! nl2br(e($issuer['address'])) !!}</div>
                    @endif
                    @if ($contactLine !== '')
                        <div class="party-line">{{ $contactLine }}</div>
                    @endif
                    @if ($issuer['website'])
                        <div class="party-line">{{ $issuer['website'] }}</div>
                    @endif
                </td>
                <td style="width: 50%;">
                    <div class="label">{{ $document['kind'] === 'receipt' ? __('package.document.received_from') : __('package.document.billed_to') }}</div>
                    <div class="party-name">{{ $customer['name'] }}</div>
                    @if ($customer['contact'])
                        <div class="party-sub">{{ __('package.document.attention', ['name' => $customer['contact']]) }}</div>
                    @endif
                    @foreach ($customer['address'] as $line)
                        <div class="party-line">{{ $line }}</div>
                    @endforeach
                    @if ($customer['phone'])
                        <div class="party-line">{{ __('package.document.phone') }}: {{ $customer['phone'] }}</div>
                    @endif
                    @if ($customer['email'])
                        <div class="party-line">{{ __('package.document.email') }}: {{ $customer['email'] }}</div>
                    @endif
                </td>
            </tr>
        </table>

        @if ($registrations)
            <div class="registrations">{{ implode('   ·   ', $registrations) }}</div>
        @endif

        {{-- The facts of the document, three to a row. --}}
        <div class="details">
            <table>
                @foreach (array_chunk($document['details'], 3) as $row)
                    <tr>
                        @foreach ($row as $detail)
                            <td>
                                <div class="k">{{ $detail['label'] }}</div>
                                <div class="v {{ $detail['mono'] ? 'mono' : '' }}">{{ $detail['value'] }}</div>
                            </td>
                        @endforeach
                        @for ($i = count($row); $i < 3; $i++)
                            <td></td>
                        @endfor
                    </tr>
                @endforeach
            </table>
        </div>

        {{--
            What it was for. The header is its own table with the colour on the
            table, not the cells: cell backgrounds leave hairline seams in PDF
            viewers.
        --}}
        <table class="lines-head">
            <tr>
                <th class="n" width="34">#</th>
                <th>{{ __('package.document.item') }}</th>
                <th class="amount right" width="150">{{ __('package.document.amount') }}</th>
            </tr>
        </table>
        <table class="lines">
            @foreach ($document['lines'] as $index => $line)
                <tr class="{{ $index % 2 === 1 ? 'alt' : '' }}">
                    <td class="n" width="34">{{ $index + 1 }}</td>
                    <td>{{ $line['label'] }}</td>
                    <td class="amount right {{ $line['deduction'] ? 'deduction' : '' }}" width="150">{{ $line['value'] }}</td>
                </tr>
            @endforeach
        </table>

        {{-- Totals on the right; a stamp on the left once it is settled. --}}
        <table class="summary">
            <tr>
                <td style="width: 50%;">
                    @if (in_array($document['status']['tone'], ['paid', 'refunded', 'test'], true))
                        <div class="stamp">{{ $document['status']['label'] }}</div>
                    @endif
                </td>
                <td style="width: 50%;">
                    @foreach ($document['totals'] as $total)
                        {{-- One table a row, so the grand total's colour sits on the table. --}}
                        <table class="total {{ $total['grand'] ? 'grand' : '' }}">
                            <tr>
                                <td>{{ $total['label'] }}</td>
                                <td class="right">{{ $total['value'] }}</td>
                            </tr>
                        </table>
                    @endforeach
                </td>
            </tr>
        </table>

        @if ($document['tax'])
            <div class="label" style="margin-top: 14px;">{{ __('package.document.tax_breakdown') }}</div>
            <table class="sub-table">
                @foreach ($document['tax'] as $charge)
                    <tr>
                        <td>{{ $charge['label'] }}</td>
                        <td class="right">{{ $charge['value'] }}</td>
                    </tr>
                @endforeach
            </table>
        @endif

        @if ($document['refunds'])
            <div class="label" style="margin-top: 14px;">{{ __('package.document.refunds') }}</div>
            <table class="sub-table">
                @foreach ($document['refunds'] as $refund)
                    <tr>
                        <td>{{ $refund['label'] }}</td>
                        <td class="right">{{ $refund['value'] }}</td>
                    </tr>
                @endforeach
            </table>
        @endif

        @foreach ($document['notes'] as $note)
            <div class="note">{{ $note }}</div>
        @endforeach

        @if ($issuer['document_note'])
            <div class="note">{!! nl2br(e($issuer['document_note'])) !!}</div>
        @endif

        {{-- A test payment confirms nothing, so it gets no "received in full" line. --}}
        @unless ($document['is_sandbox'])
            <p class="muted" style="margin-top: 16px; font-size: 8.5pt;">
                {{ $document['kind'] === 'receipt' ? __('package.document.thanks_receipt') : __('package.document.thanks_invoice') }}
            </p>
        @endunless
    </div>
</body>
</html>
