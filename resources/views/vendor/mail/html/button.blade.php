{{-- Laravel's mail button, in Banij's accent colour from Admin → Branding (inline, so every email client draws it). --}}
@props([
    'url',
    'color' => 'primary',
    'align' => 'center',
])
@php($accent = $color === 'primary' ? app(\App\Domain\Notification\BanijMailBrand::class)->details()['accent'] : null)
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
<a href="{{ $url }}" class="button button-{{ $color }}" target="_blank" rel="noopener" @if ($accent) style="background-color: {{ $accent }}; border-color: {{ $accent }}; border-radius: 10px; border-top: 10px solid {{ $accent }}; border-bottom: 10px solid {{ $accent }}; border-left: 22px solid {{ $accent }}; border-right: 22px solid {{ $accent }};" @endif>{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
