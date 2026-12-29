// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const submitted = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            action,
            transform,
            children,
        }: {
            action: string;
            transform: (data: object) => object;
            children: (state: object) => never;
        }) =>
            createElement(
                'form',
                {
                    onSubmit: (event: SubmitEvent) => {
                        event.preventDefault();
                        submitted(action, transform({}));
                    },
                },
                children({ errors: {}, processing: false }),
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { ConfirmProvider } =
    await import('@/components/confirm/confirm-provider');
const { default: SuspensionControls, SuspensionEnd } =
    await import('./suspension-controls');

const lengths = ['3_days', 'custom', 'until_removed'].map((value) => ({
    value,
    label: value,
}));

const show = (
    can: { suspend?: boolean; change?: boolean; reactivate?: boolean },
    until: string | null = null,
) =>
    render(
        <ConfirmProvider>
            <SuspensionControls
                can={{
                    suspend: false,
                    change: false,
                    reactivate: false,
                    ...can,
                }}
                forms={{
                    suspend: { action: '/suspend', method: 'post' },
                    change: { action: '/change', method: 'post' },
                    reactivate: { action: '/reactivate', method: 'post' },
                }}
                noteName="note"
                suspension={{ suspended: !can.suspend, until, lengths }}
            />
        </ConfirmProvider>,
    );

const button = (name: string) =>
    screen.getByRole('button', { name: `account.suspension.${name}` });

const chooseReason = () => {
    const reason = screen.getAllByRole('combobox').pop()!;
    const options = within(reason).getAllByRole<HTMLOptionElement>('option');
    fireEvent.change(reason, { target: { value: options[1].value } });
};

const submit = () =>
    document.querySelector<HTMLElement>('[data-test=suspension-submit]')!;

beforeEach(() => submitted.mockClear());

describe('suspending an account', () => {
    it('is until removed unless a period is chosen, and asks once more', async () => {
        show({ suspend: true });
        fireEvent.click(button('suspend_action'));
        // Its name and its fields, and nothing to read besides (owner, 2026-12-29).
        expect(document.querySelectorAll('[role=dialog] p')).toHaveLength(0);

        const [length] = screen.getAllByRole<HTMLSelectElement>('combobox');
        expect(length.value).toBe('until_removed');
        fireEvent.change(length, { target: { value: '3_days' } });
        chooseReason();

        fireEvent.click(submit());
        const confirm = await screen.findByText(
            'account.suspension.suspend_confirm',
        );
        expect(submitted).not.toHaveBeenCalled();

        fireEvent.click(
            within(confirm.closest<HTMLElement>('[role]')!).getByRole(
                'button',
                { name: 'account.suspension.suspend_action' },
            ),
        );
        await vi.waitFor(() =>
            expect(submitted).toHaveBeenCalledExactlyOnceWith('/suspend', {
                length: '3_days',
                ends_at: '',
            }),
        );
    });
});

describe('a suspended account', () => {
    it('offers another period or lifting it, never suspending it again', () => {
        show({ change: true, reactivate: true });

        expect(button('change_action')).toBeTruthy();
        expect(button('reactivate_action')).toBeTruthy();
        expect(
            screen.queryByRole('button', {
                name: 'account.suspension.suspend_action',
            }),
        ).toBeNull();
    });

    it('sends the new period', () => {
        show({ change: true }, '2027-01-05T09:00:00+00:00');
        fireEvent.click(button('change_action'));
        expect(screen.getByText('account.suspension.ends_now')).toBeTruthy();
        fireEvent.change(screen.getAllByRole('combobox')[0], {
            target: { value: '3_days' },
        });
        chooseReason();
        fireEvent.click(submit());

        expect(submitted).toHaveBeenCalledExactlyOnceWith('/change', {
            length: '3_days',
            ends_at: '',
        });
    });

    it('is lifted with no period to choose', () => {
        show({ reactivate: true });
        fireEvent.click(button('reactivate_action'));

        expect(screen.getAllByRole('combobox')).toHaveLength(1);
        chooseReason();
        fireEvent.click(submit());
        expect(submitted).toHaveBeenCalledExactlyOnceWith('/reactivate', {});
    });

    it('says until when beside its status, and nothing when it is not suspended', () => {
        const { container, rerender } = render(
            <SuspensionEnd
                suspension={{ suspended: true, until: null, lengths }}
            />,
        );
        expect(container.textContent).toBe('account.suspension.until_removed');

        rerender(
            <SuspensionEnd
                suspension={{ suspended: false, until: null, lengths }}
            />,
        );
        expect(container.textContent).toBe('');
    });
});
