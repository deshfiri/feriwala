// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import NewProductMedia from './new-product-media';
import NewProductVariants from './new-product-variants';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
        locale: 'en',
    }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const attributes = [
    {
        id: 'size',
        name: 'Size',
        values: [
            { id: 'm', value: 'M' },
            { id: 'l', value: 'L' },
        ],
    },
    {
        id: 'colour',
        name: 'Colour',
        values: [
            { id: 'navy', value: 'Navy' },
            { id: 'red', value: 'Red' },
            { id: 'green', value: 'Green' },
        ],
    },
];

const limits = {
    image_types: ['image/jpeg', 'image/png', 'image/webp'],
    video_types: ['video/mp4'],
    image_max_mb: '5',
    video_max_mb: '50',
    max_items: 3,
};

const photo = (name: string, type = 'image/jpeg') =>
    new File(['x'], name, { type });

beforeEach(() => {
    URL.createObjectURL = vi.fn((file: Blob) => `blob:${(file as File).name}`);
    URL.revokeObjectURL = vi.fn();
});

afterEach(() => cleanup());

describe('the options a new product comes in', () => {
    it('counts the variations the ticks multiply to, and passes each tick on', () => {
        const onChange = vi.fn();

        render(
            <NewProductVariants
                attributes={attributes}
                picked={['m', 'l', 'navy', 'red']}
                onChange={onChange}
                max={100}
            />,
        );

        expect(
            screen.getByText('catalog.variants.new_count {"count":"4"}'),
        ).toBeTruthy();
        expect(
            screen
                .getByRole('button', { name: 'M' })
                .getAttribute('aria-pressed'),
        ).toBe('true');

        fireEvent.click(screen.getByRole('button', { name: 'Green' }));
        expect(onChange).toHaveBeenCalledWith([
            'm',
            'l',
            'navy',
            'red',
            'green',
        ]);

        fireEvent.click(screen.getByRole('button', { name: 'M' }));
        expect(onChange).toHaveBeenLastCalledWith(['l', 'navy', 'red']);
    });

    it('warns before saving more than can be built at once', () => {
        render(
            <NewProductVariants
                attributes={attributes}
                picked={['m', 'l', 'navy', 'red', 'green']}
                onChange={vi.fn()}
                max={4}
            />,
        );

        expect(
            screen.getByText(
                'catalog.variants.new_too_many {"count":"6","max":"4"}',
            ),
        ).toBeTruthy();
    });

    it('says where to add attributes when there are none', () => {
        render(
            <NewProductVariants
                attributes={[]}
                picked={[]}
                onChange={vi.fn()}
                max={100}
            />,
        );

        expect(screen.getByText('catalog.variants.new_none')).toBeTruthy();
    });
});

describe('the photos of a new product', () => {
    it('adds several picked at once, skipping what is not a photo or video, up to the limit', () => {
        const onChange = vi.fn();
        const existing = [photo('front.jpg')];

        render(
            <NewProductMedia
                files={existing}
                onChange={onChange}
                limits={limits}
                errors={{}}
            />,
        );

        const input = document.querySelector(
            '[data-test="new-product-media-input"]',
        ) as HTMLInputElement;

        fireEvent.change(input, {
            target: {
                files: [
                    photo('back.png', 'image/png'),
                    photo('prices.pdf', 'application/pdf'),
                    photo('side.webp', 'image/webp'),
                    photo('extra.jpg'),
                ],
            },
        });

        expect(
            (onChange.mock.calls[0][0] as File[]).map((file) => file.name),
        ).toEqual(['front.jpg', 'back.png', 'side.webp']);
    });

    it('takes photos dropped onto it', () => {
        const onChange = vi.fn();

        render(
            <NewProductMedia
                files={[]}
                onChange={onChange}
                limits={limits}
                errors={{}}
            />,
        );

        fireEvent.drop(
            screen.getByRole('button', { name: 'catalog.media.new_drop' }),
            { dataTransfer: { files: [photo('dropped.jpg')] } },
        );

        expect(
            (onChange.mock.calls[0][0] as File[]).map((file) => file.name),
        ).toEqual(['dropped.jpg']);
    });

    it('marks the first as the main photo, makes another the main one, and removes one', () => {
        const onChange = vi.fn();
        const files = [photo('front.jpg'), photo('back.jpg')];

        render(
            <NewProductMedia
                files={files}
                onChange={onChange}
                limits={limits}
                errors={{ 'media.1': 'Too large.' }}
            />,
        );

        expect(screen.getByText('catalog.media.new_main')).toBeTruthy();
        // An error on one file names that file.
        expect(screen.getByText('back.jpg: Too large.')).toBeTruthy();

        fireEvent.click(
            screen.getByRole('button', {
                name: 'catalog.media.new_make_main {"name":"back.jpg"}',
            }),
        );
        expect(
            (onChange.mock.calls[0][0] as File[]).map((file) => file.name),
        ).toEqual(['back.jpg', 'front.jpg']);

        fireEvent.click(
            screen.getByRole('button', {
                name: 'catalog.media.new_remove {"name":"front.jpg"}',
            }),
        );
        expect(
            (onChange.mock.calls[1][0] as File[]).map((file) => file.name),
        ).toEqual(['back.jpg']);
    });
});
