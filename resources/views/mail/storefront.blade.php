{{--
    An email a partner's shop sends its shopper, in the shop's name and colours
    only (D53): its logo and name at the top, its address and contact lines at
    the foot, and nothing of Banij. Tables and inline styles throughout, because
    that is all email clients reliably draw.

    From App\Notifications\Website\*: MailMessage's own fields (greeting,
    introLines, actionText, actionUrl, outroLines, salutation) plus
    @var array{name: string, logo_url: ?string, color: string, address: ?string, phone: ?string, email: ?string, home_url: ?string} $brand
    @var array{label: string, tone: string}|null $badge
    @var string|null $code        a one-time code, shown large
    @var array|null $summary      an order: lines, totals, address, payment
    @var string $lang
--}}
@php
    $color = $brand['color'];
    $tones = [
        'success' => ['#15803d', '#dcfce7'],
        'info' => ['#1d4ed8', '#dbeafe'],
        'warning' => ['#b45309', '#fef3c7'],
        'danger' => ['#b91c1c', '#fee2e2'],
    ];
    [$badgeText, $badgeBg] = $tones[$badge['tone'] ?? 'info'] ?? $tones['info'];
    $t = fn (string $key, array $replace = []) => __('messaging.storefront_mail.'.$key, $replace, $lang ?? null);
    $font = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans Bengali', sans-serif";
