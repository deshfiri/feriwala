// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { SupportMessage } from '@/types/support';
import TicketConversation from './ticket-conversation';

let save: () => void = () => {};

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Form: ({
            action,
            onSuccess,
            children,
        }: {
            action: string;
            onSuccess: () => void;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) => {
            save = onSuccess;

            return createElement(
                'form',
                { 'data-action': action },
                children({ errors: {}, processing: false }) as never,
            );
        },
    };
});

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));

const message = (over: Partial<SupportMessage>): SupportMessage => ({
    id: 'm1',
    author: 'Agent One',
    from: 'staff',
    internal: false,
    body: 'It ships on Mnday.',
    created_at: '2026-12-31T10:00:00+06:00',
    edited_at: null,
    can_edit: true,
    attachments: [],
    ...over,
});

const conversation = (messages: SupportMessage[], staff = true) => (
    <TicketConversation
        messages={messages}
        history={[]}
        olderMessages={0}
        viewer={staff ? 'staff' : 'partner'}
        editForm={
            staff
                ? (id) => ({ action: `/messages/${id}`, method: 'post' })
                : undefined
        }
    />
);

const EDIT = { name: 'support.edit_message' };

describe('editing a message in the conversation', () => {
    it("offers it on the agent's own messages only", () => {
        render(
            conversation([
                message({}),
                message({ id: 'm2', author: 'Agent Two', can_edit: false }),
                message({ id: 'm3', from: 'partner', can_edit: false }),
            ]),
        );

        expect(screen.getAllByRole('button', EDIT)).toHaveLength(1);
    });

    it('opens on the message itself, and keeps what is typed while the conversation is asked for again', () => {
        const { rerender } = render(conversation([message({})]));

        fireEvent.click(screen.getByRole('button', EDIT));
        const box = screen.getByRole('textbox');

        expect(box).toHaveValue('It ships on Mnday.');
        expect(box.closest('form')).toHaveAttribute(
            'data-action',
            '/messages/m1',
        );

        // Selected, then another window and back: still selected.
        (box as HTMLTextAreaElement).setSelectionRange(0, 2);
        fireEvent.blur(box);
        fireEvent.focus(box);
        expect((box as HTMLTextAreaElement).selectionEnd).toBe(2);

        fireEvent.change(box, { target: { value: 'It ships on Monday.' } });
        rerender(
            conversation([message({}), message({ id: 'm4', from: 'partner' })]),
        );

        expect(screen.getByRole('textbox')).toHaveValue('It ships on Monday.');
    });

    it('closes when saved, and on Escape', async () => {
        const { act } = await import('react');
        render(conversation([message({})]));

        fireEvent.click(screen.getByRole('button', EDIT));
        act(() => save());
        expect(screen.queryByRole('textbox')).toBeNull();

        fireEvent.click(screen.getByRole('button', EDIT));
        fireEvent.keyDown(screen.getByRole('textbox'), { key: 'Escape' });
        expect(screen.queryByRole('textbox')).toBeNull();
    });

    it('tells the partner a message was edited, without offering to edit it', () => {
        render(
            conversation(
                [message({ edited_at: '2026-12-31T10:05:00+06:00' })],
                false,
            ),
        );

        expect(screen.getByText(/support\.edited/)).toBeInTheDocument();
        expect(screen.queryByRole('button', EDIT)).toBeNull();
    });
});
