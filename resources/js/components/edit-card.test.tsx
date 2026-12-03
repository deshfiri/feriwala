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

const { default: EditCard, EditForm } = await import('./edit-card');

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
});
