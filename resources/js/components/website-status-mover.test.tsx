// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: WebsiteStatusMover } = await import('./website-status-mover');

const moves = [
    { value: 'active', label: 'Active' },
    { value: 'suspended', label: 'Suspended' },
];

describe('moving a partner storefront (owner, 2026-12-21)', () => {
    it('offers each move the server allows as a tile, and nothing else', () => {
        render(
            <WebsiteStatusMover
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="temporarily_disabled"
                statusLabel="Inactive"
                moves={moves}
            />,
        );

        expect(
            screen.getByText('website.admin.moves.active.title'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('website.admin.moves.suspended.title'),
        ).toBeInTheDocument();
        expect(
            document.querySelector('[data-test="status-move-maintenance"]'),
        ).toBeNull();
        // No open field until a move is chosen.
        expect(document.querySelector('textarea, select')).toBeNull();
    });

    it('calls Active "Go live" for a store still being set up, and asks why before it moves', () => {
        render(
            <WebsiteStatusMover
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="setup_pending"
                statusLabel="Setup pending"
                moves={[{ value: 'active', label: 'Active' }]}
            />,
        );

        fireEvent.click(screen.getByText('website.admin.moves.go_live.title'));

        const dialog = screen.getByRole('dialog');
        const form = dialog.querySelector('form');

        expect(form?.getAttribute('action')).toBe(
            '/admin/websites/01WEBSITE/status',
        );
        expect(
            dialog.querySelector<HTMLInputElement>('input[name="status"]')
                ?.value,
        ).toBe('active');
        expect(dialog.querySelector('#website-reason')).not.toBeNull();
    });

    it('asks what customers should read, for maintenance only', () => {
        render(
            <WebsiteStatusMover
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="active"
                statusLabel="Active"
                maintenanceMessage="Back at noon."
                moves={[
                    { value: 'maintenance', label: 'Maintenance' },
                    { value: 'suspended', label: 'Suspended' },
                ]}
            />,
        );

        fireEvent.click(
            screen.getByText('website.admin.moves.maintenance.title'),
        );
        expect(
            screen
                .getByRole('dialog')
                .querySelector<HTMLTextAreaElement>(
                    'textarea[name="maintenance_message"]',
                )?.value,
        ).toBe('Back at noon.');

        fireEvent.click(screen.getByText('common.actions.cancel'));
        fireEvent.click(
            screen.getByText('website.admin.moves.suspended.title'),
        );
        expect(
            document.querySelector('[name="maintenance_message"]'),
        ).toBeNull();
    });

    it('says when nothing moves the website any more', () => {
        render(
            <WebsiteStatusMover
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="closed"
                statusLabel="Closed"
                moves={[]}
            />,
        );

        expect(screen.getByText('website.admin.no_moves')).toBeInTheDocument();
    });
});
