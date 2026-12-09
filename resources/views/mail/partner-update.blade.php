{{--
    An update Banij sends its partners, inside Banij's own email design
    (resources/views/vendor/mail/html/message.blade.php: logo, accent band,
    company details). The text is escaped before Markdown sees it, so a
    message can use **bold** or a bare link but never carry HTML.

    @var string $subject
    @var string $body
    @var string|null $name
--}}
<x-mail::message>
# {{ $subject }}

@if ($name)
{{ __('announcements.mail.greeting', ['name' => $name]) }}

@endif
{!! e($body) !!}

<x-mail::subcopy>
{{ __('announcements.mail.why') }}
</x-mail::subcopy>
</x-mail::message>
