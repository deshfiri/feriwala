// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            on: vi.fn(() => () => {}),
        },
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        usePage: () => ({
            url: '/content-library',
            props: { translations: {} },
        }),
    };
});

import ContentLibraryIndex from './index';
import ContentLibraryProduct from './show';

const product = {
    slug: 'cotton-pants',
    name: 'Cotton Pants',
    bpc: 'BPC-PANTS',
    category: 'Clothing',
    image: null,
};

const paginator = (
    data: Parameters<typeof ContentLibraryIndex>[0]['products']['data'],
) => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 24,
    from: data.length ? 1 : null,
    to: data.length || null,
    total: data.length,
});

afterEach(cleanup);

describe('the partner’s Content Library', () => {
    it('shows each product with its newest release and opens its content', () => {
        render(
            <ContentLibraryIndex
                products={paginator([
                    {
                        ...product,
                        latest_title: 'Eid pictures',
                        latest_at: '2026-12-20T10:00:00+06:00',
                        releases_count: 3,
                    },
                ])}
                filters={{ search: '' }}
            />,
        );

        const card = screen.getByRole('link', { name: /Cotton Pants/ });

        expect(card.getAttribute('href')).toBe('/content-library/cotton-pants');
        expect(card.textContent).toContain('BPC-PANTS');
        expect(card.textContent).toContain('Eid pictures');
    });

    it('says when a search finds nothing, apart from a library with nothing yet', () => {
        const { rerender } = render(
            <ContentLibraryIndex
                products={paginator([])}
                filters={{ search: 'zzz' }}
            />,
        );
        expect(screen.getByText('content_library.no_matches')).toBeTruthy();

        rerender(
            <ContentLibraryIndex
                products={paginator([])}
                filters={{ search: '' }}
            />,
        );
        expect(screen.getByText('content_library.partner.empty')).toBeTruthy();
    });

    it('marks only the newest release as the latest', () => {
        render(
            <ContentLibraryProduct
                product={product}
                releases={[
                    {
                        id: 'b',
                        title: 'Eid pictures',
                        published_at: '2026-12-20T10:00:00+06:00',
                        blocks: [{ type: 'text', text: 'New photos' }],
                    },
                    {
                        id: 'a',
                        title: 'Care guide',
                        published_at: '2026-12-10T10:00:00+06:00',
                        blocks: [{ type: 'text', text: 'Wash cold' }],
                    },
                ]}
            />,
        );

        expect(
            screen.getAllByText('content_library.partner.latest'),
        ).toHaveLength(1);
        expect(
            screen
                .getAllByRole('heading', { level: 2 })
                .map((heading) => heading.textContent),
        ).toEqual(['Eid pictures', 'Care guide']);
        expect(screen.getByText('Wash cold')).toBeTruthy();
    });
});
