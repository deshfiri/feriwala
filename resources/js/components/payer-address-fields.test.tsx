// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

const { default: PayerAddressFields } = await import('./payer-address-fields');

const needed = {
    gateways: ['eps'],
    current: { line_1: 'House 4' },
};

beforeEach(() => {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => new Response(JSON.stringify({ data: [] }))),
    );
});

describe('PayerAddressFields', () => {
    it('asks for the address only for a method that needs one', () => {
        const { rerender } = render(
            <PayerAddressFields
                payerAddress={needed}
                gateway="sslcommerz"
                errors={{}}
            />,
        );

        expect(
            document.querySelector('[data-test="payer-address"]'),
        ).toBeNull();

        rerender(
            <PayerAddressFields
                payerAddress={needed}
                gateway="eps"
                errors={{}}
            />,
        );

        expect(
            document.querySelector('[data-test="payer-address"]'),
        ).not.toBeNull();
    });

    it('asks for nothing when an address is already on file', () => {
        render(
            <PayerAddressFields
                payerAddress={null}
                gateway="eps"
                errors={{}}
            />,
        );

        expect(
            document.querySelector('[data-test="payer-address"]'),
        ).toBeNull();
    });

    it('asks for the street and District → Area, never the postcode or division', () => {
        render(
            <PayerAddressFields
                payerAddress={{
                    ...needed,
                    place: {
                        district: null,
                        upazila: null,
                        area: {
                            id: 'area:26:savar',
                            name: { en: 'Savar', bn: 'সাভার' },
                        },
                    },
                }}
                gateway="eps"
                errors={{ 'address.area_id': 'Choose an area.' }}
            />,
        );

        const line = document.querySelector<HTMLInputElement>(
            'input[name="address[line_1]"]',
        );

        expect(line?.value).toBe('House 4');
        expect(line?.required).toBe(true);
        expect(
            document.querySelector<HTMLInputElement>(
                'input[name="address[area_id]"]',
            )?.value,
        ).toBe('area:26:savar');
        expect(
            document.querySelector('#payer-address-district'),
        ).not.toBeNull();
        expect(
            document.querySelector(
                'input[name*="postcode"], input[name*="division"], input[name="address[city]"]',
            ),
        ).toBeNull();
        expect(screen.getByText('Choose an area.')).not.toBeNull();
    });
});
