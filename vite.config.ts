import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            refresh: true,
            fonts: [
                bunny('Poppins', {
                    weights: [400, 500, 600, 700],
                }),
                // `--font-bangla` (app.css) named this face, but nothing
                // ever bundled it -- it only ever rendered on a visitor
                // whose OS happened to already have a font of this exact
                // name installed. Self-hosted the same way Poppins is, so
                // Bangla text renders correctly everywhere, not by
                // accident of the visitor's platform (D6).
                bunny('Noto Sans Bengali', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        inertia(),
        react(),
        babel({
            presets: [reactCompilerPreset()],
        }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
    ]),
    server: {
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
            ],
        },
    },
    test: {
        // React Testing Library's matchers and per-test cleanup (P0-56). Each
        // test file still names its own environment.
        setupFiles: ['./resources/js/test/setup.ts'],
        // Node 25+ has its own `localStorage`, which hides jsdom's and breaks every
        // test that stores something in the browser. The tests use jsdom's.
        execArgv: ['--no-experimental-webstorage'],
    },
    lint: {
        ignorePatterns: [
            '**/vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
            // The storefront's own scripts, for shoppers: a separate app with its
            // own code, kept by whoever works on the storefront.
            'storefront/public/assets/js/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            '**/vendor/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
            // The developer documentation: hand-written static pages with their own shell.
            'docs/**/*.html',
            'docs/assets/**',
            // Generated export of the bd_locations table.
            'bd-locations.json',
            // Written by scripts/build-phone-rules.php.
            'resources/data/phone-rules.json',
            // Built by the storefront's `npm run build:css`.
            'storefront/public/assets/css/tailwind.css',
            // Tooling files owned by their generators, not by our style config.
            '.ai/**',
            '**/.claude/**',
            '.devcontainer/**',
            '.mcp.json',
            'boost.json',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            entryPoint: 'resources/css/app.css',
        },
    },
});
