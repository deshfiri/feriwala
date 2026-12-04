// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            translations: {
                common: {
                    clipboard: {
                        copy: 'Copy :label',
                        copied: ':label :value copied',
                    },
                },
                withdrawal: {
                    admin: {
                        show_details: 'Show full account details',
                        hide_details: 'Hide account details',
                        account_holder: 'Account holder',
                        account_number: 'Account number',
                        account_type: 'Account type',
                        bank: 'Bank',
                        branch: 'Branch',
                        district: 'District',
                        routing_number: 'Routing number',
                        not_available: 'Not available',
                        details_failed: 'Could not load',
                    },
                },
            },
        },
    }),
}));

const error = vi.fn();

vi.mock('sonner', () => ({
    toast: { error: (m: string) => error(m), success: vi.fn() },
}));

const { default: PayoutAccountDetails } =
    await import('./payout-account-details');

const reply = (status: number, body: unknown) =>
    vi.fn((_url: string) =>
        Promise.resolve(
            new Response(JSON.stringify(body), {
                status,
                headers: { 'Content-Type': 'application/json' },
            }),
        ),
    );

beforeEach(() => error.mockClear());
afterEach(() => vi.unstubAllGlobals());

describe('the full payout account', () => {
    it('is not on the page until asked for, then shows every bank detail', async () => {
        const fetchMock = reply(200, {
            account: {
                type: 'bank_account',
                type_label: 'Bank account',
                account_holder_name: 'Karim Traders',
                account_number: '123456789012',
                account_type: 'Savings',
                bank_name: 'Test Bank',
                branch_name: 'Head Office',
                district: 'Dhaka',
                routing_number: '001120100',
            },
        });
        vi.stubGlobal('fetch', fetchMock);

        render(
            <PayoutAccountDetails url="/admin/account-withdrawals/W1/payout-details" />,
        );

        expect(screen.queryByText('123456789012')).not.toBeInTheDocument();

        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: /Show full account details/,
                }),
            );
        });

        expect(fetchMock.mock.calls[0][0]).toBe(
            '/admin/account-withdrawals/W1/payout-details',
        );

        for (const text of [
            'Karim Traders',
            '123456789012',
            'Savings',
            'Test Bank',
            'Head Office',
            'Dhaka',
            '001120100',
        ]) {
            expect(screen.getByText(text)).toBeInTheDocument();
        }

        fireEvent.click(
            screen.getByRole('button', { name: /Hide account details/ }),
        );
        expect(screen.queryByText('123456789012')).not.toBeInTheDocument();
    });

    it('shows a mobile wallet as name and number only', async () => {
        vi.stubGlobal(
            'fetch',
            reply(200, {
                account: {
                    type: 'bkash',
                    type_label: 'bKash',
                    account_holder_name: 'Karim',
                    account_number: '01711112222',
                    account_type: null,
                    bank_name: null,
                    branch_name: null,
                    district: null,
                    routing_number: null,
                },
            }),
        );

        render(<PayoutAccountDetails url="/x" />);
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: /Show full account details/,
                }),
            );
        });

        expect(screen.getByText('01711112222')).toBeInTheDocument();
        expect(screen.queryByText('Routing number')).not.toBeInTheDocument();
    });

    it('tells a refusal as a notification and shows nothing', async () => {
        vi.stubGlobal(
            'fetch',
            reply(409, { message: 'The partner changed this account.' }),
        );

        render(<PayoutAccountDetails url="/x" />);
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', {
                    name: /Show full account details/,
                }),
            );
        });

        expect(error).toHaveBeenCalledWith('The partner changed this account.');
        expect(
            screen.queryByTestId('payout-account-details'),
        ).not.toBeInTheDocument();
    });
});
