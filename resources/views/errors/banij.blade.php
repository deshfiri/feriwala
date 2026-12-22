@php
    /*
     * The page shown when an error has to fill the whole window: the address
     * was opened directly, or the screen could not draw its pop-up. The same
     * explanation as the pop-up (App\Support\Errors\ErrorPresenter), on the page
     * itself (owner, 2026-12-22, from three designs): the error's number large
     * in Banij's colour, the title, what happened and what to do in one short
     * paragraph, and the buttons. No logo, box, icon or animation, and no small
     * print: a reference is shown only for a fault on Banij's side, where
     * support needs it.
     *
     * In the theme the person chose in Banij (the `appearance` cookie, as
     * app.blade.php reads it), on a plain ground, in Banij's own fonts and
     * colours (errors/partials/frame).
     *
     * @var array $error
     */
    $brand = 'Banij';
    $labels = $error['labels'];

    $appearance = request()->cookie('appearance');
    $appearance = in_array($appearance, ['light', 'dark', 'system'], true) ? $appearance : 'system';

    $tone = $error['tone'] ?? 'warning';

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
        .page {
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 100%;
            max-width: 28rem;
            padding-bottom: 4rem;
            text-align: center;
        }

        .number {
            margin: 0;
            color: var(--brand);
            font-size: clamp(5.5rem, 4.5rem + 5vw, 8rem);
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            letter-spacing: -0.04em;
            line-height: 1;
        }

        .number.server {
            color: var(--destructive);
        }

        h1 {
            margin-top: 1rem;
            font-size: 1.5rem;
            line-height: 1.3;
            text-wrap: balance;
        }

        .lead {
            margin: 0.625rem 0 0;
            max-width: 24rem;
            text-wrap: pretty;
        }

        .lead strong {
            color: var(--foreground);
            font-weight: 500;
        }

        .reference {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            margin-top: 1rem;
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
            margin-top: 1.75rem;
        }

        @media (min-width: 30rem) {
            .actions {
                display: flex;
                justify-content: center;
            }
        }

        .support {
            display: inline-block;
            margin-top: 0.875rem;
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
    <main class="page" role="alert" aria-labelledby="error-title">
            <p @class(['number', 'server' => $tone === 'server']) aria-label="{{ __('errors.labels.code', ['status' => $error['status']]) }}">{{ $error['status'] }}</p>
            <h1 id="error-title">{{ $error['title'] }}</h1>
            <p class="lead muted">{{ $error['reason'] }} <strong>{{ $error['solution'] }}</strong></p>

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
