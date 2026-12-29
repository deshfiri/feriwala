// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const submitted = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: object) => never;
        }) =>
            createElement(
                'form',
                {
                    onSubmit: (event: SubmitEvent) => {
                        event.preventDefault();
                        submitted(
                            action,
                            Object.fromEntries(
                                new FormData(event.target as HTMLFormElement),
                            ),
                        );
                    },
                },
                children({ errors: {}, processing: false }),
            ),
        Link: ({ href, children }: { href: string; children: never }) =>
            createElement('a', { href }, children),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: ClosureCard } = await import('./closure-card');

type Item = Parameters<typeof ClosureCard>[0]['unsettled'][number];

const orders: Item = {
    key: 'orders',
    label: 'Orders not finished',
    count: 3,
    amount: null,
    url: '/admin/orders?partner=1',
};
const wallet: Item = {
    key: 'wallet',
    label: 'Money to withdraw',
    count: null,
    amount: {
        amount: '500.00',
        currency: 'BDT',
        formatted: '৳500.00',
    } as never,
    url: null,
};

const show = (closed: boolean, unsettled: Item[] = []) =>
    render(
        <ClosureCard
            closed={closed}
            holder="partner"
            unsettled={unsettled}
            form={{ action: closed ? '/reopen' : '/close', method: 'post' }}
            noteName="feedback"
        />,
    );

const button = (name: string) =>
    screen.getAllByRole<HTMLButtonElement>('button', {
        name: `account.closure.${name}`,
    });

/** Open the pop-up, give a ready-made reason, and press its button. */
const answer = (name: string) => {
    fireEvent.click(button(name)[0]);
    fireEvent.change(screen.getByRole('combobox'), {
        target: {
            value: screen.getAllByRole<HTMLOptionElement>('option')[1].value,
        },
    });
    fireEvent.click(button(name).pop()!);
};

beforeEach(() => submitted.mockClear());

describe('closing an account', () => {
    it('waits while something is not settled, and says what and where', () => {
        show(false, [orders, wallet]);

        expect(button('close')[0].disabled).toBe(true);
        expect(screen.getByText('account.closure.not_settled')).toBeTruthy();
        expect(screen.getByText('3')).toBeTruthy();
        expect(screen.getByText('৳500.00')).toBeTruthy();
        expect(
            screen
                .getByRole('link', { name: 'Orders not finished' })
                .getAttribute('href'),
        ).toBe('/admin/orders?partner=1');
        // Not a page this person may open.
        expect(
            screen.queryByRole('link', { name: 'Money to withdraw' }),
        ).toBeNull();
    });

    it('asks for a reason in a pop-up once everything is settled', () => {
        show(false);

        expect(screen.getByText('account.closure.all_settled')).toBeTruthy();
        expect(screen.queryByText('account.closure.close_title')).toBeNull();

        answer('close');

        expect(screen.getByText('account.closure.close_title')).toBeTruthy();
        expect(submitted).toHaveBeenCalledExactlyOnceWith(
            '/close',
            expect.objectContaining({
                reason: expect.stringMatching(/.+/),
                feedback: '',
            }),
        );
    });
});

it('reopens a closed account from the same card', () => {
    show(true);

    expect(screen.getByText('account.closure.is_closed')).toBeTruthy();
    answer('reopen');

    expect(submitted).toHaveBeenCalledExactlyOnceWith(
        '/reopen',
        expect.anything(),
    );
});
