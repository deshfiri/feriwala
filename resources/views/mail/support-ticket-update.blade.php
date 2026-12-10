{{--
    An email about a support ticket, inside Banij's own email design
    (resources/views/vendor/mail/html/message.blade.php: logo, accent band,
    company details). Everything it says was put together, in the reader's
    language, by App\Domain\SupportTicket\Actions\ComposeSupportTicketUpdate.

    HTML stays on lines of its own with no indentation, so Markdown passes it
    through untouched; the agent's reply is escaped and its line breaks kept.

    @var \App\Domain\SupportTicket\Data\SupportTicketUpdate $update
--}}
@php
$banij = app(\App\Domain\Notification\BanijMailBrand::class)->details();
$tones = [
    'success' => ['#ecfdf5', '#047857'],
    'warning' => ['#fffbeb', '#b45309'],
    'info' => ['#eff6ff', '#1d4ed8'],
    'danger' => ['#fef2f2', '#b91c1c'],
    'neutral' => ['#f4f4f5', '#3f3f46'],
];
[$pillBg, $pillFg] = $tones[$update->status['tone']] ?? $tones['neutral'];
$label = 'padding: 6px 12px 6px 0; color: #71717a; font-size: 13px; white-space: nowrap; vertical-align: top; width: 120px;';
$value = 'padding: 6px 0; color: #18181b; font-size: 14px; vertical-align: top;';
$body = $update->body !== null
    ? str_replace(["\r\n", "\r", "\n"], '<br>', e($update->body))
    : null;
@endphp
<x-mail::message>
{{ $update->greeting }}

{{ $update->intro }}

<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 8px 0 24px; border: 1px solid #e4e4e7; border-radius: 10px; background: #fafafa;">
<tr>
<td style="padding: 14px 18px;">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td style="{{ $label }}">{{ __('support.notify.ticket') }}</td>
<td style="{{ $value }} font-weight: 700;">#{{ $update->reference }}</td>
</tr>
<tr>
<td style="{{ $label }}">{{ __('support.notify.subject_label') }}</td>
<td style="{{ $value }}">{{ $update->ticketSubject }}</td>
</tr>
<tr>
<td style="{{ $label }}">{{ __('support.notify.status') }}</td>
<td style="{{ $value }}"><span style="display: inline-block; padding: 2px 10px; border-radius: 999px; background: {{ $pillBg }}; color: {{ $pillFg }}; font-size: 12px; font-weight: 700;">{{ $update->status['label'] }}</span></td>
</tr>
<tr>
<td style="{{ $label }}">{{ __('support.notify.date') }}</td>
<td style="{{ $value }}">{{ $update->date }}</td>
</tr>
@if ($update->agentName)
<tr>
<td style="{{ $label }}">{{ __('support.notify.agent') }}</td>
<td style="{{ $value }}">{{ $update->agentName }}</td>
</tr>
@endif
</table>
</td>
</tr>
</table>

@if ($body !== null)
<p style="margin: 0 0 6px; color: #71717a; font-size: 12px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase;">{{ $update->bodyLabel }}</p>
<div style="margin: 0 0 20px; padding: 14px 18px; border-left: 3px solid {{ $banij['accent'] }}; background: #ffffff; color: #27272a; font-size: 15px; line-height: 1.65; word-break: break-word;">{!! $body !!}</div>

@endif
@if ($update->attachments)
<p style="margin: 0 0 16px; color: #52525b; font-size: 13px;">📎 {{ $update->attachments }}</p>

@endif
<x-mail::button :url="$update->url" :color="'primary'">
{{ $update->action }}
</x-mail::button>

<p style="margin: 0; color: #27272a; font-size: 15px; line-height: 1.6;">
{!! implode('<br>', array_map('e', $update->signature)) !!}
</p>

<x-slot:subcopy>
{{ __('support.notify.fallback') }} <span class="break-all"><a href="{{ $update->url }}">{{ $update->url }}</a></span>

{{ $update->footnote }}
</x-slot:subcopy>
</x-mail::message>