@endphp
<!DOCTYPE html>
<html lang="{{ $lang ?? 'en' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="light">
<title>{{ $brand['name'] }}</title>
</head>
<body style="margin:0; padding:0; background:#f4f4f5; font-family:{{ $font }}; color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5; padding:24px 12px;">
<tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px; background:#ffffff; border-radius:14px; overflow:hidden; border:1px solid #e4e4e7;">

    {{-- The shop: logo or name on its own colour. --}}
    <tr><td style="background:{{ $color }}; height:6px; line-height:6px; font-size:0;">&nbsp;</td></tr>
    <tr>
        <td style="padding:28px 32px 8px;" align="left">
            @if ($brand['logo_url'])
                <img src="{{ $brand['logo_url'] }}" alt="{{ $brand['name'] }}" height="44" style="display:block; height:44px; max-width:200px; border:0;">
            @else
                <span style="font-size:22px; font-weight:700; color:{{ $color }};">{{ $brand['name'] }}</span>
            @endif
        </td>
    </tr>

    <tr>
        <td style="padding:16px 32px 4px;">
            @if (! empty($badge))
                <span style="display:inline-block; padding:4px 12px; border-radius:999px; font-size:12px; font-weight:600; letter-spacing:.3px; color:{{ $badgeText }}; background:{{ $badgeBg }};">{{ $badge['label'] }}</span>
            @endif
            @if (! empty($greeting))
                <h1 style="margin:14px 0 0; font-size:22px; line-height:1.3; font-weight:700; color:#18181b;">{{ $greeting }}</h1>
            @endif
        </td>
    </tr>

    <tr>
        <td style="padding:8px 32px 0; font-size:15px; line-height:1.6; color:#3f3f46;">
            @foreach ($introLines as $line)
                <p style="margin:0 0 12px;">{{ $line }}</p>
            @endforeach
        </td>
    </tr>

    @if (! empty($code))
        {{-- A one-time code, large and easy to copy. --}}
        <tr>
            <td style="padding:8px 32px 16px;" align="center">
                <div style="display:inline-block; padding:14px 28px; border:2px dashed {{ $color }}; border-radius:12px; font-size:30px; font-weight:700; letter-spacing:8px; color:#18181b; font-family:'SFMono-Regular', Menlo, Consolas, monospace;">{{ $code }}</div>
            </td>
        </tr>
    @endif

    @isset($actionText)
        <tr>
            <td style="padding:8px 32px 20px;" align="left">
                <a href="{{ $actionUrl }}" style="display:inline-block; padding:12px 24px; border-radius:10px; background:{{ $color }}; color:#ffffff; font-size:15px; font-weight:600; text-decoration:none;">{{ $actionText }}</a>
            </td>
        </tr>
    @endisset

    @if (! empty($summary))
        {{-- The order: what was bought, what it came to, where it goes. --}}
        <tr>
            <td style="padding:8px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e4e4e7; border-radius:12px; overflow:hidden;">
                    <tr>
                        <td colspan="2" style="padding:12px 16px; background:#fafafa; font-size:12px; font-weight:700; letter-spacing:.6px; text-transform:uppercase; color:#71717a; border-bottom:1px solid #e4e4e7;">{{ $t('items') }}</td>
                    </tr>
                    @foreach ($summary['lines'] as $line)
                        <tr>
                            <td style="padding:12px 16px; border-bottom:1px solid #f4f4f5; font-size:14px; color:#18181b;">
                                <div style="font-weight:600;">{{ $line['name'] }}</div>
                                <div style="font-size:12px; color:#71717a;">
                                    @if ($line['variant']){{ $line['variant'] }} · @endif{{ $t('quantity', ['quantity' => $line['quantity']]) }}
                                </div>
                            </td>
                            <td align="right" style="padding:12px 16px; border-bottom:1px solid #f4f4f5; font-size:14px; white-space:nowrap; color:#18181b;">{{ $line['total'] }}</td>
                        </tr>
                    @endforeach
                    @foreach ($summary['totals'] as $total)
                        <tr>
                            @if ($total['grand'])
                                <td style="padding:12px 16px; font-size:15px; font-weight:700; color:#ffffff; background:{{ $color }};">{{ $t('totals.'.$total['label']) }}</td>
                                <td align="right" style="padding:12px 16px; font-size:15px; font-weight:700; color:#ffffff; background:{{ $color }}; white-space:nowrap;">{{ $total['value'] }}</td>
                            @else
                                <td style="padding:8px 16px; font-size:13px; color:#52525b;">{{ $t('totals.'.$total['label']) }}</td>
                                <td align="right" style="padding:8px 16px; font-size:13px; color:#52525b; white-space:nowrap;">{{ $total['value'] }}</td>
                            @endif
                        </tr>
                    @endforeach
                </table>
            </td>
        </tr>
        <tr>
            <td style="padding:16px 32px 0;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                    <tr>
                        @if (! empty($summary['address']))
                            <td valign="top" width="60%" style="font-size:13px; line-height:1.5; color:#3f3f46; padding-right:12px;">
                                <div style="font-size:11px; font-weight:700; letter-spacing:.6px; text-transform:uppercase; color:#71717a; margin-bottom:4px;">{{ $t('deliver_to') }}</div>
                                @foreach ($summary['address'] as $line)
                                    <div>{{ $line }}</div>
                                @endforeach
                            </td>
                        @endif
                        <td valign="top" style="font-size:13px; line-height:1.5; color:#3f3f46;">
                            <div style="font-size:11px; font-weight:700; letter-spacing:.6px; text-transform:uppercase; color:#71717a; margin-bottom:4px;">{{ $t('payment') }}</div>
                            <div>{{ $t('payments.'.$summary['payment']) }}</div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    @endif

    <tr>
        <td style="padding:20px 32px 28px; font-size:14px; line-height:1.6; color:#52525b;">
            @foreach ($outroLines as $line)
                <p style="margin:0 0 10px;">{{ $line }}</p>
            @endforeach
            @if (! empty($salutation))
                <p style="margin:12px 0 0; color:#18181b; font-weight:600;">{{ $salutation }}</p>
            @endif
        </td>
    </tr>

    {{-- The shop's own address and contact lines. --}}
    <tr>
        <td style="padding:20px 32px; background:#fafafa; border-top:1px solid #e4e4e7; font-size:12px; line-height:1.6; color:#71717a;" align="center">
            <div style="font-weight:700; color:#3f3f46;">{{ $brand['name'] }}</div>
            @if ($brand['address'])<div>{{ $brand['address'] }}</div>@endif
            @php($contact = array_filter([$brand['phone'], $brand['email']]))
            @if ($contact)<div>{{ implode('  ·  ', $contact) }}</div>@endif
            @if ($brand['home_url'])
                <div style="margin-top:6px;"><a href="{{ $brand['home_url'] }}" style="color:{{ $color }}; text-decoration:none; font-weight:600;">{{ $t('visit_shop') }}</a></div>
            @endif
        </td>
    </tr>
</table>
</td></tr>
</table>
</body>
</html>
