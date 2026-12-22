// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import SavedReplyComposer, { fillSavedReply } from './saved-reply-composer';

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, href }: { children: React.ReactNode; href: string }) => (
        <a href={href}>{children}</a>
    ),
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

const replies = [
    {
        id: '1',
        title: 'Greeting',
        shortcut: 'greet',
        body: 'Hello {owner}, about {ticket}.',
        team: true,
    },
    {
        id: '2',
        title: 'Refund on its way',
        shortcut: 'refund',
        body: 'Your refund for {ticket} is on its way.',
        team: false,
    },
];

const fill = { owner: 'Mitu', ticket: 'TKT-1', agent: 'Sadia' };

function setup() {
    render(
        <SavedReplyComposer
            id="reply"
            name="body"
            placeholder="Reply…"
            replies={replies}
            fill={fill}
        />,
    );

    return screen.getByPlaceholderText('Reply…') as HTMLTextAreaElement;
}

function type(field: HTMLTextAreaElement, value: string) {
    act(() => {
        fireEvent.change(field, {
            target: { value, selectionStart: value.length },
        });
    });
}

describe('saved replies in the reply box', () => {
    it('fills the placeholders it knows and leaves the rest', () => {
        expect(fillSavedReply('Hi {owner}, {ticket}, {unknown}', fill)).toBe(
            'Hi Mitu, TKT-1, {unknown}',
        );
    });

    it('opens a numbered list on "/", and a number inserts that reply, filled in', () => {
        const field = setup();

        type(field, 'Thanks. /');

        const options = screen.getAllByRole('option');
        expect(options).toHaveLength(2);
        expect(options[0].textContent).toContain('1');
        expect(options[0].textContent).toContain('/greet');

        act(() => {
            fireEvent.keyDown(field, { key: '1' });
        });

        expect(field.value).toBe('Thanks. Hello Mitu, about TKT-1.');
        expect(screen.queryByRole('listbox')).toBeNull();
    });

    it('narrows the list by shortcut or title, and Enter inserts the highlighted one', () => {
        const field = setup();

        type(field, '/ref');

        expect(screen.getAllByRole('option')).toHaveLength(1);

        act(() => {
            fireEvent.keyDown(field, { key: 'Enter' });
        });

        expect(field.value).toBe('Your refund for TKT-1 is on its way.');
    });

    it('finds a reply by words of its title however they are joined, as every search box does', () => {
        const field = setup();

        type(field, '/its-way');

        const options = screen.getAllByRole('option');
        expect(options).toHaveLength(1);
        expect(options[0].textContent).toContain('/refund');
    });

    it('moves with the arrows and closes with Esc, leaving what was typed', () => {
        const field = setup();

        type(field, '/');

        act(() => {
            fireEvent.keyDown(field, { key: 'ArrowDown' });
        });

        expect(
            screen.getAllByRole('option')[1].getAttribute('aria-selected'),
        ).toBe('true');

        act(() => {
            fireEvent.keyDown(field, { key: 'Escape' });
        });

        expect(screen.queryByRole('listbox')).toBeNull();
        expect(field.value).toBe('/');
    });

    it('does not open for a slash inside a word, like a date', () => {
        const field = setup();

        type(field, 'Delivered on 12/');

        expect(screen.queryByRole('listbox')).toBeNull();
    });
});
