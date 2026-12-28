// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const page = {
    url: '/settings/profile',
    props: { translations: {}, account: null as unknown },
};
const opening = { path: null as string | null };

vi.mock('@/hooks/use-opening-path', () => ({
    useOpeningPath: () => opening.path,
}));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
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
        usePage: () => page,
    };
});

const { default: SettingsLayout } = await import('./layout');

/**
 * What the settings sidebar offers (§33.4).
 *
 * A screen reachable only by typing its address is not reachable, so the
 * documents an account holds — what it was asked to pay, and the proof it
 * paid — are both linked here whenever there is an account to hold them.
 */
describe('the settings sidebar', () => {
    it("draws the vendor panel's Settings in the same frame, with its own two pages", async () => {
        const { default: VendorSettingsFrame } =
            await import('./vendor-settings-frame');
        page.url = '/vendor/profile';

        render(<VendorSettingsFrame>content</VendorSettingsFrame>);

        expect(
            screen.getAllByRole('link').map((link) => link.textContent),
        ).toEqual(['supplier.nav.profile', 'supplier.nav.security']);
        expect(screen.getByRole('navigation')).toHaveAttribute(
            'data-stays',
            'settings-menu',
        );
        page.url = '/settings/profile';
    });

    it('offers an account its package, with invoices and receipts left to Finance in the main sidebar', () => {
        page.props.account = { allowsStaff: false, managesStaff: false };

        render(<SettingsLayout>content</SettingsLayout>);

        const nav = screen.getByRole('navigation');

        for (const item of [
            'common.settings.nav.profile',
            'common.settings.nav.security',
            'common.settings.nav.package',
        ]) {
            expect(
                screen.getByRole('link', { name: item }),
            ).toBeInTheDocument();
        }

        // Light, dark and system are in the top bar on every page (owner,
        // 2026-12-27): Settings no longer has an Appearance entry.
        expect(
            screen.queryByRole('link', {
                name: 'common.settings.nav.appearance',
            }),
        ).not.toBeInTheDocument();

        for (const item of [
            'common.settings.nav.invoices',
            'common.settings.nav.receipts',
        ]) {
            expect(
                screen.queryByRole('link', { name: item }),
            ).not.toBeInTheDocument();
        }

        expect(
            screen.queryByRole('link', { name: 'common.settings.nav.staff' }),
        ).not.toBeInTheDocument();

        expect(nav).toBeInTheDocument();
    });

    it('offers no account documents to somebody without an account', () => {
        page.props.account = null;

        render(<SettingsLayout>content</SettingsLayout>);

        for (const item of [
            'common.settings.nav.package',
            'common.settings.nav.invoices',
            'common.settings.nav.receipts',
        ]) {
            expect(
                screen.queryByRole('link', { name: item }),
            ).not.toBeInTheDocument();
        }

        expect(
            screen.getByRole('link', { name: 'common.settings.nav.profile' }),
        ).toBeInTheDocument();
    });

    it('offers staff to a manager whose package includes it', () => {
        page.props.account = { allowsStaff: true, managesStaff: true };

        render(<SettingsLayout>content</SettingsLayout>);

        expect(
            screen.getByRole('link', { name: 'common.settings.nav.staff' }),
        ).toBeInTheDocument();
    });

    it('lights the entry that was pressed at once, and stays on screen meanwhile', () => {
        page.props.account = null;
        const lit = () =>
            screen
                .getAllByRole('link')
                .filter((link) => link.getAttribute('aria-current') === 'page')
                .map((link) => link.textContent);

        const { rerender } = render(<SettingsLayout>content</SettingsLayout>);
        expect(lit()).toEqual(['common.settings.nav.profile']);

        // Pressed; its page has not arrived. The real hook keeps its own
        // state and draws the frame again; this stand-in does not, so the
        // frame is handed something new to draw it again.
        opening.path = '/settings/security';
        rerender(<SettingsLayout>pressed</SettingsLayout>);
        expect(lit()).toEqual(['common.settings.nav.security']);

        // Going somewhere else altogether: nothing here is pressed.
        opening.path = '/orders';
        rerender(<SettingsLayout>elsewhere</SettingsLayout>);
        expect(lit()).toEqual(['common.settings.nav.profile']);
        opening.path = null;

        // What the skeleton of the next page leaves as it is (what-stays.ts).
        expect(screen.getByRole('navigation')).toHaveAttribute(
            'data-stays',
            'settings-menu',
        );
    });
});
