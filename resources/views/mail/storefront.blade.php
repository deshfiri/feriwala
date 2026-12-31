{{--
    An email a partner's shop sends its shopper, in the shop's name and colours
    only (D53): a compact card in the storefront's own look — its colour band
    with its logo, the message, the order with each product's photo, and the
    shop's contact lines in a slim footer. Nothing of Banij. Tables and inline
    styles throughout, because that is all email clients reliably draw.

    From App\Notifications\Website\*: MailMessage's own fields (greeting,
    introLines, actionText, actionUrl, outroLines, salutation) plus
    @var array{name: string, logo_url: ?string, color: string, address: ?string, phone: ?string, email: ?string, home_url: ?string} $brand
    @var array{label: string, tone: string}|null $badge
    @var string|null $code        a one-time code, shown large
    @var array|null $summary      an order: reference, lines with photos, totals, address, payment
    @var string $lang
--}}
@php
    $color = $brand['color'];
    // Text on the shop's colour: white, or dark on a light brand colour.
    $onColor = $brand['on_color'] ?? '#ffffff';
    // A figure in the brand colour only when it reads on white.
    $accentText = $onColor === '#ffffff' ? $color : '#18181b';
    $tones = [
        'success' => ['#15803d', '#dcfce7'],
        'info' => ['#1d4ed8', '#dbeafe'],
        'warning' => ['#b45309', '#fef3c7'],
        'danger' => ['#b91c1c', '#fee2e2'],
    ];
    [$badgeText, $badgeBg] = $tones[$badge['tone'] ?? 'info'] ?? $tones['info'];
    $t = fn (string $key, array $replace = []) => __('messaging.storefront_mail.'.$key, $replace, $lang ?? null);
    // Li Ador Noirrit for Bangla and Poppins for English, as in the Banij software (MailFonts).
    // On the tables too: some mail apps throw the body's own style away.
    $font = \App\Domain\Notification\MailFonts::stack($lang ?? null);
    $muted = '#71717a';
    $line = '#ececef';
    $initial = fn (string $name) => mb_strtoupper(mb_substr(trim($name), 0, 1)) ?: '·';
