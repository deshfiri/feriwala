{{--
    The invoice or receipt itself, shared by the PDF (billing.document) and the
    print page (billing.print): same parts, same order, same words as the
    screen's resources/js/components/billing-document.tsx. Every value is
    escaped, and every figure is the server's own formatted amount — nothing is
    added up here.

    @var array<string, mixed> $document  App\Domain\Billing\Documents\BillingDocument
--}}
@php
    $issuer = $document['issuer'];
    $customer = $document['customer'];

    $registrations = array_filter([
        $issuer['bin'] ? __('package.document.bin').' '.$issuer['bin'] : null,
        $issuer['tin'] ? __('package.document.tin').' '.$issuer['tin'] : null,
        $issuer['trade_licence'] ? __('package.document.trade_licence').' '.$issuer['trade_licence'] : null,
    ]);

    $contactLine = implode('  ·  ', array_filter([$issuer['phone'], $issuer['email'], $issuer['website']]));

    $notes = array_merge($document['notes'], $issuer['document_note'] ? [$issuer['document_note']] : []);
@endphp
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
