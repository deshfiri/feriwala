// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { OrderShipment } from './shipments-panel';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        useForm: (initial: Record<string, unknown>) => ({
            data: initial,
            setData: vi.fn(),
            post: vi.fn(),
            reset: vi.fn(),
            transform: vi.fn(),
            processing: false,
            errors: {},
        }),
        router: { post: vi.fn() },
        Link: ({
            href,
            children,
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url },
                children as never,
            ),
        usePage: () => ({ props: { translations: {}, permissions: {} } }),
    };
});

const { default: ShipmentsPanel } = await import('./shipments-panel');

const shipment: OrderShipment = {
    id: 'shp_1',
    reference: 'SHP-261208-VMDGRAMK',
    provider: 'Steadfast',
    status: 'courier_assigned',
    status_label: 'Courier assigned',
    status_tone: 'info',
    tracking_number: 'SFR261208ST7DA39E7BD',
    label: {
        shipment: 'shp_1',
        reference: 'SHP-261208-VMDGRAMK',
        status: 'ready',
        status_label: 'Ready',
        status_tone: 'success',
        message: null,
        version: 1,
        issued_at: '2026-12-08T21:42:11+06:00',
        print_url: '/admin/shipments/shp_1/label',
        issue_url: '/admin/shipments/shp_1/label',
        reissue_url: '/admin/shipments/shp_1/label/corrections',
        can: { print: true, issue: false, reissue: true },
        versions: [],
    },
};

const providers = [{ code: 'manual', label: 'Manual', is_available: true }];

describe('shipments panel', () => {
    it('only lists the parcel of an order booked with a connected courier', () => {
        render(
            <ShipmentsPanel
                orderId="ord_1"
                orderReference="ORD-1"
                shipments={[shipment]}
                courierProviders={providers}
                connected
            />,
        );

        expect(screen.getByText('SHP-261208-VMDGRAMK')).toBeInTheDocument();
        expect(screen.getByText('Courier assigned')).toBeInTheDocument();
        // Printing and correcting the label live on the progress card.
        expect(screen.queryByRole('link', { name: /print/i })).toBeNull();
        expect(
            screen.queryByRole('button', {
                name: 'shipping_label.panel.reissue',
            }),
        ).toBeNull();
        // Nothing is recorded by hand beside a connected courier.
        expect(
            screen.queryByRole('button', {
                name: 'courier.admin.create_action',
            }),
        ).toBeNull();
    });

    it('shows nothing for a connected-courier order with no parcel yet', () => {
        const { container } = render(
            <ShipmentsPanel
                orderId="ord_1"
                orderReference="ORD-1"
                shipments={[]}
                courierProviders={providers}
                connected
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('keeps recording and the label for a parcel sent another way', () => {
        render(
            <ShipmentsPanel
                orderId="ord_1"
                orderReference="ORD-1"
                shipments={[shipment]}
                courierProviders={providers}
            />,
        );

        expect(
            screen.getByRole('button', {
                name: 'courier.admin.create_action',
            }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: /shipping_label.panel.print/ }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', {
                name: 'shipping_label.panel.reissue',
            }),
        ).toBeInTheDocument();
    });
});
