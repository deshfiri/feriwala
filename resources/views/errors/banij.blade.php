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
    // The main button: what helps, else the way home. One that changes
    // something (ending a partner visit) is sent as a form, with the session's
    // token.
    $primary = match (true) {
        (bool) ($action['href'] ?? null) => ['href' => $action['href'], 'label' => $action['label'], 'post' => ($action['method'] ?? 'get') === 'post'],
        $retry => ['href' => '', 'label' => $action['label'] ?? $labels['retry'], 'post' => false],
        default => ['href' => '/', 'label' => __('errors.labels.home'), 'post' => false],
    };

    /*
     * Beside it, one more way out. Viewing a partner: their dashboard, where
     * the visit goes on. Otherwise the way home, unless the main button
     * already is one; and then "Go back", to the page this one was opened
     * from, as the browser said (`Referer`) and only on this site. Never the
     * browser's own history: that steps back into this same refusal, or into
     * a copy of the maintenance page it kept from a deploy (owner,
     * 2026-12-22).
     */
    $request = request();
    $referer = (string) $request->headers->get('referer');
    $back = $referer !== ''
        && parse_url($referer, PHP_URL_HOST) === $request->getHost()
        && rtrim(strtok($referer, '#'), '/') !== rtrim($request->fullUrl(), '/')
            ? $referer
            : null;
    $second = match (true) {
        $error['kind'] === 'viewing_as_partner' => ['href' => route('dashboard'), 'label' => __('errors.labels.partner_dashboard')],
        ($action['key'] ?? null) !== 'dashboard' && $primary['href'] !== '/' => ['href' => '/', 'label' => __('errors.labels.home')],
        $back !== null => ['href' => $back, 'label' => __('errors.labels.back')],
        default => null,
    };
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
            font-size: 3.5rem;
            font-weight: 600;
            font-variant-numeric: tabular-nums;
            letter-spacing: -0.02em;
            line-height: 1;
        }

        .number.server {
            color: var(--destructive);
        }

        h1 {
            margin-top: 0.75rem;
            font-size: 1.25rem;
            line-height: 1.3;
            text-wrap: balance;
        }

        .lead {
            margin: 0.5rem 0 0;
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

        .actions-form {
            display: contents;
        }

        .actions {
            display: grid;
            gap: 0.5rem;
            width: 100%;
            margin-top: 1.5rem;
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
                @if ($primary['post'])
                    <form method="post" action="{{ $primary['href'] }}" class="actions-form">
                        @csrf
                        <button type="submit" class="button primary">{{ $primary['label'] }}</button>
                    </form>
                @else
                    <a class="button primary" href="{{ $primary['href'] }}">{{ $primary['label'] }}</a>
                @endif
                @if ($second)
                    <a class="button" href="{{ $second['href'] }}">{{ $second['label'] }}</a>
                @endif
            </div>

            @if ($error['support'])
                <a class="support" href="{{ $error['support']['href'] }}">{{ $error['support']['label'] }}</a>
            @endif
    </main>

    <script>
        (function () {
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
