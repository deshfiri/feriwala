// @vitest-environment jsdom

import { beforeEach, describe, expect, it } from 'vitest';
import type { Trace } from '@/lib/skeleton/trace';
import { keepsSomething, putBackWhatStays } from '@/lib/skeleton/what-stays';

const menu = (lit: string) =>
    `<nav data-stays="settings-menu" id="menu">${[
        'profile',
        'security',
        'appearance',
    ]
        .map(
            (name) =>
                `<a href="/settings/${name}" id="${name}" class="entry ${name === lit ? 'lit' : ''}"${name === lit ? ' aria-current="page"' : ''}>${name}</a>`,
        )
        .join('')}</nav>`;
const traceWith = (head: string): Trace => ({ heads: [head], pieces: [[0]] });

describe('what is the same on the next screen', () => {
    let page: HTMLElement;
    let skeleton: HTMLElement;

    beforeEach(() => {
        document.body.innerHTML = `<main>${menu('profile')}<p>Your name</p></main>
            <div><nav data-stays="settings-menu" class="bars"></nav><p data-stays="something-else" class="bars"></p><i class="sk-t"></i></div>`;
        [page, skeleton] = Array.from(document.body.children) as HTMLElement[];
    });

    it('is known from the trace of the screen being opened', () => {
        expect(
            keepsSomething(
                traceWith('nav class="x" data-stays="settings-menu"'),
                page,
                '/settings/appearance',
            ),
        ).toBe(true);
        // Another menu altogether, or none.
        expect(
            keepsSomething(
                traceWith('nav data-stays="website-menu"'),
                page,
                '/websites/1',
            ),
        ).toBe(false);
        expect(
            keepsSomething(traceWith('nav class="x"'), page, '/settings'),
        ).toBe(false);
    });

    it('is the real thing in the skeleton, and the rest is still bars', () => {
        putBackWhatStays(skeleton, page, '/settings/appearance');

        const kept = skeleton.querySelector('[data-stays="settings-menu"]');
        expect(kept?.textContent).toBe('profilesecurityappearance');
        expect(kept).toHaveAttribute('data-kept');
        // Nothing of that name is on this page: left as it was.
        expect(
            skeleton.querySelector('[data-stays="something-else"]'),
        ).toHaveClass('bars');
        expect(skeleton.querySelector('.sk-t')).not.toBeNull();
    });

    it('lights the entry that was pressed, and only that one', () => {
        putBackWhatStays(skeleton, page, '/settings/appearance');

        const lit = skeleton.querySelectorAll('.lit');
        expect(lit).toHaveLength(1);
        expect(lit[0].textContent).toBe('appearance');
        expect(lit[0]).toHaveAttribute('aria-current', 'page');
        expect(skeleton.querySelectorAll('[aria-current]')).toHaveLength(1);
        // The menu on the page itself is not touched.
        expect(page.querySelector('.lit')?.textContent).toBe('profile');
    });

    it('never leaves two things of one id on the page', () => {
        putBackWhatStays(skeleton, page, '/settings/appearance');

        expect(skeleton.querySelectorAll('[id]')).toHaveLength(0);
        expect(document.querySelectorAll('#menu')).toHaveLength(1);
    });

    it('goes when the next screen is about something else of the same kind', () => {
        page.innerHTML =
            '<p data-stays="website-heading" data-stays-for="SHOP-A">Shop A</p>';
        skeleton.innerHTML =
            '<p data-stays="website-heading" class="bars"></p>';
        const trace = traceWith(
            'p data-stays="website-heading" data-stays-for=""',
        );

        // Another website's page: Shop A's name is not shown over it.
        putBackWhatStays(skeleton, page, '/websites/SHOP-B/marketing');
        expect(skeleton.textContent).toBe('');
        expect(keepsSomething(trace, page, '/websites/SHOP-B')).toBe(false);

        putBackWhatStays(skeleton, page, '/websites/SHOP-A/marketing');
        expect(skeleton.textContent).toBe('Shop A');
        expect(keepsSomething(trace, page, '/websites/SHOP-A/marketing')).toBe(
            true,
        );
    });
});
