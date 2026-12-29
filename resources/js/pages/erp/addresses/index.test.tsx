// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', { href: '#' }, children as never),
        Form: ({
            children,
        }: {
            children: (state: { processing: boolean }) => unknown;
        }) =>
            createElement('form', {}, children({ processing: false }) as never),
        router: { get: vi.fn(), on: vi.fn(() => () => {}) },
        usePage: () => ({ props: { translations: {} } }),
        useForm: () => ({
            data: {},
            errors: {},
            processing: false,
            setData: vi.fn(),
        }),
    };
});

const { default: ErpAddressesIndex } = await import('./index');

const address = {
    id: '01ADDRESS',
    type: 'business',
    is_active: true,
    is_default: true,
    contact_name: 'Rahim Store',
    contact_mobile: '01812345678',
    detailed_address: 'House 4, Road 2',
    landmark: null,
    postcode: null,
    location_snapshot: {
        division: null,
        district: { en: 'Dhaka', bn: 'ঢাকা' },
        upazila: null,
        union: null,
    },
    location: {} as never,
};

describe('the partner address book', () => {
    it('lists each address with a way to delete it', () => {
        render(
            <ErpAddressesIndex
                addresses={[address]}
                filters={{ search: null, type: null }}
                types={['business']}
                can={{ create: true }}
            />,
        );

        // The table, and the same address as a card for a phone.
        expect(screen.getAllByText('Rahim Store')[0]).toBeInTheDocument();
        expect(
            document.querySelector('[data-test="address-delete"]'),
        ).not.toBeNull();
    });

    it('keeps the search and type filter on screen, and says when nothing matches', () => {
        render(
            <ErpAddressesIndex
                addresses={[]}
                filters={{ search: 'zzz', type: null }}
                types={['business']}
                can={{ create: true }}
            />,
        );

        expect(
            screen.getByPlaceholderText('common.search.addresses'),
        ).toBeInTheDocument();
        expect(
            document.querySelector('[data-test="address-type-filter"]'),
        ).not.toBeNull();
        expect(screen.getByText('address.client.no_match')).toBeInTheDocument();
    });
});
