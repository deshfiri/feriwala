import { fileURLToPath } from 'node:url';
import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

const appEntry = fileURLToPath(
    new URL('./resources/js/app.tsx', import.meta.url),
);

type ModuleGraph = {
    getModuleInfo: (id: string) => { importedIds: string[] } | null;
};

/**
 * Packs what every page needs into two files: the libraries, which rarely
 * change, and Banij's own frame.
 *
 * Left to itself the bundler cut it by who else uses each piece, into some 240
 * files, most of them under 3 KB. A first visit asked for them six at a time,
 * so a sign-in page was still waiting for its logo after six seconds.
 */
function everyPageNeeds() {
    let needed: Set<string> | undefined;

    const isNeeded = (id: string, graph: ModuleGraph): boolean => {
        if (!needed) {
            needed = new Set([appEntry]);

            // Only what is imported outright: each page is fetched on its own.
            for (const module of needed) {
                graph
                    .getModuleInfo(module)
                    ?.importedIds.forEach((imported) => needed?.add(imported));
            }
        }

        return id !== appEntry && needed.has(id);
    };

    // The libraries first: a group takes along whatever its files import.
    return [
        {
            name: (id: string, graph: ModuleGraph) =>
                id.includes('/node_modules/') && isNeeded(id, graph)
                    ? 'vendor'
                    : null,
            priority: 2,
        },
        {
            name: (id: string, graph: ModuleGraph) =>
                isNeeded(id, graph) ? 'shell' : null,
            priority: 1,
        },
    ];
}

export default defineConfig(({ isSsrBuild }) => ({
    build: isSsrBuild
        ? {}
        : {
              rolldownOptions: {
                  output: {
                      codeSplitting: { groups: everyPageNeeds() },
                  },
              },
          },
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
            // The bank directory, bundled byte-identical to what was received (see its NOTICE.md).
            'database/data/bangladesh-bank/bdbanks.json',
            // Written by scripts/build-phone-rules.php.
            'resources/data/phone-rules.json',
            // Written by scripts/trace-skeletons.mjs.
            'resources/js/skeletons/**',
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
}));
