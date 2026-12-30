// @vitest-environment jsdom

import { render } from '@testing-library/react';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import * as icons from '@/components/icons';

describe("Banij's icons", () => {
    it.each(Object.entries(icons))(
        'draws %s as a rounded outline that leaves its weight to the one rule',
        (_name, Icon) => {
            const { container } = render(<Icon aria-hidden="true" />);
            const svg = container.querySelector('svg')!;

            expect(svg).toHaveClass('lucide');
            expect(svg).toHaveAttribute('fill', 'none');
            expect(svg).toHaveAttribute('stroke-linecap', 'round');
            expect(svg).toHaveAttribute('stroke-linejoin', 'round');
            expect(svg).toHaveAttribute('stroke-width', '2');
            expect(svg.children.length).toBeGreaterThan(0);

            for (const shape of svg.children) {
                expect(shape).not.toHaveAttribute('stroke-width');
            }
        },
    );

    it('are given one weight', () => {
        expect(readFileSync('resources/css/app.css', 'utf8')).toMatch(
            /\.lucide\[stroke-width='2'\]\s*\{\s*stroke-width: 1\.75;/,
        );
    });

    it('are never squeezed by the words beside them', () => {
        expect(readFileSync('resources/css/app.css', 'utf8')).toMatch(
            /\.lucide\s*\{\s*flex-shrink: 0;/,
        );
    });

    it('are the only ones a screen shows: none takes an icon from lucide-react', () => {
        const root = 'resources/js';
        const allowed = /^components\/(ui\/|icons\.(ts|test\.tsx)$)/;

        const strays = readdirSync(root, { recursive: true })
            .map(String)
            .filter((file) => /\.tsx?$/.test(file) && !allowed.test(file))
            .filter((file) =>
                /from ['"]lucide-react['"]/.test(
                    readFileSync(join(root, file), 'utf8'),
                ),
            );

        expect(strays).toEqual([]);
    });

    it('give every card of the Settings page one of its own', () => {
        const cards = [
            ...readFileSync(
                'app/Http/Controllers/Admin/SettingsController.php',
                'utf8',
            ).matchAll(/'key' => '(\w+)',\s*'title'/g),
        ].map(([, key]) => key);
        const page = readFileSync(
            'resources/js/pages/admin/settings/index.tsx',
            'utf8',
        );

        expect(cards.length).toBeGreaterThan(20);
        expect(cards.filter((key) => !page.includes(` ${key}: `))).toEqual([]);
    });
});
