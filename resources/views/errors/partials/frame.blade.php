@php
    /*
     * What every standalone Banij page (an error that fills the window, the
     * maintenance page) shares with the app itself: its English and Bangla
     * fonts, its colour tokens (mirrored from resources/css/app.css, light and
     * `.dark`), the accent and button colours an administrator chose, and its
     * card and button styles. Plain grounds, no decoration: these pages should
     * look like any other Banij screen.
     *
     * Nothing here can fail the page. A missing build, database or font file
     * only means the default colour or the next font in the list.
     */
    /*
     * The maintenance page passes `standalone`: it must not wait on a database
     * that may be down, nor carry a link to fetch. Its fonts come only from
     * @font-face rules, which fall back to the next font when a file is missing.
     */
    $standalone ??= false;

    try {
        $viteFonts = (string) app(\Illuminate\Foundation\Vite::class)->fonts();
    } catch (\Throwable) {
        $viteFonts = '';
    }

    if ($standalone) {
        $viteFonts = (string) preg_replace('/<link\b[^>]*>\s*/i', '', $viteFonts);
    }

    try {
        if ($standalone) {
            throw new \RuntimeException('Default colours.');
        }

        $branding = app(\App\Domain\Settings\Branding::class);
        $accent = $branding->accent();
        $button = $branding->button();
        $brandHex = $accent->hex();
        $buttonHex = $button->hex();
        $buttonOn = $button->onColor();
        $buttonLiftedOn = $button->onLiftedColor();
    } catch (\Throwable) {
        [$brandHex, $buttonHex, $buttonOn, $buttonLiftedOn] = ['#ca6330', '#ca6330', '#ffffff', '#ffffff'];
    }

    $banglaFaces = collect([400 => 'Regular', 600 => 'SemiBold', 700 => 'Bold'])
        ->filter(fn (string $style) => is_file(public_path("fonts/Li Ador Noirrit {$style}.ttf")));
