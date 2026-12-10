{{--
    A Banij invoice or receipt as a US Letter PDF (App\Domain\Billing\Documents\BillingPdf).

    The paper twin of resources/js/components/billing-document.tsx: same parts,
    same order, same words. Laid out with tables only, because the PDF engine
    has no flexbox or grid. Every value is escaped, and every figure is the
    server's own formatted amount — nothing is added up here.

    Long documents run onto more pages by themselves: the lines' heading
    repeats on each page, a line never splits across two, the totals stay in
    one piece, and the footer carries "Page x of y".

    @var array<string, mixed> $document  App\Domain\Billing\Documents\BillingDocument
--}}
@php
    $issuer = $document['issuer'];
    $customer = $document['customer'];
    $accent = $issuer['accent'];

    // Washes of the accent: the lines' heading, and the totals box.
    [$r, $g, $b] = sscanf($accent, '#%02x%02x%02x') ?: [202, 99, 48];
    $mix = fn (float $white) => sprintf('#%02x%02x%02x', (int) round($r + (255 - $r) * $white), (int) round($g + (255 - $g) * $white), (int) round($b + (255 - $b) * $white));
    $tint = $mix(0.92);
    $edge = $mix(0.72);

    $tones = [
        'paid' => ['#15803d', '#dcfce7'],
        'due' => ['#b45309', '#fef3c7'],
        'refunded' => ['#475569', '#e2e8f0'],
        'test' => ['#b91c1c', '#fee2e2'],
    ];
    [$toneText, $toneBg] = $tones[$document['status']['tone']] ?? $tones['paid'];

    $font = fn (string $file) => 'file://'.resource_path(App\Domain\Billing\Documents\BillingPdf::FONTS.'/'.$file);

    $registrations = array_filter([
        $issuer['bin'] ? __('package.document.bin').' '.$issuer['bin'] : null,
        $issuer['tin'] ? __('package.document.tin').' '.$issuer['tin'] : null,
        $issuer['trade_licence'] ? __('package.document.trade_licence').' '.$issuer['trade_licence'] : null,
    ]);

    $contactLine = implode('  ·  ', array_filter([$issuer['phone'], $issuer['email'], $issuer['website']]));

    $notes = array_merge($document['notes'], $issuer['document_note'] ? [$issuer['document_note']] : []);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $document['title'] }} {{ $document['number'] }}</title>
    <style>
        @font-face { font-family: 'Poppins'; font-weight: normal; font-style: normal; src: url('{{ $font('Poppins-Regular.ttf') }}') format('truetype'); }
        @font-face { font-family: 'Poppins'; font-weight: bold; font-style: normal; src: url('{{ $font('Poppins-SemiBold.ttf') }}') format('truetype'); }
        @font-face { font-family: 'Poppins Medium'; font-weight: normal; font-style: normal; src: url('{{ $font('Poppins-Medium.ttf') }}') format('truetype'); }

        /* US Letter; the bottom margin holds the footer. */
        @page { size: 8.5in 11in; margin: 0.5in 0.55in 0.85in; }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: 'Poppins', 'DejaVu Sans', sans-serif;
            font-size: 8.5pt;
            line-height: 1.15;
            color: #1f2937;
        }

        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; padding: 0; }

        .muted { color: #6b7280; }
        .right { text-align: right; }
        .medium { font-family: 'Poppins Medium', 'Poppins', sans-serif; }
        .mono { font-family: 'Poppins Medium', 'Poppins', sans-serif; font-weight: normal; letter-spacing: 0.2px; }
        .label {
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 6.5pt;
            letter-spacing: 0.9px;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .key {
            font-size: 6.5pt;
            letter-spacing: 0.7px;
            text-transform: uppercase;
            color: #6b7280;
        }

        /* Head */
        .logo { height: 34px; max-width: 170px; margin-bottom: 8px; }
        .issuer-name { font-size: 10pt; font-weight: bold; color: #111827; }
        .issuer-line { font-size: 7.5pt; color: #4b5563; }
        .doc-title {
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 19pt;
            letter-spacing: 1.5px;
            line-height: 1.1;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .doc-number { margin-top: 4px; font-size: 8.5pt; color: #111827; }
        .status {
            display: inline-block;
            margin-top: 7px;
            padding: 2px 9px;
            border-radius: 9px;
            font-size: 6.5pt;
            font-weight: bold;
            letter-spacing: 0.9px;
            text-transform: uppercase;
            color: {{ $toneText }};
            background: {{ $toneBg }};
        }

        /* Key facts */
        .meta {
            margin-top: 16px;
            padding: 8px 12px;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            background: #f9fafb;
        }
        .meta td { width: 25%; padding-right: 10px; }
        .meta .value { margin-top: 1px; font-size: 8.5pt; font-weight: bold; color: #111827; }
        .meta .value.mono { font-weight: normal; }

        /* Parties */
        .parties { margin-top: 16px; }
        .party-name { margin-top: 3px; font-size: 10pt; font-weight: bold; color: #111827; }
        .party-line { color: #4b5563; }
        .details { border-left: 1px solid #e5e7eb; padding-left: 16px; }
        .details td { padding: 1px 0; }
        .details td.k { width: 36%; color: #6b7280; }
        .details td.v { color: #111827; }

        /* Lines */
        .lines { margin-top: 16px; }
        .lines th {
            background: {{ $tint }};
            border-bottom: 1px solid {{ $edge }};
            padding: 6px 8px;
            text-align: left;
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 6.5pt;
            font-weight: normal;
            letter-spacing: 0.9px;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .lines th.right { text-align: right; }
        .lines td { padding: 4px 8px; border-bottom: 1px solid #eef0f3; }
        .lines td.n { width: 26px; color: #9ca3af; }
        .lines td.amount { width: 120px; text-align: right; }
        .lines thead { display: table-header-group; }
        .lines tr { page-break-inside: avoid; }
        .deduction { color: #15803d; }

        /* Words and totals */
        .summary { margin-top: 12px; page-break-inside: avoid; }
        .words { padding-right: 24px; }
        .words .text { margin-top: 3px; color: #111827; }
        .totals {
            border: 1px solid {{ $edge }};
            border-radius: 6px;
            background: {{ $tint }};
            padding: 6px 12px;
        }
        .totals td { padding: 2px 0; }
        .totals tr.grand td { padding: 5px 0 4px; vertical-align: middle; border-top: 1px solid {{ $edge }}; }
        .totals tr.grand.first td { border-top: 0; padding-top: 2px; }
        .totals tr.grand td.k { font-weight: bold; color: #111827; }
        .totals tr.grand td.v { font-size: 13pt; font-weight: bold; color: #111827; }
        .totals .code { font-size: 7pt; font-weight: normal; color: #6b7280; }
        .totals tr.after td { color: #4b5563; }
        .totals tr.after.first td { padding-top: 6px; border-top: 1px solid {{ $edge }}; }

        /* Smaller tables: tax, refunds */
        .section { margin-top: 14px; page-break-inside: avoid; }
        .small { margin-top: 4px; }
        .small td, .small th { padding: 4px 8px; border-bottom: 1px solid #eef0f3; font-size: 7.5pt; }
        .small th { text-align: left; font-weight: normal; color: #6b7280; font-size: 6.5pt; letter-spacing: 0.7px; text-transform: uppercase; }
        .small th.right { text-align: right; }

        .note {
            margin-top: 10px;
            padding: 6px 10px;
            border-left: 2px solid {{ $accent }};
            background: #f9fafb;
            color: #374151;
            font-size: 7.5pt;
            page-break-inside: avoid;
        }

        .thanks { margin-top: 14px; color: #4b5563; }

        .watermark {
            position: fixed;
            top: 3.6in;
            left: 0;
            width: 100%;
            text-align: center;
            font-size: 58pt;
            font-weight: bold;
            letter-spacing: 6px;
            color: #fbe3e3;
            transform: rotate(-30deg);
        }

        /* Footer, in the bottom margin of every page. */
        .footer {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -0.55in;
            height: 0.4in;
            padding-top: 6px;
            border-top: 1px solid #e5e7eb;
            font-size: 6.5pt;
            color: #6b7280;
        }
        .footer strong { color: #374151; font-weight: bold; }
    </style>
</head>
<body>
    @if ($document['is_sandbox'])
        <div class="watermark">{{ __('package.document.test_watermark') }}</div>
    @endif

    <div class="footer">
        <table>
            <tr>
                <td style="width: 65%;">
                    <div>
                        @if ($issuer['trading_as'])
                            <strong>{{ __('package.document.brand_of', ['brand' => $issuer['trading_as'], 'company' => $issuer['legal_name']]) }}</strong>
                        @else
                            <strong>{{ $issuer['legal_name'] }}</strong>
                        @endif
                    </div>
                    <div>{{ __('package.document.computer_generated') }}</div>
                </td>
                <td class="right" style="width: 35%;">
                    <div>{{ __('package.document.generated_at', ['at' => $document['generated_at']]) }}</div>
                    {{-- "Page x of y" is drawn here by BillingPdf once the pages are counted. --}}
                    <div>&nbsp;</div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Head: who issued it, and what it is. --}}
    <table>
        <tr>
            <td style="width: 60%;">
                @if ($issuer['logo'])
                    <img class="logo" src="{{ $issuer['logo'] }}" alt="{{ $issuer['trading_name'] }}">
                @endif
                <div class="issuer-name">{{ $issuer['legal_name'] }}</div>
                @if ($issuer['trading_as'])
                    <div class="issuer-line">{{ __('package.document.trading_as', ['name' => $issuer['trading_as']]) }}</div>
                @endif
                @if ($issuer['address'])
                    <div class="issuer-line">{!! nl2br(e($issuer['address'])) !!}</div>
                @endif
                @if ($contactLine !== '')
                    <div class="issuer-line">{{ $contactLine }}</div>
                @endif
                @if ($registrations)
                    <div class="issuer-line">{{ implode('  ·  ', $registrations) }}</div>
                @endif
            </td>
            <td class="right" style="width: 40%;">
                <div class="doc-title">{{ $document['title'] }}</div>
                <div class="doc-number"><span class="muted">{{ $document['number_label'] }}</span> <span class="medium">{{ $document['number'] }}</span></div>
                <div class="status">{{ $document['status']['label'] }}</div>
            </td>
        </tr>
    </table>

    {{-- The key facts, four across. --}}
    <div class="meta">
        <table>
            <tr>
                @foreach ($document['meta'] as $fact)
                    <td>
                        <div class="key">{{ $fact['label'] }}</div>
                        <div class="value {{ $fact['mono'] ? 'mono' : '' }}">{{ $fact['value'] }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
    </div>

    {{-- Who it is for, and the rest of the details. --}}
    <table class="parties">
        <tr>
            <td style="width: 52%; padding-right: 16px;">
                <div class="label">{{ $document['customer_label'] }}</div>
                <div class="party-name">{{ $customer['name'] }}</div>
                @if ($customer['contact'])
                    <div class="party-line">{{ __('package.document.attention', ['name' => $customer['contact']]) }}</div>
                @endif
                @foreach ($customer['address'] as $line)
                    <div class="party-line">{{ $line }}</div>
                @endforeach
                @if ($customer['phone'])
                    <div class="party-line">{{ $customer['phone'] }}</div>
                @endif
                @if ($customer['email'])
                    <div class="party-line">{{ $customer['email'] }}</div>
                @endif
            </td>
            <td style="width: 48%;" class="details">
                <div class="label" style="margin-bottom: 3px;">{{ __('package.document.details') }}</div>
                <table>
                    @foreach ($document['details'] as $detail)
                        <tr>
                            <td class="k">{{ $detail['label'] }}</td>
                            <td class="v {{ $detail['mono'] ? 'mono' : '' }}">{{ $detail['value'] }}</td>
                        </tr>
                    @endforeach
                </table>
            </td>
        </tr>
    </table>

    {{-- What it was for. --}}
    <table class="lines">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('package.document.item') }}</th>
                <th class="right">{{ __('package.document.amount_in', ['currency' => $document['currency']]) }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($document['lines'] as $index => $line)
                <tr>
                    <td class="n">{{ $index + 1 }}</td>
                    <td>{{ $line['label'] }}</td>
                    <td class="amount {{ $line['deduction'] ? 'deduction' : '' }}">{{ $line['value'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- The total in words beside the totals. --}}
    <table class="summary">
        <tr>
            <td style="width: 56%;" class="words">
                <div class="label">{{ __('package.document.amount_in_words') }}</div>
                <div class="text">{{ $document['amount_in_words'] }}</div>
            </td>
            <td style="width: 44%;">
                <div class="totals">
                    <table>
                        @php $afterGrand = false; $firstAfter = true; @endphp
                        @foreach ($document['totals'] as $index => $total)
                            @if ($total['grand'])
                                <tr class="grand {{ $index === 0 ? 'first' : '' }}">
                                    <td class="k">{{ $total['label'] }}</td>
                                    <td class="v right"><span class="code">{{ $document['currency'] }}</span> {{ $total['value'] }}</td>
                                </tr>
                                @php $afterGrand = true; @endphp
                            @else
                                <tr class="{{ $afterGrand ? 'after'.($firstAfter ? ' first' : '') : '' }}">
                                    <td class="k">{{ $total['label'] }}</td>
                                    <td class="v right">{{ $total['value'] }}</td>
                                </tr>
                                @php if ($afterGrand) { $firstAfter = false; } @endphp
                            @endif
                        @endforeach
                    </table>
                </div>
            </td>
        </tr>
    </table>

    @if ($document['tax'])
        <div class="section">
            <div class="label">{{ __('package.document.tax_breakdown') }}</div>
            <table class="small">
                <tr>
                    <th>{{ __('package.document.tax') }}</th>
                    <th class="right">{{ __('package.document.taxable_value') }}</th>
                    <th class="right">{{ __('package.document.tax_amount') }}</th>
                </tr>
                @foreach ($document['tax'] as $charge)
                    <tr>
                        <td>{{ $charge['label'] }}</td>
                        <td class="right">{{ $charge['base'] }}</td>
                        <td class="right">{{ $charge['value'] }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @if ($document['refunds'])
        <div class="section">
            <div class="label">{{ __('package.document.refunds') }}</div>
            <table class="small">
                @foreach ($document['refunds'] as $refund)
                    <tr>
                        <td>{{ $refund['label'] }}</td>
                        <td class="right">{{ $refund['value'] }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @foreach ($notes as $note)
        <div class="note">{!! nl2br(e($note)) !!}</div>
    @endforeach

    @if ($document['thanks'])
        <div class="thanks">{{ $document['thanks'] }}</div>
    @endif
</body>
</html>
