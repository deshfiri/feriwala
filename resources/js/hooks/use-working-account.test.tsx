// @vitest-environment jsdom

import { renderHook } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const page: { props: Record<string, unknown> } = { props: {} };

vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

const { usePanelAccount, useWorkingAccount } =
    await import('./use-working-account');

const read = (account: unknown) => {
    page.props = { account };

    return renderHook(() => useWorkingAccount()).result.current;
};

describe('the account the signed-in person works in', () => {
    it('is the one every page shares', () => {
        const shared = {
            id: 'acc_1',
            name: 'Rodriguez, Williamson and O’Keefe',
            status: 'active',
            roleLabel: 'Owner',
            managesStaff: true,
            allowsWholesale: true,
        };

        expect(read(shared)).toBe(shared);
    });

    it('is none for an administrator', () => {
        expect(read(null)).toBeNull();
        expect(read(undefined)).toBeNull();
    });

    it("is none where a page's own account has taken the shared one's place", () => {
        // The admin activation review: the Partner being looked at.
        expect(
            read({
                id: 'acc_2',
                name: 'Kohler-Nicolas',
                owner: 'Sofia Huel',
                status: 'active',
                status_label: 'Active',
            }),
        ).toBeNull();

        // The admin withdrawal limits: the platform's own figures.
        expect(read({ minimum: '500.00', maximum: null })).toBeNull();
    });
});

describe('the account whose menu the shell draws', () => {
    const readPanel = (status: string, panelRestriction?: string) => {
        page.props = {
            account: { status, managesStaff: true },
            panelRestriction,
        };

        return renderHook(() => usePanelAccount()).result.current;
    };

    it('is kept by a suspended or closed partner, and not by staff who own one (D147, D148)', () => {
        for (const status of ['suspended', 'closed']) {
            expect(readPanel(status, status)).not.toBeNull();
            // The server marks no restriction on a staff login.
            expect(readPanel(status)).toBeNull();
        }

        expect(readPanel('active')).not.toBeNull();
    });
});
