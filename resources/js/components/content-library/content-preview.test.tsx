// @vitest-environment jsdom
import {
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ url: '/content-library', props: { translations: {} } }),
}));

import type { ContentPreview } from '@/types/content-library';
import ContentPreviewDialog from './content-preview';

/** A picture released by its address on another website (D123). */
const picture: ContentPreview = {
    id: 'i1',
    name: 'Product Image 03',
    product: 'Cotton Pants',
    kind: 'image',
    label: null,
    format: 'JPG',
    size: null,
    mime: 'image/jpeg',
    url: 'https://cdn.example.com/pants.jpg',
    embed_url: null,
    by_link: true,
    text: null,
    title: null,
    description: null,
    description_text: null,
    filename: 'Cotton-Pants-Product-Image-03.jpg',
};

const open = (item: ContentPreview) =>
    render(
        <ContentPreviewDialog
            ids={[item.id]}
            open={item.id}
            onOpen={() => {}}
            load={() => Promise.resolve(item)}
            downloadUrl={(id) => `/content-library/items/${id}/download`}
        />,
    );

afterEach(cleanup);

describe('a picture’s link, opened (D123)', () => {
    it('is shown from where it is, telling that website nothing, and saved as a picture is', async () => {
        open(picture);

        const shown = (await screen.findByRole('img')) as HTMLImageElement;
        expect(shown.getAttribute('src')).toBe(picture.url);
        expect(shown.getAttribute('referrerpolicy')).toBe('no-referrer');
        expect(
            screen.getByRole('button', {
                name: 'content_library.actions.download',
            }),
        ).toBeTruthy();
        expect(
            screen.queryByRole('link', {
                name: 'content_library.actions.open',
            }),
        ).toBeNull();
    });

    it('says the link does not open now, instead of a picture that is not there', async () => {
        open(picture);
        fireEvent.error(await screen.findByRole('img'));

        await waitFor(() =>
            expect(
                screen.getByText('content_library.preview.link_broken'),
            ).toBeTruthy(),
        );
    });

    it('keeps an upload as it was', async () => {
        open({ ...picture, by_link: false, url: '/files/pants.jpg' });

        const shown = (await screen.findByRole('img')) as HTMLImageElement;
        expect(shown.getAttribute('referrerpolicy')).toBeNull();
        fireEvent.error(shown);

        await waitFor(() =>
            expect(
                screen.getByText('content_library.preview.no_preview'),
            ).toBeTruthy(),
        );
    });
});
