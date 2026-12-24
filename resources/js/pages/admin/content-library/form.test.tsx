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

const post = vi.hoisted(() => vi.fn());
const upload = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: { post, patch: vi.fn(), visit: vi.fn(), on: () => () => {} },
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
        usePage: () => ({ url: '/admin', props: { translations: {} } }),
    };
});
vi.mock('@/lib/content-upload', () => ({
    uploadContentFile: upload,
    dropSending: vi.fn(),
}));
vi.mock('@/lib/content-thumbnail', () => ({
    thumbnailOf: () => Promise.resolve(null),
}));

// The editor has tests of its own; here it is a box that tells its HTML.
vi.mock('@/components/forms/description-editor', async () => {
    const { createElement } = await import('react');

    return {
        default: ({
            label,
            onChange,
        }: {
            label: string;
            onChange: (html: string) => void;
        }) =>
            createElement('textarea', {
                'aria-label': label,
                onChange: (event: { target: { value: string } }) =>
                    onChange(event.target.value),
            }),
    };
});

import ContentLibraryForm from './form';

const props = {
    release: null,
    products: [
        {
            id: 'p1',
            name: 'Mini Sewing Machine',
            bpc: 'BPC-1',
            sku: 'BPC-1',
            barcode: null,
            status: 'active',
            image_url: null,
            variant_count: 0,
            variant_labels: [],
            supplier_sources: 0,
            warehouse_sources: 0,
            last: { product_image: 3 },
        },
    ],
    types: {
        video: ['product_video', 'promotional_video', 'other'],
        image: ['product_image', 'product_poster', 'other'],
        document: ['document', 'other'],
        text: ['ad_copy', 'product_description'],
        link: ['external_link', 'product_video', 'promotional_video'],
        image_link: ['product_image', 'product_poster'],
    },
    limits: {
        accepts: ['image/png', 'video/mp4', 'application/pdf'],
        max_bytes: 1000,
        parts_from_bytes: 500,
        link_max_bytes: 30 * 1024 * 1024,
    },
    timezone: 'Asia/Dhaka',
    can: { publish: true, edit: true, delete: true },
};

const add = (kind: string) =>
    fireEvent.click(
        within(screen.getByRole('toolbar')).getByRole('button', {
            name: `content_library.editor.type.${kind}`,
        }),
    );
const blocks = () =>
    [...document.querySelectorAll('[data-test="block"]')] as HTMLElement[];
/** What each block is called: its type, and the number after the last one. */
const names = () =>
    blocks().map((block) => block.querySelector('span.truncate')?.textContent);
const picture = (name: string) =>
    new File(['x'], name, { type: 'image/png', lastModified: 1 });
const choose = (block: HTMLElement, ...files: File[]) =>
    fireEvent.change(
        block.querySelector('input[type="file"]') as HTMLInputElement,
        { target: { files } },
    );
const publish = () =>
    screen.getByRole('button', { name: 'content_library.form.publish' });

beforeEach(() => {
    let kept = 0;
    upload.mockImplementation(async () => ({
        id: `f${++kept}`,
        mime: 'image/png',
        size: 1,
        url: null,
        thumbnail_id: null,
        same_as: null,
    }));
    vi.stubGlobal(
        'URL',
        Object.assign(URL, {
            createObjectURL: () => 'blob:x',
            revokeObjectURL: () => {},
        }),
    );
});

afterEach(() => {
    cleanup();
    post.mockClear();
    upload.mockReset();
});

