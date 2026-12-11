@php
    /*
     * The page shown when an error has to fill the whole window: the address
     * was opened directly, or the screen could not draw its pop-up. The same
     * explanation as the pop-up (App\Support\Errors\ErrorPresenter) and the
     * same layout: an icon, what happened, why, what to do, and the buttons
     * that help.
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
    // A way back to the dashboard, unless the main button already is one.
    $home = ($action['key'] ?? null) !== 'dashboard';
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
        .icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 2.5rem;
            height: 2.5rem;
            margin-bottom: 1rem;
            border-radius: 0.5rem;
            background: var(--brand-subtle);
            color: var(--brand);
        }

        .icon.server {
            background: var(--destructive-subtle);
            color: var(--destructive);
        }

        .icon svg {
            width: 1.25rem;
            height: 1.25rem;
        }

        .reason {
            margin: 0.375rem 0 0;
        }

        .solution {
            margin-top: 1.25rem;
            padding-top: 1.25rem;
            border-top: 1px solid var(--border);
        }

        .solution h2 {
            margin: 0 0 0.25rem;
            font-size: 0.875rem;
            font-weight: 600;
        }

        .solution p {
            margin: 0;
        }

        .meta {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 0.5rem;
            margin-top: 1.25rem;
        }

        .meta code {
            color: var(--foreground);
            font-family: ui-monospace, 'SF Mono', Menlo, monospace;
            font-weight: 600;
            user-select: all;
        }
    </style>
</head>

<body>
    @if ($logo)
        <img class="logo" src="{{ $logo }}" alt="{{ $brand }}" width="92" height="32">
    @else
        <p class="logo-text">{{ $brand }}</p>
    @endif

    <section class="card" role="alert" aria-labelledby="error-title">
        <div class="card-body">
            <div @class(['icon', 'server' => $tone === 'server']) aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">{!! $icon !!}</svg>
            </div>

            <h1 id="error-title">{{ $error['title'] }}</h1>
            <p class="reason muted">{{ $error['reason'] }}</p>

            <div class="solution">
                <h2>{{ $labels['solution'] }}</h2>
                <p>{{ $error['solution'] }}</p>
            </div>

            <div class="meta footnote">
                <span>{{ __('errors.labels.code', ['status' => $error['status']]) }}</span>
                @if ($error['reference'])
                    <span>{{ $labels['reference'] }}: <code>{{ $error['reference'] }}</code></span>
                @endif
            </div>
        </div>

        <div class="card-footer">
            @if ($error['support'])
                <a class="button ghost" href="{{ $error['support']['href'] }}">{{ $error['support']['label'] }}</a>
            @endif
            @if ($home)
                <a @class(['button', 'primary' => ! ($action['href'] ?? null) && ! $retry]) href="/">{{ __('errors.labels.home') }}</a>
            @endif
            @if ($action['href'] ?? null)
                <a class="button primary" href="{{ $action['href'] }}">{{ $action['label'] }}</a>
            @elseif ($retry)
                <a class="button primary" href="">{{ $action['label'] ?? $labels['retry'] }}</a>
            @endif
        </div>
    </section>

    <p class="footnote">© {{ date('Y') }} {{ $brand }}</p>
</body>

</html>
