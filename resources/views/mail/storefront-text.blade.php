{{-- The plain-text copy of resources/views/mail/storefront.blade.php, in the shop's name only (D53). --}}
@php($t = fn (string $key, array $replace = []) => __('messaging.storefront_mail.'.$key, $replace, $lang ?? null))
{{ $brand['name'] }}

@if (! empty($badge)){{ $badge['label'] }}

@endif
@if (! empty($greeting)){{ $greeting }}

@endif
@foreach ($introLines as $line)
{{ $line }}

@endforeach
@if (! empty($code)){{ $code }}

@endif
@isset($actionText){{ $actionText }}: {{ $actionUrl }}

@endisset
@if (! empty($summary))
{{ $t('items') }}
@foreach ($summary['lines'] as $line)
- {{ $line['name'] }}@if ($line['variant']) ({{ $line['variant'] }})@endif × {{ $line['quantity'] }}: {{ $line['total'] }}
@endforeach
@foreach ($summary['totals'] as $total)
{{ $t('totals.'.$total['label']) }}: {{ $total['value'] }}
@endforeach

@if (! empty($summary['address'])){{ $t('deliver_to') }}: {{ implode(', ', $summary['address']) }}
@endif
{{ $t('payment') }}: {{ $t('payments.'.$summary['payment']) }}

@endif
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
@if (! empty($salutation)){{ $salutation }}

@endif
--
{{ $brand['name'] }}@if ($brand['address']) · {{ $brand['address'] }}@endif

@php($contact = array_filter([$brand['phone'], $brand['email']]))
@if ($contact){{ implode(' · ', $contact) }}
@endif
© {{ date('Y') }} {{ $brand['name'] }}
