// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const translations = {
    website_home: {
        ui: {
            sections: {
                title: 'Home page sections',
                description: 'Rows on your home page.',
                show: 'Show on the home page',
                hidden: 'Hidden',
                title_label: 'Title',
                limit_label: 'How many',
                move_up: 'Move :title up',
                move_down: 'Move :title down',
                picked_products: 'Picked products',
                picked_categories: 'Picked categories',
                products_hint: 'Then products labelled :labels.',
                categories_hint: 'Shown in this order.',
                search_placeholder: 'Search your products',
                search: 'Search',
                no_matches: 'None match.',
                add: 'Add',
                remove: 'Remove :name',
                full: 'Full.',
                choose_category: 'Choose a category to add',
                no_categories: 'No categories.',
                save: 'Save home page',
            },
            labels: { cancel: 'Cancel' },
            assign: {
                title: 'Labels on :product',
                hint: 'Up to :most labels.',
                save: 'Save labels',
                none: 'No labels yet.',
            },
        },
    },
};

const router = vi.hoisted(() => ({
    put: vi.fn(),
    reload: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router,
    usePage: () => ({ props: { translations, locale: { current: 'en' } } }),
}));

const { default: WebsiteHomeSectionsCard } =
    await import('./website-home-sections-card');
const { default: ProductLabelsDialog } =
    await import('./product-labels-dialog');

type Home = Parameters<typeof WebsiteHomeSectionsCard>[0]['home'];

const label = (id: string, name: string, key: string | null = null) => ({
    id,
    key,
    name,
    background: '#2563eb',
    color: '#ffffff',
    built_in: key !== null,
    products_count: 0,
});

const home: Home = {
    sections: [
        {
            key: 'featured_categories',
            kind: 'categories',
            title: null,
            default_title: 'Featured categories',
            enabled: true,
            limit: 8,
            picked: [],
            labels: [],
        },
        {
            key: 'new_arrivals',
            kind: 'products',
            title: null,
            default_title: 'New arrivals',
            enabled: true,
            limit: 12,
            picked: [],
            labels: ['new_arrival'],
        },
    ],
    categories: [{ id: 'cat1', name: 'Shoes', parent: null }],
    labels: [label('l1', 'New Arrival', 'new_arrival')],
    most: 12,
    title_length: 80,
    label_limits: { most: 40, per_product: 5 },
};

afterEach(() => {
    router.put.mockReset();
    router.reload.mockReset();
});

describe('the home page sections card', () => {
    it('saves the sections in the new order, with titles, limits and picks', async () => {
        render(
            <WebsiteHomeSectionsCard
                home={home}
                matches={undefined}
                saveUrl="/websites/w1/settings/home-sections"
            />,
        );

        expect(
            screen.getByText('Then products labelled New Arrival.'),
        ).toBeInTheDocument();

        fireEvent.click(
            screen.getByRole('button', { name: 'Move New arrivals up' }),
        );
        fireEvent.change(screen.getAllByLabelText('Title')[0], {
            target: { value: 'Just in' },
        });
        fireEvent.change(screen.getAllByLabelText('How many')[0], {
            target: { value: '6' },
        });
        fireEvent.change(screen.getByLabelText('Choose a category to add'), {
            target: { value: 'cat1' },
        });
        fireEvent.click(
            screen.getByRole('switch', {
                name: 'Show on the home page: Featured categories',
            }),
        );

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save home page' }),
            );
        });

        expect(router.put).toHaveBeenCalledWith(
            '/websites/w1/settings/home-sections',
            {
                sections: [
                    {
                        key: 'new_arrivals',
                        enabled: true,
                        title: 'Just in',
                        limit: 6,
                        picked: [],
                    },
                    {
                        key: 'featured_categories',
                        enabled: false,
                        title: null,
                        limit: 8,
                        picked: ['cat1'],
                    },
                ],
            },
            expect.any(Object),
        );
    });

    it("searches the shop's products and adds a match", () => {
        const { rerender } = render(
            <WebsiteHomeSectionsCard home={home} saveUrl="/save" />,
        );

        fireEvent.change(screen.getByLabelText('Search your products'), {
            target: { value: 'panjabi' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));

        expect(router.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['home_product_matches'],
                data: { home_search: 'panjabi' },
            }),
        );

        rerender(
            <WebsiteHomeSectionsCard
                home={home}
                saveUrl="/save"
                matches={[
                    {
                        id: 'p1',
                        name: 'Blue panjabi',
                        sku: 'FW-1',
                        image: null,
                        status: 'published',
                        status_label: 'Published',
                    },
                ]}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Add' }));

        expect(
            screen.getByRole('button', { name: 'Remove Blue panjabi' }),
        ).toBeInTheDocument();
    });
});

describe('the product labels dialog', () => {
    it('stops at the most labels a product may carry, and saves the ticked ones', async () => {
        render(
            <ProductLabelsDialog
                product="Blue panjabi"
                labels={[
                    label('a', 'One'),
                    label('b', 'Two'),
                    label('c', 'Three'),
                ]}
                chosen={['a']}
                most={2}
                saveUrl="/labels"
                onClose={() => {}}
            />,
        );

        const boxes = screen.getAllByRole('checkbox');
        fireEvent.click(boxes[1]);

        expect(boxes[2]).toBeDisabled();

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Save labels' }),
            );
        });

        expect(router.put).toHaveBeenCalledWith(
            '/labels',
            { labels: ['a', 'b'] },
            expect.any(Object),
        );
    });
});
