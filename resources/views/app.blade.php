<!DOCTYPE html>
{{--
    The accent an administrator chose under Admin → Branding, painted before
    the stylesheet loads so the page never flashes the default first. Only
    ever `#rrggbb` values: `App\Domain\Settings\Branding` drops anything else,
    and they are escaped here regardless. `BrandingHead` keeps the same three
    properties in step after a save without a full reload.
--}}
@php($accent = $page['props']['branding']['accent'] ?? null)
@php($button = $page['props']['branding']['button'] ?? null)
@php($nav = $page['props']['branding']['nav'] ?? null)
@php($canvas =$page['props']['branding']['background'] ?? null)
@php($brandingStyle = (is_array($accent) ? "--brand-base: {$accent['color']}; --brand-on: {$accent['on']}; --brand-lifted-on: {$accent['lifted_on']};" : '').(is_array($button) ? " --button-base: {$button['color']}; --button-on: {$button['on']}; --button-lifted-on: {$button['lifted_on']};" : '').(is_array($nav) ? " --nav-base: {$nav['color']}; --nav-on: {$nav['on']}; --nav-lifted-on: {$nav['lifted_on']};" : '').(is_string($canvas) ? " --canvas-custom: {$canvas};" : ''))
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark']) @if ($brandingStyle !== '') style="{{ $brandingStyle }}" @endif>
    <head>
        <meta charset="utf-8">
        {{--
            `viewport-fit=cover` lets the page run under a phone's notch and home
            indicator, and keeps them clear itself through the `--safe-*`
            properties in resources/css/app.css (the top bar, the slide-out menu,
            sheets at the bottom of the screen).
        --}}
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">

        {{--
            The interface's lines, asked for first: they come from their own
            address, kept by the browser for a year, instead of inside this page
            (LinesOutsidePage). Started here, beside the scripts, not after them.
        --}}
        @php($linesAddress = \App\Support\Localization\LinesOutsidePage::address($page))
        @if ($linesAddress !== null)
            <link rel="preload" href="{{ $linesAddress }}" as="fetch" crossorigin="anonymous" fetchpriority="high">
        @endif

        {{--
            The browser's own colour round the page (a phone's status bar,
            Android's address bar) is the top bar's, so Banij reads as one
            surface up to the screen's edge. The bar is the brand's colour in
            light and dark alike (`.banij-bar` in resources/css/app.css, since
            2026-12-24), so both are the accent an administrator chose under
            Branding, else Banij's own. The media queries follow the device
            until the script below has run.
        --}}
        @php($barColour = is_array($accent) ? $accent['color'] : '#ca6330')
        <meta name="theme-color" content="{{ $barColour }}" media="(prefers-color-scheme: light)" data-theme="light">
        <meta name="theme-color" content="{{ $barColour }}" media="(prefers-color-scheme: dark)" data-theme="dark">

        {{--
            Added to a home screen, Banij opens on its own like an app, with the
            status bar in the colour above. Figures such as order numbers and
            amounts are not turned into telephone links by iOS; a number meant
            to be called is written as a `tel:` link on purpose.
        --}}
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="format-detection" content="telephone=no">

        {{--
            A device that says it is short of power or data (2 GB of memory or
            less, two cores or fewer, or data saver on) gets the lite look before
            anything is drawn: the same screens, without what costs such a
            device the most to draw (`html[data-lite]` in resources/css/motion.css).
        --}}
        <script>
            (function() {
                const device = navigator;
                const connection = device.connection || {};

                if (connection.saveData || (device.deviceMemory && device.deviceMemory <= 2) || (device.hardwareConcurrency && device.hardwareConcurrency <= 2)) {
                    document.documentElement.setAttribute('data-lite', '');
                }
            })();
        </script>

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{--
            The theme someone chose in Banij can differ from their device's, and
            can change without a page load. Both theme colours then follow the
            page's own theme, whatever the device says.
        --}}
        <script>
            (function() {
                const root = document.documentElement;
                const metas = document.querySelectorAll('meta[name="theme-color"]');
                const colours = {};

                metas.forEach((meta) => {
                    colours[meta.dataset.theme] = meta.content;
                });

                const sync = () => {
                    const colour = colours[root.classList.contains('dark') ? 'dark' : 'light'];

                    metas.forEach((meta) => meta.setAttribute('content', colour));
                };

                sync();
                new MutationObserver(sync).observe(root, { attributes: true, attributeFilter: ['class'] });
            })();
        </script>

        {{--
            A bounce past the top of the page shows the root's colour, which is
            the top bar's while the page is in its top half; past half way it is
            the page's own, so a bounce at the bottom is not orange
            (`:root:has(.banij-bar)` in resources/css/app.css).
        --}}
        <script>
            (function() {
                const root = document.documentElement;
                let queued = false;

                const mark = () => {
                    queued = false;
                    const room = root.scrollHeight - window.innerHeight;

                    root.toggleAttribute('data-past-half', room > 0 && window.scrollY > room / 2);
                };

                const queue = () => {
                    if (!queued) {
                        queued = true;
                        requestAnimationFrame(mark);
                    }
                };

                window.addEventListener('scroll', queue, { passive: true });
                window.addEventListener('resize', queue, { passive: true });
            })();
        </script>

        {{--
            How tall each section that loads late was the last time this browser
            showed it (resources/js/lib/skeleton/section-heights.ts): its skeleton
            takes that height from the first paint, so nothing below it moves
            when it fills. The widths are the stylesheet's own breakpoints.
        --}}
        <script>
            try {
                const step = [640, 768, 1024, 1280, 1536].filter((from) => window.innerWidth >= from).length;
                const heights = (JSON.parse(localStorage.getItem('late-sections:v1')) || {})[step] || {};

                for (const name in heights) {
                    if (/^[a-z-]+$/.test(name) && Number.isFinite(heights[name])) {
                        document.documentElement.style.setProperty('--late-' + name, heights[name] + 'px');
                    }
                }
            } catch {}
        </script>

        {{--
            Painted before the stylesheet loads, so the page never flashes a
            colour it is about to stop being.

            These two values must mirror `--background` in resources/css/app.css.
            They did not: this painted pure white while the light canvas is a warm
            off-white, and a near-black while the dark canvas is warmer still — so
            every load began with a flash of the wrong ground.
        --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html:not(.dark) {
                background-color: var(--canvas-custom, oklch(1 0 0));
            }

            html.dark {
                background-color: oklch(0.16 0.003 60);
            }
        </style>

        {{--
            The logo is all that says "Banij" on a sign-in page, so it is asked
            for before the scripts. Behind them it came last, seconds after the
            form on a slow connection.
        --}}
        @if (str_starts_with($page['component'] ?? '', 'auth/'))
            <link rel="preload" as="image" href="{{ $page['props']['branding']['logo_url'] ?? '/images/logo-screen.webp' }}" fetchpriority="high">
        @endif

        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        {{--
            Li Ador Noirrit, the Bangla face (Lipighor Font Foundry, EULA at
            lipighor.com/EULA.html). Written here rather than in app.css so the
            URLs come from `asset()`: a font url() inside the stylesheet resolves
            against the Vite dev server, which does not serve `public/`. The
            files live in `public/fonts`, and a face is only declared when its
            file exists. `unicode-range` keeps it to Bengali (plus the danda, the
            joiners conjuncts need and the Taka sign's block), so every Latin
            letter and digit is Poppins whatever the language (D132). Each face
            covers a range of weights, so no browser ever fakes a bold or a
            medium of its own, and the regular one is fetched with the page,
            before the text is drawn, as the ৳ of every amount needs it.
        --}}
        @php($banglaFaces = collect(['100 500' => 'Regular', '501 650' => 'SemiBold', '651 900' => 'Bold'])->filter(fn (string $style) => is_file(public_path("fonts/Li Ador Noirrit {$style}.ttf"))))
        @if ($banglaFaces->isNotEmpty())
            @if ($banglaFaces->contains('Regular'))
                <link rel="preload" href="{{ asset('fonts/'.rawurlencode('Li Ador Noirrit Regular.ttf')) }}" as="font" type="font/ttf" crossorigin>
            @endif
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
            </style>
        @endif

        @include('partials.page-not-loaded')

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>

            {{--
                One browser icon, from the shared branding contract. Inside the
                head slot because this is the fallback for when SSR is not
                running: with SSR, the rendered head carries the same keyed link,
                and rendering both would put two icons on the page. `data-inertia`
                lets the client-side <Head> adopt this element by its `favicon`
                key, so navigating never stacks a second link beside it.
            --}}
            @php($branding = $page['props']['branding'] ?? [])
            <link rel="icon" href="{{ $branding['favicon_url'] ?? '/favicon.svg' }}" type="{{ $branding['favicon_type'] ?? 'image/svg+xml' }}" data-inertia="favicon">
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        {{ \App\Support\Localization\LinesOutsidePage::root($page) }}
    </body>
</html>
