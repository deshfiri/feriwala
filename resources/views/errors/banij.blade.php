@php
    /*
     * The page shown when an error has to fill the whole window: the address
     * was opened directly, or the screen could not draw its pop-up. The same
     * explanation as the pop-up (App\Support\Errors\ErrorPresenter), drawn on
     * the page itself with no box round it (owner, 2026-12-22): the logo where
     * the app's header has it, and in the middle a large mark, the error's
     * number as a tag, what happened and what to do in two short lines, and
     * the buttons that help. No small print: a reference is shown only for a
     * fault on Banij's side, where support needs it.
     *
     * In the theme the person chose in Banij (the `appearance` cookie, as
     * app.blade.php reads it), on a plain ground, in Banij's own fonts and
     * colours (errors/partials/frame).
     *
     * @var array $error
     */
    $logoFile = resource_path('images/brand/banij-logo.png');
    $logo = is_readable($logoFile) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile)) : null;
    $brand = 'Banij';
    $labels = $error['labels'];

    $appearance = request()->cookie('appearance');
    $appearance = in_array($appearance, ['light', 'dark', 'system'], true) ? $appearance : 'system';

    // The same icon the pop-up shows for this kind of problem (lucide outlines).
    $icons = [
        'lock' => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'package' => '<path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/><path d="M12 22V12"/><path d="m3.3 7 7.703 4.734a2 2 0 0 0 1.994 0L20.7 7"/><path d="m7.5 4.27 9 5.15"/>',
        'account' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="M12 8v4"/><path d="M12 16h.01"/>',
        'wallet' => '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>',
        'search' => '<path d="m13.5 8.5-5 5"/><path d="m8.5 8.5 5 5"/><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'time' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'warning' => '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>',
        'server' => '<path d="M6 10H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M6 14H4a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2h-2"/><path d="M6 6h.01"/><path d="M6 18h.01"/><path d="m13 6-4 6h6l-4 6"/>',
    ];
    $tone = $error['tone'] ?? 'warning';
    $icon = $icons[$tone] ?? $icons['warning'];

    $action = $error['action'] ?? null;
    $retry = ! ($action['href'] ?? null) && ($error['retry'] || ($action['key'] ?? null) === 'reload');
    // The main button: what helps, else the way home.
    $primary = match (true) {
        (bool) ($action['href'] ?? null) => ['href' => $action['href'], 'label' => $action['label']],
        $retry => ['href' => '', 'label' => $action['label'] ?? $labels['retry']],
        default => ['href' => '/', 'label' => __('errors.labels.home')],
    };
    // Beside it, the way home, unless the main button already is one.
    $home = ($action['key'] ?? null) !== 'dashboard' && $primary['href'] !== '/';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => $appearance === 'dark'])>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $error['title'] }} | {{ $brand }}</title>

    @if ($appearance === 'system')
        <script>
            if (window.matchMedia('(prefers-color-scheme: dark)').matches) {
                document.documentElement.classList.add('dark');
            }
        </script>
    @endif

    @include('errors.partials.frame')

    <style>
        body {
            gap: 0;
            padding: 0;
        }

        .bar {
            align-self: stretch;
            padding: 1.25rem 1.5rem;
        }

        .page {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            width: 100%;
            max-width: 32rem;
            padding: 1rem 1.25rem 5rem;
            text-align: center;
        }

        .mark {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 6rem;
            height: 6rem;
            margin: 0 auto 1.5rem;
            border-radius: 9999px;
            background: var(--brand-subtle);
            color: var(--brand);
        }

        .mark.server {
            background: var(--destructive-subtle);
            color: var(--destructive);
        }

        .mark svg {
            width: 2.75rem;
            height: 2.75rem;
        }

        /* A soft ring breathing out once, as on the maintenance page. */
        .mark::after {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: 9999px;
            border: 2px solid currentColor;
            opacity: 0;
        }

        @media (prefers-reduced-motion: no-preference) {
            .mark::after {
                animation: ring 1.6s ease-out 0.2s 2;
            }

            @keyframes ring {
                0% {
                    transform: scale(1);
                    opacity: 0.35;
                }

                100% {
                    transform: scale(1.4);
                    opacity: 0;
                }
            }
        }

        .tag {
            display: inline-flex;
            align-items: center;
            height: 1.5rem;
            margin-bottom: 0.75rem;
            padding: 0 0.625rem;
            border-radius: 9999px;
            background: var(--muted);
            color: var(--muted-foreground);
            font-size: 0.75rem;
            font-weight: 500;
            font-variant-numeric: tabular-nums;
        }

        h1 {
            font-size: clamp(1.5rem, 1.2rem + 1.5vw, 2rem);
            letter-spacing: -0.01em;
            line-height: 1.35;
            text-wrap: balance;
        }

        .reason {
            margin: 0.75rem auto 0;
            max-width: 26rem;
            font-size: 0.9375rem;
            text-wrap: pretty;
        }

        .solution {
            margin: 0.375rem auto 0;
            max-width: 26rem;
            font-size: 0.9375rem;
            font-weight: 500;
            text-wrap: pretty;
        }

        .reference {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            margin-top: 1.25rem;
            padding: 0.25rem 0.25rem 0.25rem 0.75rem;
            border: 1px dashed var(--border);
            border-radius: 0.5rem;
            font-size: 0.8125rem;
        }

        .reference code {
            font-family: ui-monospace, 'SF Mono', Menlo, monospace;
            font-weight: 600;
            user-select: all;
        }

        .reference button {
            height: 1.75rem;
            padding: 0 0.5rem;
            font-size: 0.75rem;
        }

        .actions {
            display: grid;
            gap: 0.5rem;
            width: 100%;
            margin-top: 2rem;
        }

        @media (min-width: 30rem) {
            .actions {
                display: flex;
                justify-content: center;
            }
        }

        .actions .button {
            height: 2.75rem;
            padding: 0 1.5rem;
        }

        .support {
            display: inline-block;
            margin-top: 1rem;
            color: var(--muted-foreground);
            font-weight: 500;
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .support:hover {
            color: var(--foreground);
        }

        [hidden] {
            display: none !important;
        }
    </style>
</head>

<body>
    <header class="bar">
        <a href="/" aria-label="{{ $brand }}">
            @if ($logo)
                <img class="logo" src="{{ $logo }}" alt="{{ $brand }}" width="92" height="32">
            @else
                <span class="logo-text">{{ $brand }}</span>
            @endif
        </a>
    </header>

    <main class="page" role="alert" aria-labelledby="error-title">
        <div>
            <div @class(['mark', 'server' => $tone === 'server']) aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">{!! $icon !!}</svg>
            </div>

            <p class="tag">{{ __('errors.labels.code', ['status' => $error['status']]) }}</p>
            <h1 id="error-title">{{ $error['title'] }}</h1>
            <p class="reason muted">{{ $error['reason'] }}</p>
            <p class="solution">{{ $error['solution'] }}</p>

            @if ($error['reference'])
                <div class="reference">
                    <span class="muted">{{ $labels['reference'] }}</span>
                    <code id="error-reference">{{ $error['reference'] }}</code>
                    <button type="button" class="button ghost" data-copy hidden>{{ $labels['copy'] }}</button>
                </div>
            @endif

            <div class="actions">
                <a class="button primary" href="{{ $primary['href'] }}">{{ $primary['label'] }}</a>
                @if ($home)
                    <a class="button" href="/">{{ __('errors.labels.home') }}</a>
                @else
                    {{-- Shown only when there is a page to go back to. --}}
                    <a class="button" href="/" data-back hidden>{{ __('errors.labels.back') }}</a>
                @endif
            </div>

            @if ($error['support'])
                <a class="support" href="{{ $error['support']['href'] }}">{{ $error['support']['label'] }}</a>
            @endif
        </div>
    </main>

    <script>
        (function () {
            var back = document.querySelector('[data-back]');

            if (back && window.history.length > 1) {
                back.hidden = false;
                back.addEventListener('click', function (event) {
                    event.preventDefault();
                    window.history.back();
                });
            }

            var copy = document.querySelector('[data-copy]');

            if (copy && navigator.clipboard) {
                copy.hidden = false;
                copy.addEventListener('click', function () {
                    navigator.clipboard.writeText(document.getElementById('error-reference').textContent.trim()).then(function () {
                        copy.textContent = @json($labels['copied']);
                    });
                });
            }
        })();
    </script>
</body>

</html>
