// @vitest-environment jsdom

import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ComponentProps } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        router: { on: vi.fn(() => () => {}) },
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
        Form: ({
            children,
            action,
        }: {
            action?: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, 'aria-label': 'permissions form' },
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: RoleShow } = await import('./show');

type Props = ComponentProps<typeof RoleShow>;

const props = (overrides: Partial<Props> = {}): Props => ({
    role: {
        key: 'order_manager',
        label: 'Order Manager',
        type: 'system',
        description: null,
        is_protected: false,
        is_archived: false,
        is_customized: false,
        requires_two_factor: true,
        permission_count: 2,
        holder_count: 3,
    },
    permissionGroups: [{ module: 'Orders', actions: ['Approve', 'View'] }],
    holders: [],
    editablePermissionGroups: [
        {
            module: 'Orders',
            permissions: [
                { name: 'order.approve', label: 'Approve' },
                { name: 'order.export', label: 'Export' },
                { name: 'order.view', label: 'View' },
            ],
        },
        {
            module: 'Wallets',
            permissions: [{ name: 'wallet.view', label: 'View' }],
        },
    ],
    assignedPermissionNames: ['order.approve', 'order.view'],
    can: { manage: false, clone: true, customize: true },
    ...overrides,
});

describe('a role', () => {
    it('shows its figures, and what it may do as text', () => {
        render(<RoleShow {...props()} />);

        expect(
            screen.getByText('access.roles.figures.allowed'),
        ).toBeInTheDocument();
        expect(screen.getByText('Orders')).toBeInTheDocument();
        expect(screen.queryByText('Wallets')).not.toBeInTheDocument();
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    });

    it('shows what it may not do too, when asked', async () => {
        render(<RoleShow {...props()} />);

        await userEvent.click(
            screen.getByRole('radio', { name: 'access.roles.show_all' }),
        );

        expect(screen.getByText('Wallets')).toBeInTheDocument();
        expect(screen.getByText('Export')).toBeInTheDocument();
    });

    it('is changed in a panel, with nothing sent until Save', async () => {
        render(<RoleShow {...props()} />);

        await userEvent.click(
            screen.getByRole('button', {
                name: /access\.roles\.edit_permissions_button/,
            }),
        );
        const panel = screen.getByRole('dialog');
        const form = within(panel).getByRole('form', {
            name: 'permissions form',
        });
        const sent = () =>
            [
                ...form.querySelectorAll<HTMLInputElement>(
                    'input[name="permissions[]"]',
                ),
            ]
                .map((input) => input.value)
                .sort();

        expect(sent()).toEqual(['order.approve', 'order.view']);

        await userEvent.click(within(panel).getByLabelText('Wallets'));
        expect(sent()).toEqual(['order.approve', 'order.view', 'wallet.view']);

        await userEvent.type(
            within(panel).getByRole('textbox', {
                name: 'access.roles.find_permission',
            }),
            'wallet',
        );
        expect(within(panel).queryByText('Approve')).not.toBeInTheDocument();
    });

    it('cannot be changed by somebody who may only look', () => {
        render(
            <RoleShow
                {...props({
                    editablePermissionGroups: null,
                    assignedPermissionNames: null,
                    can: { manage: false, clone: false, customize: false },
                })}
            />,
        );

        expect(
            screen.queryByRole('button', {
                name: /access\.roles\.edit_permissions_button/,
            }),
        ).not.toBeInTheDocument();
        expect(screen.getByText('Approve')).toBeInTheDocument();
    });
});