@endphp
{!! $viteFonts !!}
<style>
    @foreach ($banglaFaces as $weight => $style)
        @font-face {
            font-family: 'Li Ador Noirrit';
            src: url('{{ asset('fonts/'.rawurlencode("Li Ador Noirrit {$style}.ttf")) }}') format('truetype');
            font-weight: {{ $weight }};
            font-style: normal;
            font-display: swap;
            unicode-range: U+0964-0965, U+0980-09FF, U+200C-200D, U+25CC;
        }
    @endforeach

    :root {
        color-scheme: light;
        --brand-base: {{ $brandHex }};
        --button-base: {{ $buttonHex }};
        --button-on: {{ $buttonOn }};
        --brand: var(--brand-base);
        --brand-subtle: color-mix(in srgb, var(--brand-base) 8%, white);
        --primary: var(--button-base);
        --primary-foreground: var(--button-on);
        --background: oklch(1 0 0);
        --foreground: oklch(0.2 0.005 55);
        --card: oklch(1 0 0);
        --muted: oklch(0.965 0 0);
        --muted-foreground: oklch(0.52 0.005 65);
        --border: oklch(0.922 0 0);
        --popover: oklch(1 0 0);
        --accent: oklch(0.965 0 0);
        --elevation-soft: oklch(0.25 0.01 60 / 0.05);
        --elevation-strong: oklch(0.25 0.01 60 / 0.12);
        --destructive: oklch(0.54 0.19 27);
        --destructive-subtle: color-mix(in srgb, var(--destructive) 8%, white);
    }

    html.dark {
        color-scheme: dark;
        --brand: color-mix(in srgb, var(--brand-base) 75%, white);
        --brand-subtle: color-mix(in srgb, var(--brand) 14%, transparent);
        --primary: color-mix(in srgb, var(--button-base) 75%, white);
        --primary-foreground: {{ $buttonLiftedOn }};
        --background: oklch(0.16 0.003 60);
        --foreground: oklch(0.96 0.003 75);
        --card: oklch(0.2 0.004 60);
        --muted: oklch(0.265 0.004 60);
        --muted-foreground: oklch(0.69 0.008 70);
        --border: oklch(0.285 0.005 60);
        --popover: oklch(0.225 0.004 60);
        --accent: oklch(0.265 0.004 60);
        --elevation-soft: oklch(0 0 0 / 0.28);
        --elevation-strong: oklch(0 0 0 / 0.5);
        --destructive: oklch(0.6 0.17 27);
        --destructive-subtle: color-mix(in srgb, var(--destructive) 14%, transparent);
    }

    /* "System" on a page that runs no script: the device's own setting decides. */
    @media (prefers-color-scheme: dark) {
        html.system {
            color-scheme: dark;
            --brand: color-mix(in srgb, var(--brand-base) 75%, white);
            --brand-subtle: color-mix(in srgb, var(--brand) 14%, transparent);
            --primary: color-mix(in srgb, var(--button-base) 75%, white);
            --primary-foreground: {{ $buttonLiftedOn }};
            --background: oklch(0.16 0.003 60);
            --foreground: oklch(0.96 0.003 75);
            --card: oklch(0.2 0.004 60);
            --muted: oklch(0.265 0.004 60);
            --muted-foreground: oklch(0.69 0.008 70);
            --border: oklch(0.285 0.005 60);
            --popover: oklch(0.225 0.004 60);
            --accent: oklch(0.265 0.004 60);
            --elevation-soft: oklch(0 0 0 / 0.28);
            --elevation-strong: oklch(0 0 0 / 0.5);
            --destructive: oklch(0.6 0.17 27);
            --destructive-subtle: color-mix(in srgb, var(--destructive) 14%, transparent);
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
        justify-content: center;
        gap: 1.5rem;
        padding: 2rem 1rem;
        color: var(--foreground);
        font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Li Ador Noirrit', 'Noto Sans Bengali', sans-serif;
        font-size: 0.875rem;
        line-height: 1.5;
        -webkit-font-smoothing: antialiased;
    }

    :lang(bn) {
        font-family: 'Li Ador Noirrit', system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans Bengali', 'Hind Siliguri', sans-serif;
    }

    .logo {
        display: block;
        height: 2rem;
        width: auto;
    }

    .logo-text {
        margin: 0;
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--brand);
    }

    .card {
        width: 100%;
        max-width: 28rem;
        border: 1px solid var(--border);
        border-radius: 0.75rem;
        background: var(--card);
        box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05);
    }

    .card-body {
        padding: 1.5rem;
    }

    .card-footer {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: 0.5rem;
        padding: 1rem 1.5rem;
        border-top: 1px solid var(--border);
    }

    h1 {
        margin: 0;
        font-size: 1.125rem;
        font-weight: 600;
        line-height: 1.4;
    }

    .muted {
        color: var(--muted-foreground);
    }

    /* As every Banij button (ui/button, skinned in app.css): one height, a firmer
       label, the same hover, a soft lift on the solid one and a press. */
    .button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        height: 2.25rem;
        padding: 0 1rem;
        border: 1px solid var(--border);
        border-radius: calc(0.5rem - 2px);
        background: var(--background);
        color: var(--foreground);
        font: inherit;
        font-weight: 600;
        letter-spacing: -0.005em;
        text-decoration: none;
        white-space: nowrap;
        cursor: pointer;
        box-shadow: 0 1px 2px 0 var(--elevation-soft);
        transition:
            background-color 0.15s ease,
            color 0.15s ease,
            border-color 0.15s ease,
            box-shadow 0.15s ease,
            transform 0.08s ease;
    }

    .button:hover {
        border-color: color-mix(in srgb, var(--foreground) 22%, transparent);
        background: var(--accent);
    }

    .button:active {
        transform: translateY(1px);
    }

    .button:focus-visible {
        outline: none;
        border-color: var(--brand);
        box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 50%, transparent);
    }

    .button.primary {
        border-color: transparent;
        background: var(--primary);
        color: var(--primary-foreground);
        box-shadow:
            inset 0 1px 0 rgb(255 255 255 / 0.1),
            0 1px 2px rgb(0 0 0 / 0.14);
    }

    .button.primary:hover {
        background: color-mix(in srgb, var(--primary) 90%, transparent);
    }

    .button.ghost {
        border-color: transparent;
        background: transparent;
        box-shadow: none;
    }

    .button.ghost:hover {
        background: var(--accent);
    }

    .footnote {
        margin: 0;
        color: var(--muted-foreground);
        font-size: 0.75rem;
    }
</style>
