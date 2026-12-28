@php
    /*
     * How a customer's payment went (D144), drawn as Banij's other standalone
     * pages are: on the page itself, no logo and no box. It runs no script; a
     * payment still being confirmed is looked at again by the page's own refresh.
     *
     * @var string $state
     * @var string $locale
     * @var array{business: string, order: string} $words
     * @var int|null $refresh
     */
    $icon = [
        'paid' => '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
        'checking' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
    ][$state] ?? '<circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/>';
    $title = __("payment_hub.result.{$state}_title", [], $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" class="system">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    @if ($refresh)
        <meta http-equiv="refresh" content="{{ $refresh }}">
    @endif
    <title>{{ $title }} | {{ $words['business'] }}</title>

    @include('errors.partials.frame')

    <style>
        .page {
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 100%;
            max-width: 26rem;
            padding-bottom: 4rem;
            text-align: center;
        }

        .page svg {
            width: 3.5rem;
            height: 3.5rem;
            fill: none;
            stroke: var(--brand);
            stroke-width: 1.75;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        h1 {
            margin-top: 1rem;
            font-size: 1.25rem;
            line-height: 1.3;
            text-wrap: balance;
        }

        p {
            margin: 0.5rem 0 0;
            text-wrap: pretty;
            overflow-wrap: anywhere;
        }
    </style>
</head>

<body>
    <main class="page">
        <svg viewBox="0 0 24 24" aria-hidden="true">{!! $icon !!}</svg>
        <h1>{{ $title }}</h1>
        <p class="muted">{{ __("payment_hub.result.{$state}", $words, $locale) }}</p>
    </main>
</body>

</html>
