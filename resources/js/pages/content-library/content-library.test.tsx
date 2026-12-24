// @vitest-environment jsdom
import {
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            replace: vi.fn(),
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

import type {
    ContentPage,
    ContentProduct,
    ContentRow,
} from '@/types/content-library';
import { takeLibraryChanged } from '@/lib/content-library';
import ContentLibraryIndex from './index';
import ContentLibraryProduct from './show';

const product: ContentProduct = {
    slug: 'cotton-pants',
    name: 'Cotton Pants',
    bpc: 'BPC-PANTS',
    image: null,
    counts: { videos: 1, ad_copies: 1 },
    latest_at: '2026-12-20T10:00:00+06:00',
    new_count: 1,
};

const row = (values: Partial<ContentRow>): ContentRow => ({
    id: 'v1',
    release: 'r1',
    name: 'Product Video 01',
    type: 'product_video',
    group: 'videos',
    kind: 'video',
    label: null,
    excerpt: null,
    format: 'MP4',
    size: 44040192,
    thumbnail: null,
    link: null,
    by_link: false,
    published_at: '2026-12-20T10:00:00+06:00',
    is_new: true,
    ...values,
});

const contents: ContentPage = {
    data: [
        row({}),
        row({
            id: 't1',
            name: 'Ad Copy 01',
            type: 'ad_copy',
            group: 'ad_copies',
            kind: 'text',
            format: null,
            size: null,
            is_new: false,
        }),
    ],
    releases: {
        r1: {
            number: 7,
            title: null,
            at: '2026-12-20T10:00:00+06:00',
            contents: '1 video and 1 ad copy',
            latest: true,
        },
    },
    counts: product.counts,
    total: 2,
    next: null,
};

const paginator = (data: ContentProduct[]) => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 25,
    from: data.length ? 1 : null,
    to: data.length || null,
    total: data.length,
});

const show = (data: ContentProduct[], newCount = 1) =>
    render(
        <ContentLibraryIndex products={paginator(data)} new_count={newCount} />,
    );

const answers = (body: unknown, status = 200) =>
    Promise.resolve(new Response(JSON.stringify(body), { status }));

beforeEach(() => {
    window.history.replaceState({}, '', '/content-library');
    takeLibraryChanged();
    vi.stubGlobal(
        'fetch',
        vi.fn(() => answers(contents)),
    );
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('the partner’s Content Library', () => {
    it('says how much there is of each kind in a column of its own', () => {
        show([
            {
                ...product,
                counts: { videos: 2, ad_copies: 1, descriptions: 2, links: 1 },
            },
        ]);
        const figures = (of: string) =>
            [...document.querySelectorAll(`[data-figures="${of}"] > span`)].map(
                (cell) => cell.textContent,
            );

        expect(figures('heads')).toEqual(
            ['videos', 'posters', 'images', 'text', 'links', 'total'].map(
                (column) => `content_library.columns.${column}`,
            ),
        );
        expect(figures('row')).toEqual(['2', '0', '0', '3', '1', '6']);
    });

    it('shows a product on one line that leads to its own page', () => {
        show([product]);

        expect(
            screen
                .getByRole('link', { name: /Cotton Pants/ })
                .getAttribute('href'),
        ).toBe('/content-library/cotton-pants');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('says when a search finds nothing, apart from a library with nothing yet', () => {
        show([], 0);
        expect(screen.getByText('content_library.partner.empty')).toBeTruthy();
        cleanup();

        window.history.replaceState({}, '', '/content-library?search=zzz');
        show([], 0);
        expect(screen.getByText('content_library.no_matches')).toBeTruthy();
    });
});

describe('a product’s own page', () => {
    const open = () =>
        render(<ContentLibraryProduct product={product} contents={contents} />);

    it('shows each release by its number, with its items under it', () => {
        open();

        const release = document.querySelector(
            '[data-test="release"]',
        ) as HTMLElement;

        expect(
            within(release).getByText('content_library.release_name'),
        ).toBeTruthy();
        expect(
            within(release).getByText('content_library.latest'),
        ).toBeTruthy();
        expect(within(release).getAllByRole('listitem')).toHaveLength(2);
    });

    it('offers a file to save and a text to copy', () => {
        open();

        const [video, text] = screen.getAllByRole('listitem');

        expect(
            within(video).getByRole('button', {
                name: 'content_library.actions.download',
            }),
        ).toBeTruthy();
        expect(
            within(text).getByRole('button', {
                name: 'content_library.actions.copy',
            }),
        ).toBeTruthy();
    });

    it('is new until it is saved, and the list is told', async () => {
        const click = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {});
        open();
        fireEvent.click(
            screen.getByRole('button', {
                name: 'content_library.actions.download',
            }),
        );

        await waitFor(() =>
            expect(screen.queryByText('content_library.new')).toBeNull(),
        );
        expect(screen.queryByText('content_library.new_count')).toBeNull();
        expect(click).toHaveBeenCalledOnce();
        expect(takeLibraryChanged()).toBe(true);
        click.mockRestore();
    });

    it('asks for a ZIP of one release, and says why when there is none', async () => {
        vi.mocked(fetch).mockImplementation(() =>
            answers({
                id: 'z',
                status: 'failed',
                percent: 0,
                files: 2,
                skipped: [],
                failure: 'No room',
            }),
        );
        open();
        fireEvent.click(
            screen.getByRole('button', {
                name: 'content_library.partner.download_release',
            }),
        );

        expect(await screen.findByText('No room')).toBeTruthy();
        expect(
            JSON.parse(vi.mocked(fetch).mock.lastCall?.[1]?.body as string),
        ).toEqual({ release: 'r1' });
    });

    it('can be asked again when one type of it does not arrive', async () => {
        vi.mocked(fetch).mockImplementationOnce(() => answers({}, 500));
        open();
        fireEvent.click(
            screen.getByRole('button', {
                name: /content_library\.groups\.videos/,
            }),
        );
        fireEvent.click(await screen.findByText('content_library.try_again'));

        expect(await screen.findByText('Product Video 01')).toBeTruthy();
    });
});
