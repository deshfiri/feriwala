// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

let succeed: (page: unknown) => void = () => {};

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            children,
            onSuccess,
        }: {
            children: (state: unknown) => unknown;
            onSuccess: (page: unknown) => void;
        }) => {
            succeed = onSuccess;

            return createElement(
                'form',
                null,
                children({ errors: {}, processing: false }) as never,
            );
        },
        usePage: () => ({ props: { translations: {} } }),
    };
});

const {
    default: EditCard,
    EditForm,
    EditFormActions,
    LockedField,
} = await import('./edit-card');

const card = (canEdit = true) => (
    <EditCard
        title="Mail"
        canEdit={canEdit}
        summary={[
            { label: 'Server', value: 'smtp.example' },
            { label: 'Password', value: null },
            { label: 'Sending', value: true },
        ]}
        after={<p>Test it</p>}
    >
        <EditForm action="/x" method="put">
            {() => <input aria-label="Server" defaultValue="smtp.example" />}
        </EditForm>
    </EditCard>
);

const edit = () =>
    act(() => {
        screen
            .getByRole('button', { name: 'common.actions.edit: Mail' })
            .click();
    });

describe('edit card', () => {
    it('shows what is saved, opens on Edit and closes again when it is saved', () => {
        render(card());

        expect(screen.getByText('smtp.example')).toBeInTheDocument();
        expect(screen.getByText('common.saved.not_set')).toBeInTheDocument();
        expect(screen.getByText('common.saved.on')).toBeInTheDocument();
        expect(screen.queryByRole('textbox')).toBeNull();

        edit();
        expect(screen.getByRole('textbox')).toHaveValue('smtp.example');
        expect(screen.queryByText('common.saved.on')).toBeNull();
        expect(screen.getByText('Test it')).toBeInTheDocument();

        act(() => succeed({}));
        expect(screen.queryByRole('textbox')).toBeNull();
    });

    it('throws away what was typed on Cancel', () => {
        render(card());
        edit();
        fireEvent.change(screen.getByRole('textbox'), {
            target: { value: 'other' },
        });
        act(() => {
            screen
                .getByRole('button', { name: 'common.actions.cancel: Mail' })
                .click();
        });
        edit();

        expect(screen.getByRole('textbox')).toHaveValue('smtp.example');
    });

    it('offers no Edit to someone who may only look', () => {
        render(card(false));

        expect(screen.queryByRole('button')).toBeNull();
    });

    it('opens its form in the card itself, never a pop-up, with Cancel only at the top (Settings, 2026-12-27)', () => {
        render(
            <EditCard
                title="Your details"
                leading={<span>photo</span>}
                extraActions={<button type="button">Upload photo</button>}
                summary={[{ label: 'Name', value: 'Mitu' }]}
            >
                <EditForm action="/x" method="patch">
                    {({ processing }) => (
                        <EditFormActions
                            processing={processing}
                            saveLabel="Save"
                        />
                    )}
                </EditForm>
            </EditCard>,
        );

        expect(screen.getByText('photo')).toBeInTheDocument();
        expect(
            screen.getAllByRole('button').map((button) => button.textContent),
        ).toEqual(['Upload photo', 'common.actions.edit']);

        act(() => {
            screen
                .getByRole('button', {
                    name: 'common.actions.edit: Your details',
                })
                .click();
        });

        expect(screen.queryByRole('dialog')).toBeNull();
        expect(
            screen.getAllByRole('button').map((button) => button.textContent),
        ).toEqual(['Upload photo', 'common.actions.cancel', 'Save']);
    });

    it('shows what its form cannot change in a box that cannot be typed in', () => {
        render(
            <>
                <LockedField label="Account">BNJ-1</LockedField>
                <LockedField label="Licence">{null}</LockedField>
            </>,
        );

        expect(
            screen.getByRole('group', { name: 'Account' }).textContent,
        ).toContain('BNJ-1');
        expect(
            screen.getByRole('group', { name: 'Licence' }).textContent,
        ).toContain('common.saved.not_set');
        expect(screen.queryByRole('textbox')).toBeNull();
    });
});
