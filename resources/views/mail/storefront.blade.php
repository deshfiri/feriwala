{{--
    An email to a partner website's customer, in the shop's name only (D53):
    the customer knows the shop, never the platform behind it, so the header
    and footer carry `$shop` where Laravel's own layout puts the app's name.
    Otherwise the same as Laravel's notification email.
--}}
<x-mail::layout :title="$shop">
<x-slot:header>
<tr>
<td class="header">
<span style="display: inline-block; font-weight: bold;">{{ $shop }}</span>
</td>
</tr>
</x-slot:header>

@if (! empty($greeting))
# {{ $greeting }}
@else
# @lang('Hello!')
@endif

@foreach ($introLines as $line)
{{ $line }}

@endforeach

@isset($actionText)
<x-mail::button :url="$actionUrl" color="primary">
{{ $actionText }}
</x-mail::button>
@endisset

@foreach ($outroLines as $line)
{{ $line }}

@endforeach

@if (! empty($salutation))
{{ $salutation }}
@else
{{ $shop }}
@endif

@isset($actionText)
<x-slot:subcopy>
<x-mail::subcopy>
@lang(
    "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\n".
    'into your web browser:',
    [
        'actionText' => $actionText,
    ]
) <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $shop }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
