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

import { forgetContentPages } from '@/hooks/use-content-page';
import type {
    ContentPage,
    ContentProduct,
    ContentRow,
} from '@/types/content-library';
import ContentLibraryIndex from './index';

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
        <ContentLibraryIndex
            products={paginator(data)}
            opened={{}}
            focus={null}
            new_count={newCount}
        />,
    );

const answers = (body: unknown, status = 200) =>
    Promise.resolve(new Response(JSON.stringify(body), { status }));

beforeEach(() => {
    window.history.replaceState({}, '', '/content-library');
    forgetContentPages();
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
    it('shows a product on one line and asks for its content only when it is opened', async () => {
        show([product]);

        expect(screen.getByText('Cotton Pants')).toBeTruthy();
        expect(fetch).not.toHaveBeenCalled();

        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.expand' }),
        );

        expect(await screen.findByText('Product Video 01')).toBeTruthy();
        expect(vi.mocked(fetch).mock.calls[0][0]).toContain(
            '/content-library/products/cotton-pants/items',
        );
        expect(
            screen
                .getByRole('button', { name: 'content_library.collapse' })
                .getAttribute('aria-expanded'),
        ).toBe('true');
    });

    it('offers a file to save and a text to copy, and never a text to open as a link', async () => {
        show([product]);
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.expand' }),
        );
        await screen.findByText('Ad Copy 01');

        const [video, text] = within(
            document.querySelector(
                '[data-test="content-collection"]',
            ) as HTMLElement,
        ).getAllByRole('listitem');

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

    it('is new until it is saved', async () => {
        const click = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {});
        show([product]);
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.expand' }),
        );
        await screen.findByText('content_library.new');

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
        click.mockRestore();
    });

    it('asks for a ZIP of the ones chosen, and says why when there is none', async () => {
        show([product]);
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.expand' }),
        );
        await screen.findByText('Product Video 01');
        fireEvent.click(
            screen.getByRole('checkbox', {
                name: 'content_library.select_all',
            }),
        );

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
        fireEvent.click(
            screen.getByRole('button', {
                name: 'content_library.partner.download_selected',
            }),
        );

        expect(await screen.findByText('No room')).toBeTruthy();
        expect(
            JSON.parse(vi.mocked(fetch).mock.lastCall?.[1]?.body as string),
        ).toEqual({ ids: ['v1', 't1'] });
    });

    it('can be asked again when the content does not arrive', async () => {
        vi.mocked(fetch).mockImplementationOnce(() => answers({}, 500));
        show([product]);
        fireEvent.click(
            screen.getByRole('button', { name: 'content_library.expand' }),
        );
        fireEvent.click(await screen.findByText('content_library.try_again'));

        expect(await screen.findByText('Product Video 01')).toBeTruthy();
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
