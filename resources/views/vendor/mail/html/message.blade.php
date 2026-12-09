{{--
    Every email Banij sends in its own name (not a partner's shop, which has
    resources/views/mail/storefront.blade.php): the Banij logo above the card,
    an accent band across its top, and the company's registered details below.
    Brand from App\Domain\Notification\BanijMailBrand.
--}}
@php($banij = app(\App\Domain\Notification\BanijMailBrand::class)->details())
<x-mail::layout :band="$banij['accent']">
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
@if ($banij['logo_url'])
<img src="{{ $banij['logo_url'] }}" class="banij-logo" height="40" alt="{{ $banij['name'] }}">
@else
<span style="color: {{ $banij['accent'] }};">{{ $banij['name'] }}</span>
@endif
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer: who is writing, and how to reach them. --}}
<x-slot:footer>
<tr>
<td>
<table class="footer banij-footer" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="content-cell" align="center" style="padding: 24px 32px 32px;">
<p style="font-weight: 700; color: #3f3f46;">{{ $banij['legal_name'] }}@if ($banij['trading_as']) · {{ __('package.document.trading_as', ['name' => $banij['trading_as']]) }}@endif</p>
@if ($banij['address'])
<p>{{ $banij['address'] }}</p>
@endif
@if ($banij['contact'])
<p>{{ $banij['contact'] }}</p>
@endif
@if ($banij['website'])
<p><a href="{{ $banij['website'] }}" style="color: {{ $banij['accent'] }}; text-decoration: none; font-weight: 600;">{{ preg_replace('#^https?://#', '', $banij['website']) }}</a></p>
@endif
<p style="margin-top: 8px; color: #a1a1aa;">© {{ date('Y') }} {{ $banij['legal_name'] }}. {{ __('All rights reserved.') }}</p>
</td>
</tr>
</table>
</td>
</tr>
</x-slot:footer>
</x-mail::layout>
