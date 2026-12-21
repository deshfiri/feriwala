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

const { default: WebsiteStatusMenu } = await import('./website-status-menu');

const moves = [
    { value: 'active', label: 'Active' },
    { value: 'suspended', label: 'Suspended' },
];

/** Radix opens its menu on a key as on a press; jsdom has no real press. */
const openMenu = () =>
    fireEvent.keyDown(
        document.querySelector('[data-test="status-menu"]') as HTMLElement,
        { key: 'Enter' },
    );

describe('moving a partner storefront (owner, 2026-12-21)', () => {
    it('is one button naming the status, opening the moves the server allows and nothing else', () => {
        render(
            <WebsiteStatusMenu
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="temporarily_disabled"
                statusLabel="Inactive"
                moves={moves}
            />,
        );

        expect(screen.getAllByRole('button')).toHaveLength(1);
        expect(screen.queryByRole('menuitem')).toBeNull();

        openMenu();

        expect(screen.getAllByRole('menuitem')).toHaveLength(2);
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
            <WebsiteStatusMenu
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="setup_pending"
                statusLabel="Setup pending"
                moves={[{ value: 'active', label: 'Active' }]}
            />,
        );

        openMenu();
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
            <WebsiteStatusMenu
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

        openMenu();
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
        openMenu();
        fireEvent.click(
            screen.getByText('website.admin.moves.suspended.title'),
        );
        expect(
            document.querySelector('[name="maintenance_message"]'),
        ).toBeNull();
    });

    it('asks why before deleting, and is not there at all for a closed website', () => {
        const { unmount } = render(
            <WebsiteStatusMenu
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="active"
                statusLabel="Active"
                moves={moves}
                canDelete
            />,
        );

        openMenu();
        fireEvent.click(screen.getByText('website.admin.delete_submit'));

        expect(
            screen.getByRole('dialog').querySelector('#website-delete-reason'),
        ).not.toBeNull();

        unmount();

        const { container } = render(
            <WebsiteStatusMenu
                websiteId="01WEBSITE"
                websiteName="Nasrin Fashion"
                status="closed"
                statusLabel="Closed"
                moves={[]}
            />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
