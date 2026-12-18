{{--
    A notification Banij sends its partners or vendors, inside Banij's own email design
    (resources/views/vendor/mail/html/message.blade.php: logo, accent band,
    company details). The subject is the email's subject line only, not
    repeated here. The message is the editor's HTML, cleaned through
    App\Support\Security\SafeHtml before it was stored and again here, and
    flattened onto lines of its own so Markdown passes it through untouched.

    @var string $body  cleaned HTML
    @var string|null $name
    @var string|null $kind  its label: announcement, important notice or notification
--}}
@php($html = trim((string) preg_replace(['/^\s+/m', '/\n{2,}/'], ['', "\n"], \App\Support\Security\SafeHtml::clean($body))))
<x-mail::message>
@if (! empty($kind))
**{{ $kind }}**

@endif
@if ($name)
{{ __('announcements.mail.greeting', ['name' => $name]) }}

@endif
{!! $html !!}

{{ __('announcements.mail.regards') }}<br>
**{{ app(\App\Domain\Notification\BanijMailBrand::class)->details()['name'] }}**
</x-mail::message>
