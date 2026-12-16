// @vitest-environment jsdom

import { act, cleanup, render, screen } from '@testing-library/react';
import { hydrateRoot } from 'react-dom/client';
import { renderToString } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {}, ...page.props } }),
    Deferred: ({
        data,
        fallback,
        children,
    }: {
        data: string;
        fallback: React.ReactNode;
        children: React.ReactNode;
    }) => (page.props[data] === undefined ? fallback : children),
}));

const { default: LateSection } = await import('./late-section');
const { default: FetchedSection } = await import('./fetched-section');
const { forgetAll, recall, remember, sectionKey } =
    await import('@/lib/skeleton/memory');

const shape = {
    table: {
        heads: ['div class="shipped"'],
        pieces: [[0, '2 3'] as [number, string]],
    },
};
const section = (
    <LateSection name="sales" shape={shape} data="charts">
        <div className="chart">Sales this month</div>
    </LateSection>
);
const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

describe('a section whose data comes late', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        forgetAll();
        localStorage.clear();
        page.props = {};
    });

    afterEach(() => vi.useRealTimers());

    it('stands in the shape shipped for it, as tall as it was the last time', () => {
        const { container } = render(section);

        expect(container.querySelector('.shipped')).not.toBeNull();
        expect(container.firstElementChild).toHaveStyle({
            height: 'var(--late-sales)',
        });
        expect(screen.queryByText('Sales this month')).toBeNull();
    });

    it('is remembered once it is there, and drawn from that the next time', async () => {
        page.props = { charts: {} };
        const { container } = render(section);

        expect(screen.getByText('Sales this month')).toBeInTheDocument();
        expect(container.firstElementChild).not.toHaveAttribute('style');
        await wait(600);
        expect(recall(sectionKey('sales'))?.heads[0]).toContain('chart');
        expect(
            JSON.parse(localStorage.getItem('late-sections:v1') ?? '{}'),
        ).toEqual({ 3: { sales: 0 } });

        cleanup();
        page.props = {};
        const again = render(section).container;

        expect(again.querySelector('[data-skeleton] .chart')).not.toBeNull();
        expect(again.querySelector('.shipped')).toBeNull();
        // Its look, and not a word of it.
        expect(again.textContent).not.toContain('Sales');
    });

    it('does not remember one that could not be worked out', async () => {
        page.props = { charts: { error: true } };
        render(section);
        await wait(1000);

        expect(recall(sectionKey('sales'))).toBeNull();
    });

    it('leaves what the server painted as it is', async () => {
        const root = document.createElement('div');
        root.innerHTML = renderToString(section);
        document.body.append(root);
        remember(sectionKey('sales'), {
            heads: ['div class="remembered"'],
            pieces: [[0]],
        });
        const complaints = vi.spyOn(console, 'error');

        const app = await act(async () => hydrateRoot(root, section));

        expect(complaints).not.toHaveBeenCalled();
        expect(root.querySelector('.shipped')).not.toBeNull();
        expect(root.querySelector('.remembered')).toBeNull();
        act(() => app.unmount());
        root.remove();
    });

    it('does the same for what a window fetches after it opens', () => {
        const drawer = (content: object | null) => (
            <FetchedSection
                name="order"
                shape={shape}
                content={content}
                as="ul"
                className="divide-y"
            >
                <li>ORD-1</li>
            </FetchedSection>
        );
        const { container, rerender } = render(drawer(null));

        expect(screen.getByRole('status')).toBeInTheDocument();
        expect(
            container.querySelector('ul.divide-y[data-skeleton] .shipped'),
        ).not.toBeNull();

        rerender(drawer({}));
        expect(container.querySelector('[data-skeleton]')).toBeNull();
        expect(container.querySelector('ul.divide-y')).toHaveTextContent(
            'ORD-1',
        );
    });
});