@endphp
<!DOCTYPE html>
<html lang="{{ $lang ?? 'en' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light">
<title>{{ $brand['name'] }}</title>
{!! \App\Domain\Notification\MailFonts::head($lang ?? null) !!}
</head>
<body style="margin:0; padding:0; background:#f4f4f5; font-family:{{ $font }}; color:#18181b; -webkit-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5; padding:16px 8px; font-family:{{ $font }};">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px; font-family:{{ $font }}; background:#ffffff; border-radius:12px; overflow:hidden; border:1px solid #e4e4e7;">

    {{-- The shop, on its own colour: logo (on a white chip, so any logo reads) or name, and the order number. --}}
    <tr>
        <td style="background:{{ $color }}; padding:14px 20px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                    <td valign="middle" align="left">
                        @if ($brand['logo_url'])
                            <span style="display:inline-block; background:#ffffff; border-radius:8px; padding:5px 8px;">
                                <img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" height="26" style="display:block; height:26px; max-width:150px; border:0;">
                            </span>
                        @else
                            <span style="font-size:17px; font-weight:700; color:{{ $onColor }};">{{ $brand['name'] }}</span>
                        @endif
                    </td>
                    @if (! empty($summary['reference']))
                        <td valign="middle" align="right" style="font-size:12px; color:{{ $onColor }}; opacity:.9; white-space:nowrap;">
                            {{ $t('order_number', ['reference' => $summary['reference']]) }}
                        </td>
                    @endif
                </tr>
            </table>
        </td>
    </tr>

    {{-- What happened, in a line or two. --}}
    <tr>
        <td style="padding:18px 20px 4px;">
            @if (! empty($badge))
                <span style="display:inline-block; padding:2px 10px; border-radius:999px; font-size:11px; font-weight:600; color:{{ $badgeText }}; background:{{ $badgeBg }};">{{ $badge['label'] }}</span>
            @endif
            @if (! empty($greeting))
                <h1 style="margin:8px 0 0; font-size:18px; line-height:1.35; font-weight:700; color:#18181b;">{{ $greeting }}</h1>
            @endif
        </td>
    </tr>
    @if (! empty($introLines))
        <tr>
            <td style="padding:6px 20px 0; font-size:14px; line-height:1.55; color:#3f3f46;">
                @foreach ($introLines as $paragraph)
                    <p style="margin:0 0 8px;">{{ $paragraph }}</p>
                @endforeach
            </td>
        </tr>
    @endif

    @if (! empty($code))
        {{-- A one-time code, large and easy to copy. --}}
        <tr>
            <td style="padding:6px 20px 10px;" align="center">
                <div style="display:inline-block; padding:10px 22px; border:2px dashed {{ $color }}; border-radius:10px; font-size:26px; font-weight:700; letter-spacing:6px; color:#18181b; font-family:{{ $font }};">{{ $code }}</div>
            </td>
        </tr>
    @endif

    @isset($actionText)
        <tr>
            <td style="padding:8px 20px 14px;" align="left">
                <a href="{{ $actionUrl }}" style="display:inline-block; padding:10px 20px; border-radius:8px; background:{{ $color }}; color:{{ $onColor }}; font-size:14px; font-weight:600; text-decoration:none;">{{ $actionText }}</a>
            </td>
        </tr>
    @endisset

    @if (! empty($summary))
        {{-- The order: each product with its photo, then what it came to. --}}
        <tr>
            <td style="padding:10px 20px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid {{ $line }}; border-radius:10px;">
                    <tr>
                        <td colspan="3" style="padding:9px 12px; font-size:12px; font-weight:700; color:#3f3f46; border-bottom:1px solid {{ $line }};">
                            {{ $t('items') }}
                            @if (! empty($summary['placed_on']))
                                <span style="font-weight:400; color:{{ $muted }};"> · {{ $t('placed_on', ['date' => $summary['placed_on']]) }}</span>
                            @endif
                        </td>
                    </tr>
                    @foreach ($summary['lines'] as $item)
                        <tr>
                            <td width="44" valign="middle" style="padding:8px 0 8px 12px; border-bottom:1px solid {{ $line }};">
                                @if (! empty($item['image']))
                                    <img src="{{ $item['image'] }}" alt="" width="40" height="40" style="display:block; width:40px; height:40px; border-radius:6px; object-fit:cover; border:1px solid {{ $line }};">
                                @else
                                    <div style="width:40px; height:40px; line-height:40px; border-radius:6px; background:#f4f4f5; color:{{ $muted }}; font-size:15px; font-weight:700; text-align:center;">{{ $initial($item['name']) }}</div>
                                @endif
                            </td>
                            <td valign="middle" style="padding:8px 10px; border-bottom:1px solid {{ $line }}; font-size:13px; line-height:1.35; color:#18181b;">
                                <div style="font-weight:600;">{{ $item['name'] }}</div>
                                <div style="font-size:12px; color:{{ $muted }};">@if ($item['variant']){{ $item['variant'] }} · @endif{{ $t('quantity', ['quantity' => $item['quantity']]) }}</div>
                            </td>
                            <td valign="middle" align="right" style="padding:8px 12px 8px 0; border-bottom:1px solid {{ $line }}; font-size:13px; white-space:nowrap; color:#18181b;">{{ $item['total'] }}</td>
                        </tr>
                    @endforeach
                    @foreach ($summary['totals'] as $total)
                        <tr>
                            @if ($total['grand'])
                                <td colspan="2" style="padding:9px 12px; font-size:14px; font-weight:700; color:#18181b; border-top:1px solid {{ $line }};">{{ $t('totals.'.$total['label']) }}</td>
                                <td align="right" style="padding:9px 12px; font-size:15px; font-weight:700; color:{{ $accentText }}; white-space:nowrap; border-top:1px solid {{ $line }};">{{ $total['value'] }}</td>
                            @else
                                <td colspan="2" style="padding:3px 12px; font-size:12px; color:{{ $muted }};">{{ $t('totals.'.$total['label']) }}</td>
                                <td align="right" style="padding:3px 12px; font-size:12px; color:#3f3f46; white-space:nowrap;">{{ $total['value'] }}</td>
                            @endif
                        </tr>
                    @endforeach
                </table>
            </td>
        </tr>
        <tr>
            <td style="padding:12px 20px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                    <tr>
                        @if (! empty($summary['address']))
                            <td valign="top" width="62%" style="font-size:12px; line-height:1.45; color:#3f3f46; padding-right:10px;">
                                <div style="font-size:11px; font-weight:700; color:{{ $muted }}; margin-bottom:2px;">{{ $t('deliver_to') }}</div>
                                {{ implode(', ', $summary['address']) }}
                            </td>
                        @endif
                        <td valign="top" style="font-size:12px; line-height:1.45; color:#3f3f46;">
                            <div style="font-size:11px; font-weight:700; color:{{ $muted }}; margin-bottom:2px;">{{ $t('payment') }}</div>
                            {{ $t('payments.'.$summary['payment']) }}
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    @if (! empty($outroLines) || ! empty($salutation))
        <tr>
            <td style="padding:14px 20px 4px; font-size:13px; line-height:1.55; color:#52525b;">
                @foreach ($outroLines as $paragraph)
                    <p style="margin:0 0 6px;">{{ $paragraph }}</p>
                @endforeach
                @if (! empty($salutation))
                    <p style="margin:8px 0 0; color:#18181b; font-weight:600;">{{ $salutation }}</p>
                @endif
            </td>
        </tr>
    @endif

    <tr><td style="height:14px; line-height:14px; font-size:0;">&nbsp;</td></tr>

    {{-- The shop's own contact lines, slim. --}}
    <tr>
        <td style="padding:12px 20px; background:#fafafa; border-top:1px solid {{ $line }}; font-size:11px; line-height:1.5; color:{{ $muted }};" align="center">
            <span style="font-weight:700; color:#3f3f46;">{{ $brand['name'] }}</span>
            @php($contact = array_filter([$brand['address'], $brand['phone'], $brand['email']]))
            @if ($contact) · {{ implode(' · ', $contact) }}@endif
            @if ($brand['home_url'])
                <br><a href="{{ $brand['home_url'] }}" style="color:{{ $accentText }}; text-decoration:none; font-weight:600;">{{ $t('visit_shop') }}</a>
            @endif
        </td>
    </tr>
</table>
</td></tr>
</table>
</body>
</html>