describe('the content form', () => {
    it('asks for no title: the product’s own is used, and blocks name themselves', () => {
        render(<ContentLibraryForm {...props} />);

        expect(screen.getByText('Mini Sewing Machine')).toBeTruthy();
        expect(screen.queryByRole('textbox')).toBeNull();

        add('image');
        add('text');

        expect(names()).toEqual([
            'content_library.types.product_image 04',
            'content_library.types.ad_copy 01',
        ]);
    });

    it('names blocks without a number when several products are chosen', () => {
        render(
            <ContentLibraryForm
                {...props}
                products={[
                    props.products[0],
                    { ...props.products[0], id: 'p2', name: 'Room Heater' },
                ]}
            />,
        );
        add('image');

        // Each product counts for itself.
        expect(names()).toEqual(['content_library.types.product_image']);
    });

    it('keeps the product it was opened from, and asks before a filled block goes', async () => {
        const asked = vi.fn(() => false);
        vi.stubGlobal('confirm', asked);
        render(<ContentLibraryForm {...props} />);

        expect(
            screen.queryByRole('button', { name: /form\.(select|change)_/ }),
        ).toBeNull();

        const drop = () =>
            fireEvent.click(
                within(blocks()[0]).getByRole('button', {
                    name: /editor\.remove/,
                }),
            );
        add('text');
        fireEvent.change(within(blocks()[0]).getByRole('textbox'), {
            target: { value: 'Buy now' },
        });
        drop();
        await waitFor(() => expect(asked).toHaveBeenCalledOnce());
        expect(blocks()).toHaveLength(1);

        asked.mockReturnValue(true);
        drop();
        await waitFor(() => expect(blocks()).toHaveLength(0));

        // Opened from the top of the library: any products, through the panel.
        cleanup();
        render(<ContentLibraryForm {...props} products={[]} />);
        expect(
            screen.getByRole('button', {
                name: 'content_library.form.select_products',
            }),
        ).toBeTruthy();
    });

    it('takes a title and a description for a video or a photo, when asked to', () => {
        render(<ContentLibraryForm {...props} />);
        add('video');
        const block = within(blocks()[0]);
        fireEvent.change(
            block.getByLabelText('content_library.editor.video_url'),
            { target: { value: 'https://youtu.be/abcdefghijk' } },
        );
        expect(
            block.queryByLabelText('content_library.form.item_title'),
        ).toBeNull();

        fireEvent.click(
            block.getByRole('button', { name: /content_library.form.about/ }),
        );
        fireEvent.change(
            block.getByLabelText('content_library.form.item_title'),
            { target: { value: 'Sew at home' } },
        );
        fireEvent.change(
            block.getByLabelText('content_library.form.item_description'),
            { target: { value: '<p>Small and strong.</p>' } },
        );
        fireEvent.click(publish());

        expect(post.mock.calls[0][1].items).toEqual([
            expect.objectContaining({
                label: 'Sew at home',
                description: '<p>Small and strong.</p>',
            }),
        ]);
    });

    it('takes what a phone or a camera makes, named by the browser or not', async () => {
        render(
            <ContentLibraryForm
                {...props}
                limits={{
                    ...props.limits,
                    accepts: ['image/heic', 'video/x-msvideo'],
                }}
            />,
        );
        add('image');
        choose(
            blocks()[0],
            new File(['x'], 'IMG_1.HEIC', { type: '' }),
            new File(['x'], 'old.avi', { type: 'video/avi' }),
        );

        expect(blocks()).toHaveLength(2);
        await waitFor(() => expect(upload).toHaveBeenCalledTimes(2));
    });

    it('makes a block of each picture chosen at once, all for what the first is for', async () => {
        render(<ContentLibraryForm {...props} />);
        add('image');
        fireEvent.change(within(blocks()[0]).getByRole('combobox'), {
            target: { value: 'product_poster' },
        });
        choose(
            blocks()[0],
            picture('a.png'),
            picture('b.png'),
            picture('c.png'),
        );

        expect(names()).toEqual([
            'content_library.types.product_poster 01',
            'content_library.types.product_poster 02',
            'content_library.types.product_poster 03',
        ]);
        await waitFor(() => expect(upload).toHaveBeenCalledTimes(3));

        // The same file again is left out; another takes the first one's place.
        choose(blocks()[0], picture('b.png'), picture('d.png'));
        expect(blocks()).toHaveLength(3);
        expect(within(blocks()[0]).getByText('d.png')).toBeTruthy();
    });

    it('publishes only when every block has something in it, in the order shown', async () => {
        render(<ContentLibraryForm {...props} />);
        expect((publish() as HTMLButtonElement).disabled).toBe(true);

        add('text');
        add('video');
        expect((publish() as HTMLButtonElement).disabled).toBe(true);

        fireEvent.change(within(blocks()[0]).getByRole('textbox'), {
            target: { value: 'Buy now' },
        });
        // A video starts as a link to one.
        fireEvent.change(
            within(blocks()[1]).getByLabelText(
                'content_library.editor.video_url',
            ),
            { target: { value: 'https://youtu.be/abcdefghijk' } },
        );
        fireEvent.click(
            within(blocks()[1]).getByRole('button', {
                name: /editor\.move_up/,
            }),
        );
        fireEvent.click(publish());

        const [, sent] = post.mock.calls[0];
        expect(sent).toMatchObject({ product_ids: ['p1'], action: 'publish' });
        expect(sent).not.toHaveProperty('title');
        expect(sent.items).toEqual([
            expect.objectContaining({
                type: 'product_video',
                url: 'https://youtu.be/abcdefghijk',
            }),
            expect.objectContaining({ type: 'ad_copy', body: 'Buy now' }),
        ]);
    });

    it('takes a picture by its link, offered after the file, and shows it as typed (D123)', () => {
        render(<ContentLibraryForm {...props} />);
        add('image');

        // A picture starts as a file; the video's own choice is as it was.
        const ways = within(blocks()[0]).getAllByRole('radio');
        expect(ways.map((way) => way.parentElement?.textContent)).toEqual([
            'content_library.editor.image_upload',
            'content_library.editor.image_link',
        ]);
        expect((ways[0] as HTMLInputElement).checked).toBe(true);
        expect(blocks()[0].querySelector('input[type="file"]')).not.toBeNull();

        fireEvent.click(ways[1]);
        expect(blocks()[0].querySelector('input[type="file"]')).toBeNull();
        expect((publish() as HTMLButtonElement).disabled).toBe(true);

        fireEvent.change(
            within(blocks()[0]).getByLabelText(
                'content_library.editor.image_url',
            ),
            { target: { value: 'https://cdn.example.com/poster.webp' } },
        );

        const shown = blocks()[0].querySelector('img') as HTMLImageElement;
        expect(shown.getAttribute('src')).toBe(
            'https://cdn.example.com/poster.webp',
        );
        expect(shown.getAttribute('referrerpolicy')).toBe('no-referrer');

        // One that does not open is said so at once, before Banij looks at it.
        fireEvent.error(shown);
        expect(within(blocks()[0]).getByRole('status').textContent).toBe(
            'content_library.editor.image_unseen',
        );

        // A picture's link is a picture: a poster or a product image, nothing else.
        const type = within(blocks()[0]).getByRole('combobox');
        expect(
            [...(type as HTMLSelectElement).options].map((o) => o.value),
        ).toEqual(['product_image', 'product_poster']);
        fireEvent.change(type, { target: { value: 'product_poster' } });

        fireEvent.click(publish());
        expect(post.mock.calls[0][1].items).toEqual([
            {
                id: undefined,
                type: 'product_poster',
                label: undefined,
                description: undefined,
                url: 'https://cdn.example.com/poster.webp',
            },
        ]);
    });

    it('puts a saved picture’s link back in a picture block, as a link', () => {
        render(
            <ContentLibraryForm
                {...props}
                release={{
                    id: 'r1',
                    status: 'draft',
                    scheduled_at: null,
                    notes: null,
                    internal_notes: null,
                    notify_partners: true,
                    items: [
                        {
                            id: 'i1',
                            kind: 'image',
                            type: 'product_image',
                            file_id: null,
                            thumbnail_id: null,
                            thumbnail: null,
                            url: 'https://cdn.example.com/a.jpg',
                            mime: null,
                            size: null,
                            original_name: null,
                            body: null,
                            label: null,
                            description: null,
                            alt: null,
                        },
                    ],
                }}
            />,
        );

        const link = within(blocks()[0]).getByLabelText(
            'content_library.editor.image_url',
        ) as HTMLInputElement;
        expect(link.value).toBe('https://cdn.example.com/a.jpg');
        expect(
            (within(blocks()[0]).getAllByRole('radio')[1] as HTMLInputElement)
                .checked,
        ).toBe(true);
    });
});
