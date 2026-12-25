@php
    /*
     * Under maintenance, drawn as Banij's error page is (owner, 2026-12-22): on
     * the page itself, with no logo and no box. In place of the error's number,
     * two gears turning, so it reads at a glance that Banij is being updated
     * (no progress bar: owner, the same day); still for those who ask for less
     * motion.
     *
     * At its foot, the sign-in pages' own two controls (owner, the same day):
     * the language button and the appearance button, each opening its small
     * menu above it. The page runs no script, so each menu is a <details> and
     * each choice a link to the same page with the choice in its address,
     * which the page's own refresh keeps. Until one is made: the appearance the person chose in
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
            'brand' => $brand,
            'lead' => "{$brand} is being updated for a better experience. Thank you for your patience.",
            'language' => 'Language',
            'change_language' => 'Change language',
            'appearance' => 'Appearance',
            'light' => 'Light',
            'dark' => 'Dark',
            'system' => 'System',
        ],
        'bn' => [
            'title' => 'আমরা শিগগিরই ফিরে আসছি',
            // Banij's name in Bangla script (owner, 2026-12-22).
            'brand' => 'বণিজ',
            'lead' => 'উন্নত অভিজ্ঞতার জন্য বণিজ আপডেট করা হচ্ছে। ধৈর্য ধরার জন্য ধন্যবাদ।',
            'language' => 'ভাষা',
            'change_language' => 'ভাষা বদলান',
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
        'language' => '<path d="m5 8 6 6"/><path d="m4 14 6-6 2-3"/><path d="M2 5h12"/><path d="M7 2h1"/><path d="m22 22-5-10-5 10"/><path d="M14 18h6"/>',
        'check' => '<path d="M20 6 9 17l-5-5"/>',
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
    <title>{{ $words['brand'] }} | {{ $words['title'] }}</title>

    @include('errors.partials.frame', ['standalone' => true])

    <style>
        /*
         * Always Banij's orange, #fd6b04 (owner, 2026-12-26), whatever accent
         * Branding holds and whether or not the database answers while Banij
         * is being updated. Every brand shade below derives from it, so dark
         * mode takes its lighter tint as the rest of Banij does.
         */
        :root {
            --brand-base: #fd6b04;
        }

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

        /* The sign-in pages' two controls, at the foot, centred; no line (owner). */
        .controls {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.25rem;
            width: 100%;
            margin-top: 1.75rem;
        }

        .control {
            position: relative;
        }

        /* As the header's own buttons (header-bar.tsx): quiet until pointed at. */
        .control summary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            height: 2.25rem;
            min-width: 2.25rem;
            padding: 0 0.625rem;
            border-radius: 0.5rem;
            color: var(--muted-foreground);
            font-size: 0.875rem;
            font-weight: 500;
            list-style: none;
            cursor: pointer;
            transition:
                background-color 0.15s ease,
                color 0.15s ease;
        }

        .control summary::-webkit-details-marker {
            display: none;
        }

        .control summary:hover,
        .control[open] summary {
            background: var(--muted);
            color: var(--foreground);
        }

        .control summary:focus-visible {
            outline: none;
            box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 50%, transparent);
        }

        .control summary span {
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.025em;
            text-transform: uppercase;
        }

        .control svg {
            width: 1rem;
            height: 1rem;
            flex-shrink: 0;
            fill: none;
            stroke: currentColor;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        /* As Banij's menus: above its button, its right edge at the button's. */
        .menu {
            position: absolute;
            right: 0;
            bottom: calc(100% + 0.25rem);
            z-index: 10;
            width: 11rem;
            max-width: calc(100vw - 1rem);
            padding: 0.25rem;
            border: 1px solid var(--border);
            border-radius: 0.75rem;
            background: var(--popover);
            color: var(--foreground);
            box-shadow:
                0 4px 12px -2px var(--elevation-strong),
                0 2px 4px -2px var(--elevation-soft);
            text-align: left;
            transform-origin: bottom right;
        }

        /*
         * One menu open at a time: the shared `name` closes the other as one
         * opens, and where a browser does not know that yet, the one opened
         * first hides.
         */
        .controls:has(.control[open] ~ .control[open]) .control:first-child .menu {
            display: none;
        }

        .controls:has(.control[open] ~ .control[open]) .control:first-child summary {
            background: transparent;
            color: var(--muted-foreground);
        }

        .menu-label {
            padding: 0.375rem 0.5rem;
            color: var(--muted-foreground);
            font-size: 0.75rem;
            font-weight: 500;
        }

        .menu a {
            position: relative;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            min-height: 2rem;
            padding: 0.375rem 0.5rem;
            border-radius: 0.5rem;
            color: var(--foreground);
            font-size: 0.875rem;
            line-height: 1.25rem;
            text-decoration: none;
            transition: background-color 0.15s ease;
        }

        .menu a:hover,
        .menu a:focus-visible {
            background: var(--accent);
            outline: none;
        }

        /* A thumb's width on a touch screen, as every Banij menu row. */
        @media (pointer: coarse) {
            .menu a {
                min-height: 2.5rem;
            }
        }

        .menu .muted-icon {
            color: var(--muted-foreground);
        }

        /* Language: the one in use in bold, ticked at the right. */
        .menu.languages a {
            justify-content: space-between;
        }

        .menu.languages a[aria-current='true'] {
            font-weight: 600;
        }

        .menu.languages .tick {
            color: var(--brand);
        }

        /* Appearance: a dot before the one chosen, as a radio. */
        .menu.appearances {
            width: 12rem;
        }

        .menu.appearances a {
            padding-left: 2rem;
        }

        .menu.appearances a[aria-current='true']::before {
            content: '';
            position: absolute;
            left: 0.75rem;
            width: 0.375rem;
            height: 0.375rem;
            border-radius: 9999px;
            background: currentColor;
        }

        @media (prefers-reduced-motion: no-preference) {
            .gear-large {
                animation: turn 6s linear infinite;
            }

            .gear-small {
                animation: turn 4s linear infinite reverse;
            }

            /* Menus open as Banij's do: a short fade, rising a little. */
            .control[open] .menu {
                animation: menu-in 0.15s ease-out;
            }

            @keyframes menu-in {
                from {
                    opacity: 0;
                    transform: translateY(0.5rem) scale(0.95);
                }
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
            <details class="control" name="maintenance-menu">
                <summary aria-label="{{ $words['change_language'] }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true">{!! $icons['language'] !!}</svg>
                    <span aria-hidden="true">{{ $lang }}</span>
                </summary>
                <div class="menu languages">
                    <div class="menu-label">{{ $words['language'] }}</div>
                    @foreach (['en' => 'English', 'bn' => 'বাংলা'] as $code => $name)
                        <a href="{{ $link(['lang' => $code]) }}" lang="{{ $code }}" aria-current="{{ $lang === $code ? 'true' : 'false' }}">
                            {{ $name }}
                            @if ($lang === $code)
                                <svg class="tick" viewBox="0 0 24 24" aria-hidden="true">{!! $icons['check'] !!}</svg>
                            @endif
                        </a>
                    @endforeach
                </div>
            </details>

            <details class="control" name="maintenance-menu">
                <summary aria-label="{{ $words['appearance'] }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true">{!! $icons[$appearance === 'dark' ? 'dark' : 'light'] !!}</svg>
                </summary>
                <div class="menu appearances">
                    <div class="menu-label">{{ $words['appearance'] }}</div>
                    @foreach (['light', 'dark', 'system'] as $choice)
                        <a href="{{ $link(['appearance' => $choice]) }}" aria-current="{{ $appearance === $choice ? 'true' : 'false' }}">
                            <svg class="muted-icon" viewBox="0 0 24 24" aria-hidden="true">{!! $icons[$choice] !!}</svg>
                            {{ $words[$choice] }}
                        </a>
                    @endforeach
                </div>
            </details>
        </nav>
    </main>
</body>

</html>
