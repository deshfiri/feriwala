{{--
    Order invoices, one per page, ready to print and to pack with: who sells,
    who buys, what, and what the courier collects. A store order is the
    Partner's: their logo, address and contact head a clean page, the courier's
    logo shows when a courier carries it, and it ends "Powered by" Banij with a
    computer-generated note (no signature). Any other order (wholesale) is
    Banij's and keeps its own layout. Every value is escaped; the
    barcode is geometry only (App\Support\Barcode\Code128) and scans back as the
    order reference at the scan station.

    @var string $size  letter (US Letter, the default) | a4
    @var list<array<string, mixed>> $invoices
    @var list<string> $missing
    @var string $title
    @var bool $autoprint
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <style>
        @php($banglaFaces = collect([400 => 'Regular', 700 => 'Bold'])->filter(fn (string $style) => is_file(public_path("fonts/Li Ador Noirrit {$style}.ttf"))))
        @foreach ($banglaFaces as $weight => $style)
        @font-face {
            font-family: 'Li Ador Noirrit';
            src: url('{{ asset('fonts/'.rawurlencode("Li Ador Noirrit {$style}.ttf")) }}') format('truetype');
            font-weight: {{ $weight }};
            font-style: normal;
            font-display: block;
            unicode-range: U+0964-0965, U+0980-09FF, U+200C-200D, U+25CC;
        }
        @endforeach

        @page { size: {{ $size === 'a4' ? 'A4' : 'letter' }}; margin: 10mm; }

        *, *::before, *::after { box-sizing: border-box; }

        html, body { margin: 0; padding: 0; background: #fff; color: #111; }

        body {
            font-family: Arial, Helvetica, 'Li Ador Noirrit', 'Noto Sans Bengali', sans-serif;
            font-size: 10pt;
            line-height: 1.35;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .invoice { break-after: page; page-break-after: always; }
        .invoice:last-of-type { break-after: auto; page-break-after: auto; }

        .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; border-bottom: 2px solid #111; padding-bottom: 8px; }
        .brand { display: flex; align-items: flex-start; gap: 10px; }
        .brand__logo { max-height: 0.8in; max-width: 1.6in; object-fit: contain; }
        .seller { font-size: 1.5em; font-weight: 700; }
        .powered { display: flex; align-items: center; justify-content: center; gap: 6px; margin-top: 6px; font-size: .9em; }
        .powered__logo { height: 0.22in; max-width: 1in; object-fit: contain; }
        .muted { color: #555; }
        .title { font-size: 1.15em; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
        .barcode { text-align: right; }
        .barcode svg { display: block; margin-left: auto; }
        .mono { font-family: 'Courier New', monospace; }

        .parties { display: flex; gap: 16px; margin: 10px 0; }
        .parties > div { flex: 1; }
        .label { font-size: .8em; text-transform: uppercase; letter-spacing: .05em; color: #555; margin-bottom: 2px; }

        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th, td { padding: 5px 6px; border-bottom: 1px solid #ddd; text-align: left; vertical-align: top; }
        th { font-size: .8em; text-transform: uppercase; letter-spacing: .04em; color: #555; border-bottom: 1px solid #111; }
        .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }

        .summary { display: flex; justify-content: space-between; gap: 16px; margin-top: 10px; }
        .totals { min-width: 45%; }
        .totals div { display: flex; justify-content: space-between; padding: 2px 0; }
        .totals .grand { font-weight: 700; font-size: 1.15em; border-top: 2px solid #111; margin-top: 4px; padding-top: 4px; }
        .collect { border: 2px solid #111; padding: 6px 10px; font-weight: 700; font-size: 1.1em; display: inline-block; margin-top: 6px; }
        .note { border: 1px dashed #999; padding: 6px 8px; margin-top: 10px; }
        .foot { margin-top: 14px; font-size: .85em; color: #555; text-align: center; }

        /* The store order's invoice (the Partner's own paperwork). */
        @php($pageHeight = $size === 'a4' ? '277mm' : '9.2in')
        .sinv { display: flex; flex-direction: column; min-height: {{ $pageHeight }}; color: #1c1917; }
        .sinv-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 18px; padding-bottom: 14px; border-bottom: 1px solid #d6d3d1; }
        .sinv-brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .sinv-brand__logo { max-height: 0.85in; max-width: 1.7in; object-fit: contain; }
        .sinv-brand__name { font-size: 1.45em; font-weight: 700; line-height: 1.2; }
        .sinv-brand__line { color: #57534e; font-size: .9em; margin-top: 2px; }
        .sinv-doc { text-align: right; flex: none; }
        .sinv-doc__title { font-size: 1.6em; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
        .sinv-doc svg { display: block; margin: 6px 0 2px auto; }
        .sinv-doc dl { display: grid; grid-template-columns: auto auto; gap: 1px 10px; margin: 6px 0 0; justify-content: end; font-size: .88em; }
        .sinv-doc dt { color: #78716c; text-align: right; }
        .sinv-doc dd { margin: 0; font-weight: 600; text-align: right; }
        .sinv-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(0, 1fr)); gap: 10px; margin: 16px 0 12px; }
        .sinv-card { border: 1px solid #e7e5e4; border-radius: 8px; padding: 10px 12px; background: #fafaf9; min-width: 0; }
        .sinv-card__title { font-size: .72em; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #78716c; margin-bottom: 4px; }
        .sinv-card__strong { font-weight: 700; }
        .sinv-card__row { display: flex; justify-content: space-between; gap: 8px; font-size: .92em; }
        .sinv-card__row span:first-child { color: #78716c; }
        .sinv-courier { display: block; height: 0.3in; width: auto; max-width: 1.4in; object-fit: contain; margin-bottom: 6px; }
        .sinv-due { margin-top: 6px; padding: 4px 8px; border: 1.5px solid #1c1917; border-radius: 6px; display: flex; justify-content: space-between; font-weight: 700; }
        .sinv-table { width: 100%; border-collapse: collapse; }
        .sinv-table th { font-size: .74em; text-transform: uppercase; letter-spacing: .08em; color: #78716c; text-align: left; padding: 8px 8px; border-bottom: 1.5px solid #1c1917; }
        .sinv-table th.num { text-align: right; }
        .sinv-table td { padding: 9px 8px; border-bottom: 1px solid #e7e5e4; vertical-align: top; }
        .sinv-table tbody tr:nth-child(even) td { background: #fafaf9; }
        .sinv-summary { display: flex; justify-content: space-between; align-items: flex-start; gap: 18px; margin-top: 14px; }
        .sinv-note { flex: 1; font-size: .92em; color: #44403c; border-left: 3px solid #d6d3d1; padding: 2px 10px; }
        .sinv-totals { min-width: 42%; margin-left: auto; }
        .sinv-totals div { display: flex; justify-content: space-between; padding: 3px 0; }
        .sinv-totals .sinv-grand { margin-top: 6px; padding: 8px 10px; border-radius: 6px; background: #1c1917; color: #fff; font-weight: 700; font-size: 1.12em; }
        .sinv-foot { margin-top: auto; padding-top: 14px; border-top: 1px solid #d6d3d1; text-align: center; font-size: .85em; color: #57534e; }
        .sinv-foot__computer { margin-top: 3px; font-style: italic; }
        .sinv-foot .powered { margin-top: 8px; color: #44403c; }

        @media screen {
            body { background: #f5f5f4; padding: 0 0 32px; }
            .invoice { background: #fff; width: {{ $size === 'a4' ? '210mm' : '8.5in' }}; min-height: {{ $size === 'a4' ? '297mm' : '11in' }}; margin: 0 auto 20px; padding: 10mm; border-radius: 10px; border: 1px solid #e7e5e4; box-shadow: 0 1px 3px rgba(28,25,23,.06), 0 8px 24px rgba(28,25,23,.06); }
        }

    </style>
</head>
<body>
    @php($paperNames = ['letter' => 'Letter', 'a4' => 'A4'])
    @include('print.panel', [
        'panelTitle' => trans_choice('orders.invoice.count', count($invoices), ['count' => count($invoices)]),
        'panelItem' => '.invoice',
        'panelSizeLabel' => __('print.panel.paper'),
        'panelSizes' => array_map(fn (string $paper) => [
            'label' => $paperNames[$paper] ?? strtoupper($paper),
            'url' => request()->fullUrlWithQuery(['size' => $paper, 'autoprint' => null]),
            'active' => $paper === $size,
        ], array_keys($paperNames)),
        'panelHint' => __('print.panel.hint_invoice', ['paper' => $paperNames[$size] ?? strtoupper($size)]),
        'panelMissing' => $missing === [] ? null : __('orders.invoice.missing', ['references' => implode(', ', $missing)]),
        'panelSwitch' => ($labelsUrl ?? null) === null ? null : ['label' => __('print.panel.to_labels'), 'url' => $labelsUrl],
    ])

    @foreach ($invoices as $invoice)
        @if ($invoice['seller']['kind'] === 'store')
        <section class="invoice sinv" data-reference="{{ $invoice['reference'] }}">
            <header class="sinv-head">
                <div class="sinv-brand brand" data-brand="store">
                    @if ($invoice['seller']['logo'])
                        <img class="sinv-brand__logo" src="{{ $invoice['seller']['logo'] }}" alt="{{ $invoice['seller']['name'] }}">
                    @endif
                    <div>
                        <div class="sinv-brand__name seller">{{ $invoice['seller']['name'] }}</div>
                        @if ($invoice['seller']['address'])
                            <div class="sinv-brand__line">{{ $invoice['seller']['address'] }}</div>
                        @endif
                        @php($contact = array_filter([$invoice['seller']['phone'], $invoice['seller']['email'], $invoice['seller']['website']]))
                        @if ($contact !== [])
                            <div class="sinv-brand__line">{{ implode(' · ', $contact) }}</div>
                        @endif
                    </div>
                </div>
                <div class="sinv-doc">
                    <div class="sinv-doc__title">{{ __('orders.invoice.title') }}</div>
                    @if ($invoice['barcode_svg'])
                        {!! $invoice['barcode_svg'] !!}
                    @endif
                    <dl>
                        @if ($invoice['invoice_number'])
                            <dt>{{ __('orders.invoice.number') }}</dt><dd class="mono">{{ $invoice['invoice_number'] }}</dd>
                        @endif
                        <dt>{{ __('orders.invoice.order') }}</dt><dd class="mono">{{ $invoice['reference'] }}</dd>
                        @if ($invoice['storefront_reference'])
                            <dt>{{ __('orders.invoice.shop_order') }}</dt><dd class="mono">{{ $invoice['storefront_reference'] }}</dd>
                        @endif
                        <dt>{{ __('orders.invoice.date') }}</dt><dd>{{ $invoice['placed_at'] }}</dd>
                    </dl>
                </div>
            </header>

            <div class="sinv-cards">
                <div class="sinv-card">
                    <div class="sinv-card__title">{{ __('orders.invoice.ship_to') }}</div>
                    <div class="sinv-card__strong">{{ $invoice['customer']['business_name'] ?? $invoice['customer']['name'] ?? '—' }}</div>
                    @if ($invoice['customer']['business_name'] && $invoice['customer']['name'])
                        <div>{{ $invoice['customer']['name'] }}</div>
                    @endif
                    @if ($invoice['customer']['phone'])
                        <div>{{ $invoice['customer']['phone'] }}</div>
                    @endif
                    @foreach ($invoice['customer']['address'] as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                </div>

                <div class="sinv-card">
                    <div class="sinv-card__title">{{ __('orders.invoice.payment') }}</div>
                    <div class="sinv-card__row"><span>{{ __('orders.invoice.method') }}</span><span>{{ $invoice['payment_method'] ? __('orders.admin.payment_methods.'.$invoice['payment_method']) : '—' }}</span></div>
                    @if ($invoice['payment'])
                        <div class="sinv-card__row"><span>{{ __('orders.invoice.status') }}</span><span>{{ __('orders.payment_states.'.$invoice['payment']) }}@if ($invoice['paid_in_part']) · {{ $invoice['paid_in_part'] }}@endif</span></div>
                    @endif
                    @if ($invoice['collect'])
                        <div class="sinv-due collect"><span>{{ __('orders.invoice.amount_due') }}</span><span class="num">{{ $invoice['collect'] }}</span></div>
                    @endif
                </div>

                @if ($invoice['courier'])
                    <div class="sinv-card" data-field="courier">
                        <div class="sinv-card__title">{{ __('orders.invoice.delivery') }}</div>
                        @if ($invoice['courier']['logo'])
                            <img class="sinv-courier" src="{{ $invoice['courier']['logo'] }}" alt="{{ $invoice['courier']['name'] }}">
                        @else
                            <div class="sinv-card__strong">{{ $invoice['courier']['name'] }}</div>
                        @endif
                        @if ($invoice['courier']['tracking'])
                            <div class="sinv-card__row"><span>{{ __('orders.invoice.tracking_id') }}</span><span class="mono">{{ $invoice['courier']['tracking'] }}</span></div>
                        @endif
                        @if ($invoice['courier']['consignment'])
                            <div class="sinv-card__row"><span>{{ __('orders.invoice.consignment_id') }}</span><span class="mono">{{ $invoice['courier']['consignment'] }}</span></div>
                        @endif
                    </div>
                @endif
            </div>

            <table class="sinv-table">
                <thead>
                    <tr>
                        <th>{{ __('orders.invoice.item') }}</th>
                        <th>{{ __('orders.invoice.sku') }}</th>
                        <th class="num">{{ __('orders.invoice.quantity') }}</th>
                        <th class="num">{{ __('orders.invoice.unit_price') }}</th>
                        <th class="num">{{ __('orders.invoice.line_total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice['lines'] as $line)
                        <tr>
                            <td>{{ $line['name'] }}@if ($line['variant'])<div class="muted">{{ $line['variant'] }}</div>@endif</td>
                            <td class="mono">{{ $line['sku'] }}</td>
                            <td class="num">{{ $line['quantity'] }}</td>
                            <td class="num">{{ $line['unit_price'] }}</td>
                            <td class="num">{{ $line['total'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="sinv-summary">
                <div class="sinv-note">
                    <div class="muted">{{ trans_choice('orders.invoice.items', $invoice['item_count'], ['count' => $invoice['item_count']]) }}</div>
                    @if ($invoice['customer_note'])
                        <div style="margin-top: 4px"><strong>{{ __('orders.invoice.customer_note') }}:</strong> {{ $invoice['customer_note'] }}</div>
                    @endif
                </div>
                <div class="sinv-totals">
                    @foreach ($invoice['totals'] as $key => $amount)
                        <div><span>{{ __('orders.invoice.totals.'.$key) }}</span><span class="num">{{ $amount }}</span></div>
                    @endforeach
                    @if ($invoice['extra_charge'])
                        <div><span>{{ $invoice['extra_charge']['label'] }}</span><span class="num">{{ $invoice['extra_charge']['amount'] }}</span></div>
                    @endif
                    <div class="sinv-grand"><span>{{ __('orders.invoice.totals.total') }}</span><span class="num">{{ $invoice['total'] }}</span></div>
                </div>
            </div>

            <footer class="sinv-foot foot">
                <div>{{ __('orders.invoice.thanks') }}</div>
                <div class="sinv-foot__computer" data-field="computer-generated">{{ __('orders.invoice.computer_generated') }}</div>
                @if ($invoice['powered_by'])
                    <div class="powered" data-field="powered-by">
                        <span>{{ __('orders.invoice.powered_by') }}</span>
                        @if ($invoice['powered_by']['logo'])
                            <img class="powered__logo" src="{{ $invoice['powered_by']['logo'] }}" alt="{{ $invoice['powered_by']['name'] }}">
                        @else
                            <strong>{{ $invoice['powered_by']['name'] }}</strong>
                        @endif
                    </div>
                @endif
            </footer>
        </section>
        @else
        <section class="invoice" data-reference="{{ $invoice['reference'] }}">
            <div class="head">
                <div class="brand" data-brand="{{ $invoice['seller']['kind'] }}">
                    @if ($invoice['seller']['logo'])
                        <img class="brand__logo" src="{{ $invoice['seller']['logo'] }}" alt="{{ $invoice['seller']['name'] }}">
                    @endif
                    <div>
                        <div class="seller">{{ $invoice['seller']['name'] }}</div>
                        @if ($invoice['seller']['trading_as'] ?? null)
                            <div class="muted">{{ __('package.document.trading_as', ['name' => $invoice['seller']['trading_as']]) }}</div>
                        @endif
                        @if ($invoice['seller']['address'])
                            <div class="muted">{{ $invoice['seller']['address'] }}</div>
                        @endif
                        @php($contact = array_filter([$invoice['seller']['phone'], $invoice['seller']['email'], $invoice['seller']['website']]))
                        @if ($contact !== [])
                            <div class="muted">{{ implode(' · ', $contact) }}</div>
                        @endif
                        <div class="title" style="margin-top: 6px">{{ __('orders.invoice.title') }}</div>
                    </div>
                </div>
                <div class="barcode">
                    @if ($invoice['barcode_svg'])
                        {!! $invoice['barcode_svg'] !!}
                    @endif
                    <div class="mono">{{ $invoice['reference'] }}</div>
                    @if ($invoice['invoice_number'])
                        <div class="muted">{{ __('orders.invoice.number') }}: <span class="mono">{{ $invoice['invoice_number'] }}</span></div>
                    @endif
                    @if ($invoice['storefront_reference'])
                        <div class="muted">{{ __('orders.invoice.shop_order') }}: <span class="mono">{{ $invoice['storefront_reference'] }}</span></div>
                    @endif
                    <div class="muted">{{ $invoice['placed_at'] }}</div>
                </div>
            </div>

            <div class="parties">
                <div>
                    <div class="label">{{ __('orders.invoice.bill_to') }}</div>
                    <div><strong>{{ $invoice['customer']['business_name'] ?? $invoice['customer']['name'] ?? '—' }}</strong></div>
                    @if ($invoice['customer']['business_name'] && $invoice['customer']['name'])
                        <div>{{ $invoice['customer']['name'] }}</div>
                    @endif
                    @if ($invoice['customer']['phone'])
                        <div>{{ $invoice['customer']['phone'] }}</div>
                    @endif
                    @foreach ($invoice['customer']['address'] as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                </div>
                <div>
                    <div class="label">{{ __('orders.invoice.payment') }}</div>
                    <div>
                        {{ $invoice['payment_method'] ? __('orders.admin.payment_methods.'.$invoice['payment_method']) : '—' }}
                        @if ($invoice['payment'])
                            · {{ __('orders.payment_states.'.$invoice['payment']) }}@if ($invoice['paid_in_part']) · {{ $invoice['paid_in_part'] }}@endif
                        @endif
                    </div>
                    @if ($invoice['courier'])
                        <div class="label" style="margin-top: 6px">{{ __('orders.invoice.courier') }}</div>
                        <div>{{ $invoice['courier']['name'] }}@if ($invoice['courier']['tracking']) · <span class="mono">{{ $invoice['courier']['tracking'] }}</span>@endif</div>
                    @endif
                </div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th>{{ __('orders.invoice.item') }}</th>
                        <th>{{ __('orders.invoice.sku') }}</th>
                        <th class="num">{{ __('orders.invoice.quantity') }}</th>
                        <th class="num">{{ __('orders.invoice.unit_price') }}</th>
                        <th class="num">{{ __('orders.invoice.line_total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice['lines'] as $line)
                        <tr>
                            <td>{{ $line['name'] }}@if ($line['variant'])<div class="muted">{{ $line['variant'] }}</div>@endif</td>
                            <td class="mono">{{ $line['sku'] }}</td>
                            <td class="num">{{ $line['quantity'] }}</td>
                            <td class="num">{{ $line['unit_price'] }}</td>
                            <td class="num">{{ $line['total'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="summary">
                <div>
                    <div class="muted">{{ trans_choice('orders.invoice.items', $invoice['item_count'], ['count' => $invoice['item_count']]) }}</div>
                    @if ($invoice['collect'])
                        <div class="collect">{{ __('orders.invoice.collect', ['amount' => $invoice['collect']]) }}</div>
                    @endif
                </div>
                <div class="totals">
                    @foreach ($invoice['totals'] as $key => $amount)
                        <div><span>{{ __('orders.invoice.totals.'.$key) }}</span><span class="num">{{ $amount }}</span></div>
                    @endforeach
                    @if ($invoice['extra_charge'])
                        <div><span>{{ $invoice['extra_charge']['label'] }}</span><span class="num">{{ $invoice['extra_charge']['amount'] }}</span></div>
                    @endif
                    @if ($invoice['platform_fee'])
                        <div><span>{{ $invoice['platform_fee']['label'] }}</span><span class="num">{{ $invoice['platform_fee']['amount'] }}</span></div>
                    @endif
                    <div class="grand"><span>{{ __('orders.invoice.totals.total') }}</span><span class="num">{{ $invoice['total'] }}</span></div>
                </div>
            </div>

            @if ($invoice['customer_note'])
                <div class="note"><strong>{{ __('orders.invoice.customer_note') }}:</strong> {{ $invoice['customer_note'] }}</div>
            @endif

            <div class="foot">
                <div>{{ __('orders.invoice.thanks') }}</div>
                @if ($invoice['powered_by'])
                    <div class="powered" data-field="powered-by">
                        <span>{{ __('orders.invoice.powered_by') }}</span>
                        @if ($invoice['powered_by']['logo'])
                            <img class="powered__logo" src="{{ $invoice['powered_by']['logo'] }}" alt="{{ $invoice['powered_by']['name'] }}">
                        @else
                            <strong>{{ $invoice['powered_by']['name'] }}</strong>
                        @endif
                    </div>
                @endif
            </div>
        </section>
        @endif
    @endforeach

    @if ($autoprint)
        <script>
            window.addEventListener('load', function () { window.print(); });
        </script>
    @endif
</body>
</html>
