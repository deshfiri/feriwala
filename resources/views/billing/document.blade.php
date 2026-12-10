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

        /* US Letter; the bottom margin holds the one-line footer. Kept tight so a page holds as many lines as it can. */
        @page { size: 8.5in 11in; margin: 0.4in 0.5in 0.6in; }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: 'Poppins', 'DejaVu Sans', sans-serif;
            font-size: 7.5pt;
            line-height: 1.1;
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
            font-size: 5.5pt;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .key {
            font-size: 5.5pt;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            color: #6b7280;
        }

        /* Head */
        .logo { height: 22px; max-width: 120px; margin-bottom: 3px; }
        .issuer-name { font-size: 8.5pt; font-weight: bold; color: #111827; }
        .issuer-line { font-size: 6.5pt; color: #4b5563; }
        .doc-title {
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 14pt;
            letter-spacing: 1.2px;
            line-height: 1;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .doc-number { margin-top: 2px; font-size: 7.5pt; color: #111827; }
        .status {
            display: inline-block;
            margin-top: 3px;
            padding: 1px 7px;
            border-radius: 7px;
            font-size: 5.5pt;
            font-weight: bold;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: {{ $toneText }};
            background: {{ $toneBg }};
        }

        /* Key facts */
        .meta {
            margin-top: 8px;
            padding: 4px 9px;
            border: 1px solid #e5e7eb;
            border-radius: 5px;
            background: #f9fafb;
        }
        .meta td { width: 25%; padding-right: 8px; }
        .meta .value { font-size: 7.5pt; font-weight: bold; color: #111827; }
        .meta .value.mono { font-weight: normal; }

        /* Parties */
        .parties { margin-top: 8px; }
        .party-name { margin-top: 1px; font-size: 8pt; font-weight: bold; color: #111827; }
        .party-line { font-size: 7pt; color: #4b5563; }
        .details { border-left: 1px solid #e5e7eb; padding-left: 12px; }
        .details td { padding: 0; font-size: 7pt; }
        .details td.k { width: 36%; color: #6b7280; }
        .details td.v { color: #111827; }

        /* Lines */
        .lines { margin-top: 8px; }
        .lines th {
            background: {{ $tint }};
            border-bottom: 1px solid {{ $edge }};
            padding: 3px 6px;
            text-align: left;
            font-family: 'Poppins Medium', 'Poppins', sans-serif;
            font-size: 5.5pt;
            font-weight: normal;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            color: {{ $accent }};
        }
        .lines th.right { text-align: right; }
        .lines td { padding: 1.5px 6px; border-bottom: 1px solid #f1f3f5; font-size: 7pt; }
        .lines td.n { width: 22px; color: #9ca3af; }
        .lines td.amount { width: 110px; text-align: right; }
        .lines thead { display: table-header-group; }
        .lines tr { page-break-inside: avoid; }
        .deduction { color: #15803d; }

        /* Words and totals */
        .summary { margin-top: 6px; page-break-inside: avoid; }
        .words { padding-right: 18px; }
        .words .text { margin-top: 1px; color: #111827; }
        .totals {
            border: 1px solid {{ $edge }};
            border-radius: 5px;
            background: {{ $tint }};
            padding: 3px 9px;
        }
        .totals td { padding: 0.5px 0; font-size: 7pt; }
        .totals tr.grand td { padding: 2px 0; vertical-align: middle; border-top: 1px solid {{ $edge }}; }
        .totals tr.grand.first td { border-top: 0; padding-top: 0; }
        .totals tr.grand td.k { font-size: 7.5pt; font-weight: bold; color: #111827; }
        .totals tr.grand td.v { font-size: 10pt; font-weight: bold; color: #111827; }
        .totals .code { font-size: 6pt; font-weight: normal; color: #6b7280; }
        .totals tr.after td { color: #4b5563; }
        .totals tr.after.first td { padding-top: 2px; border-top: 1px solid {{ $edge }}; }

        /* Smaller tables: tax, refunds */
        .section { margin-top: 6px; page-break-inside: avoid; }
        .small { margin-top: 2px; }
        .small td, .small th { padding: 1.5px 6px; border-bottom: 1px solid #f1f3f5; font-size: 6.5pt; }
        .small th { text-align: left; font-weight: normal; color: #6b7280; font-size: 5.5pt; letter-spacing: 0.6px; text-transform: uppercase; }
        .small th.right { text-align: right; }

        .note {
            margin-top: 4px;
            padding: 2px 8px;
            border-left: 2px solid {{ $accent }};
            background: #f9fafb;
            color: #374151;
            font-size: 6.5pt;
            page-break-inside: avoid;
        }

        .thanks { margin-top: 6px; font-size: 7pt; color: #4b5563; }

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

        /* Footer: one line in the bottom margin of every page. */
        .footer {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -0.38in;
            height: 0.24in;
            padding-top: 3px;
            border-top: 1px solid #e5e7eb;
            font-size: 5.5pt;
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
                <td style="width: 66%;">
                    @if ($issuer['trading_as'])
                        <strong>{{ __('package.document.brand_of', ['brand' => $issuer['trading_as'], 'company' => $issuer['legal_name']]) }}</strong>
                    @else
                        <strong>{{ $issuer['legal_name'] }}</strong>
                    @endif
                    &nbsp;·&nbsp; {{ __('package.document.computer_generated') }}
                </td>
                {{-- "Generated … · Page x of y" is drawn here by BillingPdf once the pages are counted. --}}
                <td class="right" style="width: 34%;">&nbsp;</td>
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
                @if ($issuer['trading_as'] || $issuer['address'])
                    <div class="issuer-line">{{ implode('  ·  ', array_filter([$issuer['trading_as'] ? __('package.document.trading_as', ['name' => $issuer['trading_as']]) : null, $issuer['address'] ? preg_replace('/\s*\R\s*/', ', ', $issuer['address']) : null])) }}</div>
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
            <td style="width: 52%; padding-right: 12px;">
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
                <div class="label" style="margin-bottom: 1px;">{{ __('package.document.details') }}</div>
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
