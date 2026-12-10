@php
    /*
     * The page shown when an error has to fill the whole window: the address
     * was opened directly, or the screen could not draw its pop-up. Same
     * explanation as the pop-up (App\Support\Errors\ErrorPresenter), in the
     * maintenance page's design, and needs nothing from outside itself.
     *
     * @var array $error
     */
    $logoFile = resource_path('images/brand/banij-logo.png');
    $logo = is_readable($logoFile) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile)) : null;
    $brand = 'Banij';
    $labels = $error['labels'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $error['title'] }} | {{ $brand }}</title>

    <style>
        :root {
            color-scheme: light dark;
            --background: #fbf7f2;
            --surface: #ffffff;
            --border: rgba(28, 25, 23, 0.1);
            --text: #1c1917;
            --muted: #6b645d;
            --brand: #ca6330;
            --brand-2: #f0a15e;
            --brand-soft: rgba(202, 99, 48, 0.1);
            --glow-1: rgba(240, 161, 94, 0.32);
            --glow-2: rgba(202, 99, 48, 0.16);
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --background: #14110f;
                --surface: #1c1815;
                --border: rgba(255, 255, 255, 0.1);
                --text: #f6f2ee;
                --muted: #aaa29b;
                --brand: #ea8650;
                --brand-2: #f3b27a;
                --brand-soft: rgba(234, 134, 80, 0.14);
                --glow-1: rgba(234, 134, 80, 0.2);
                --glow-2: rgba(243, 178, 122, 0.08);
            }
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            background: var(--background);
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 2rem 1.25rem 1.5rem;
            color: var(--text);
            font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans Bengali", Helvetica, Arial, sans-serif;
            line-height: 1.55;
            -webkit-font-smoothing: antialiased;
        }

        .bg {
            position: fixed;
            inset: 0;
            pointer-events: none;
            background:
                radial-gradient(40rem 28rem at 15% -10%, var(--glow-1), transparent 70%),
                radial-gradient(36rem 26rem at 95% 110%, var(--glow-2), transparent 70%);
        }

        header,
        main,
        footer {
            position: relative;
            width: 100%;
            max-width: 32rem;
        }

        header {
            display: flex;
            justify-content: center;
        }

        .logo {
            display: block;
            height: 2.5rem;
            width: auto;
        }

        .logo-text {
            margin: 0;
            font-size: 1.75rem;
            font-weight: 800;
            color: var(--brand);
        }

        main {
            flex: 1;
            display: flex;
            align-items: center;
            padding: 2rem 0;
        }

        .card {
            width: 100%;
            padding: 2rem 1.75rem 1.5rem;
            border: 1px solid var(--border);
            border-radius: 1.25rem;
            background: var(--surface);
            box-shadow: 0 20px 50px -24px rgba(28, 25, 23, 0.25);
            text-align: center;
        }

        .status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 3.5rem;
            height: 3.5rem;
            margin: 0 auto 1rem;
            border-radius: 1rem;
            background: var(--brand-soft);
            color: var(--brand);
            font-size: 1.125rem;
            font-weight: 800;
        }

        h1 {
            margin: 0 0 0.5rem;
            font-size: clamp(1.375rem, 5vw, 1.75rem);
            font-weight: 800;
            line-height: 1.2;
            letter-spacing: -0.02em;
        }

        .reason {
            margin: 0 0 1.25rem;
            color: var(--muted);
        }

        .solution {
            margin: 0 0 1.5rem;
            padding: 0.875rem 1rem;
            border-radius: 0.875rem;
            background: var(--brand-soft);
            text-align: left;
            font-size: 0.9375rem;
        }

        .solution strong {
            display: block;
            margin-bottom: 0.125rem;
            color: var(--brand);
            font-size: 0.75rem;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            justify-content: center;
        }

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 2.5rem;
            padding: 0 1.125rem;
            border: 1px solid var(--border);
            border-radius: 0.625rem;
            background: transparent;
            color: var(--text);
            font: inherit;
            font-size: 0.875rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }

        .button.primary {
            border-color: var(--brand);
            background: var(--brand);
            color: #fff;
        }

        .reference {
            margin: 1.5rem 0 0;
            padding-top: 1rem;
            border-top: 1px dashed var(--border);
            color: var(--muted);
            font-size: 0.8125rem;
        }

        .reference code {
            padding: 0.125rem 0.375rem;
            border-radius: 0.375rem;
            background: var(--brand-soft);
            color: var(--text);
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-weight: 600;
            user-select: all;
        }

        footer {
            text-align: center;
            color: var(--muted);
            font-size: 0.75rem;
        }
    </style>
</head>

<body>
    <div class="bg" aria-hidden="true"></div>

    <header>
        @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="{{ $brand }}" width="114" height="40">
        @else
            <p class="logo-text">{{ $brand }}</p>
        @endif
    </header>

    <main>
        <section class="card" role="alert" aria-labelledby="error-title">
            <div class="status" aria-hidden="true">{{ $error['status'] }}</div>
            <h1 id="error-title">{{ $error['title'] }}</h1>
            <p class="reason">{{ $error['reason'] }}</p>

            <div class="solution">
                <strong>{{ $labels['solution'] }}</strong>
                {{ $error['solution'] }}
            </div>

            <div class="actions">
                @if ($error['action'] && $error['action']['href'])
                    <a class="button primary" href="{{ $error['action']['href'] }}">{{ $error['action']['label'] }}</a>
                @elseif ($error['retry'] || ($error['action']['key'] ?? null) === 'reload')
                    <a class="button primary" href="">{{ $error['action']['label'] ?? $labels['retry'] }}</a>
                @endif
                @if ($error['support'])
                    <a class="button" href="{{ $error['support']['href'] }}">{{ $error['support']['label'] }}</a>
                @endif
                <a class="button" href="/">{{ __('errors.labels.home') }}</a>
            </div>

            @if ($error['reference'])
                <p class="reference">{{ $labels['reference'] }}: <code>{{ $error['reference'] }}</code></p>
            @endif
        </section>
    </main>

    <footer>© {{ date('Y') }} {{ $brand }}</footer>
</body>

</html>
