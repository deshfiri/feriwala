@php
    /*
     * Under maintenance, drawn as Banij's error page is (owner, 2026-12-22): on
     * the page itself, with no logo and no box. In place of the error's number,
     * two gears turning, so it reads at a glance that Banij is being updated
     * (no progress bar: owner, the same day); still for those who ask for less
     * motion.
     *
     * At its foot, as on the sign-in pages, the language and the appearance
     * (owner, the same day). The page runs no script, so each choice is a link
     * to the same page with the choice in its address, which the page's own
     * refresh keeps. Until one is made: the appearance the person chose in
     * Banij (its cookie is not encrypted), and the language their browser asks
     * for first. The session that holds their Banij language is not open while
     * Banij is being updated.
     *
     * It needs nothing that may be down and loads nothing: no scripts, no
     * images, and errors/partials/frame falls back to the default colours and
     * the next font in the list when the build, the database or a font file is
     * not there.
     */
    $brand = 'Banij';
    $gear = '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>';

    $request = request();

    $appearance = $request->query('appearance', $request->cookie('appearance'));
    $appearance = in_array($appearance, ['light', 'dark', 'system'], true) ? $appearance : 'system';

    $lang = $request->query('lang');
    if (! in_array($lang, ['en', 'bn'], true)) {
        $lang = str_starts_with(strtolower((string) $request->header('Accept-Language')), 'bn') ? 'bn' : 'en';
    }

    $words = [
        'en' => [
            'title' => "We'll be right back",
            'lead' => "{$brand} is being updated. Your data is safe, and everything will be back shortly.",
            'language' => 'Language',
            'appearance' => 'Appearance',
            'light' => 'Light',
            'dark' => 'Dark',
            'system' => 'System',
        ],
        'bn' => [
            'title' => 'আমরা শিগগিরই ফিরে আসছি',
            'lead' => "{$brand} আপডেট করা হচ্ছে। আপনার তথ্য নিরাপদ, কিছুক্ষণের মধ্যেই সব আবার চালু হবে।",
            'language' => 'ভাষা',
            'appearance' => 'থিম',
            'light' => 'লাইট',
            'dark' => 'ডার্ক',
            'system' => 'সিস্টেম',
        ],
    ][$lang];

    // The same page, with this choice and the other kept.
    $link = fn (array $choice) => '?'.http_build_query(array_merge(['lang' => $lang, 'appearance' => $appearance], $choice));

    $icons = [
        'light' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
        'dark' => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
        'system' => '<rect width="20" height="14" x="2" y="3" rx="2"/><line x1="8" x2="16" y1="21" y2="21"/><line x1="12" x2="12" y1="17" y2="21"/>',
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}" @class(['dark' => $appearance === 'dark', 'system' => $appearance === 'system'])>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    {{-- Checks again on its own, so nobody has to remember to come back. --}}
    <meta http-equiv="refresh" content="60">
    <title>{{ $brand }} | {{ $words['title'] }}</title>

    @include('errors.partials.frame', ['standalone' => true])

    <style>
        .page {
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 100%;
            max-width: 26rem;
            padding-bottom: 2rem;
            text-align: center;
        }

        /* Two gears turning against each other: Banij is being updated. */
        .gears {
            position: relative;
            width: 7.5rem;
            height: 5.5rem;
            margin-bottom: 1.75rem;
            color: var(--brand);
        }

        .gears svg {
            position: absolute;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.75;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .gear-large {
            top: 0;
            left: 0;
            width: 4.75rem;
            height: 4.75rem;
        }

        .gear-small {
            right: 0;
            bottom: 0;
            width: 3.125rem;
            height: 3.125rem;
            opacity: 0.7;
        }

        h1 {
            font-size: 1.25rem;
            line-height: 1.3;
        }

        .lead {
            margin: 0.5rem auto 0;
            max-width: 23rem;
            text-wrap: pretty;
        }

        /* As on the sign-in pages: the choices at the foot, centred, after a line. */
        .controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 0.75rem;
            width: 100%;
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid var(--border);
        }

        .choices {
            display: inline-flex;
            gap: 0.25rem;
            padding: 0.25rem;
            border-radius: 0.5rem;
            background: var(--muted);
        }

        .choices a {
            display: inline-flex;
            align-items: center;
            gap: 0.375rem;
            height: 1.875rem;
            padding: 0 0.75rem;
            border-radius: 0.375rem;
            color: var(--muted-foreground);
            font-size: 0.8125rem;
            font-weight: 500;
            text-decoration: none;
            white-space: nowrap;
        }

        .choices a:hover {
            color: var(--foreground);
        }

        .choices a:focus-visible {
            outline: 2px solid var(--brand);
            outline-offset: 1px;
        }

        .choices a[aria-current='true'] {
            background: var(--card);
            color: var(--foreground);
            box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.08);
        }

        .choices svg {
            width: 0.875rem;
            height: 0.875rem;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        @media (prefers-reduced-motion: no-preference) {
            .gear-large {
                animation: turn 6s linear infinite;
            }

            .gear-small {
                animation: turn 4s linear infinite reverse;
            }

            @keyframes turn {
                to {
                    transform: rotate(360deg);
                }
            }
        }
    </style>
</head>

<body>
    <main class="page" aria-labelledby="maintenance-title">
        <div class="gears" aria-hidden="true">
            <svg class="gear-large" viewBox="0 0 24 24">{!! $gear !!}</svg>
            <svg class="gear-small" viewBox="0 0 24 24">{!! $gear !!}</svg>
        </div>

        <h1 id="maintenance-title">{{ $words['title'] }}</h1>
        <p class="lead muted">{{ $words['lead'] }}</p>

        <nav class="controls">
            <div class="choices" role="group" aria-label="{{ $words['language'] }}">
                <a href="{{ $link(['lang' => 'en']) }}" lang="en" aria-current="{{ $lang === 'en' ? 'true' : 'false' }}">English</a>
                <a href="{{ $link(['lang' => 'bn']) }}" lang="bn" aria-current="{{ $lang === 'bn' ? 'true' : 'false' }}">বাংলা</a>
            </div>
            <div class="choices" role="group" aria-label="{{ $words['appearance'] }}">
                @foreach (['light', 'dark', 'system'] as $choice)
                    <a href="{{ $link(['appearance' => $choice]) }}" aria-current="{{ $appearance === $choice ? 'true' : 'false' }}" title="{{ $words[$choice] }}">
                        <svg viewBox="0 0 24 24" aria-hidden="true">{!! $icons[$choice] !!}</svg>
                        <span>{{ $words[$choice] }}</span>
                    </a>
                @endforeach
            </div>
        </nav>
    </main>
</body>

</html>
