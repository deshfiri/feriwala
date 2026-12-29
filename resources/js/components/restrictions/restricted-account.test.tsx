// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const page: { props: Record<string, unknown> } = { props: {} };

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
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

const { default: RestrictedAccount } = await import('./restricted-account');

const show = (props: Record<string, unknown> = {}) =>
    render(
        <RestrictedAccount
            restriction="suspended"
            business={{ name: 'Zulu Traders', reference: 'P-000123' }}
            suspended_until={null}
            verification_url={null}
            tickets="/support"
            {...props}
        />,
    );

const hrefs = () =>
    screen.getAllByRole('link').map((link) => link.getAttribute('href'));

beforeEach(() => {
    page.props = {
        translations: {},
        account: {
            status: 'suspended',
            managesStaff: true,
            managesSupport: true,
        },
    };
});

describe('the window of a suspended or closed account', () => {
    it('says when a suspension ends by itself, and nothing when it does not', () => {
        const end = () => document.querySelector('[data-test=suspended-until]');

        show().unmount();
        expect(end()).toBeNull();

        show({ suspended_until: '2027-01-05T09:00:00+00:00' });
        expect(end()?.textContent).toBe('account.suspension.opens_at');
    });

    it.each(['suspended', 'closed'])(
        'says a %s account is, whose it is, and how to reach support',
        (restriction) => {
            show({ restriction });

            expect(
                screen.getByRole('heading', {
                    name: `account.panel_restricted.${restriction}.title`,
                }),
            ).toBeInTheDocument();
            expect(screen.getByText('Zulu Traders')).toBeInTheDocument();
            expect(hrefs()).toEqual(['/support/create', '/support']);
        },
    );

    it('offers the verification Banij is waiting for', () => {
        show({ verification_url: '/kyc' });

        expect(hrefs()).toContain('/kyc');
    });

    it('sends a team member who may not open tickets to the owner', () => {
        page.props.account = { status: 'closed', managesStaff: false };
        show({ restriction: 'closed' });

        expect(screen.queryAllByRole('link')).toEqual([]);
        expect(
            screen.getByText('account.panel_restricted.closed.ask_owner'),
        ).toBeInTheDocument();
    });
});
