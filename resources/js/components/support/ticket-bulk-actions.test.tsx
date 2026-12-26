// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({ router: { post } }));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

const { default: TicketBulkActions } = await import('./ticket-bulk-actions');

const statuses = [
    { value: 'in_progress', label: 'In progress' },
    { value: 'resolved', label: 'Resolved' },
];
const priorities = [{ value: 'urgent', label: 'Urgent' }];
const agents = [{ value: '01AGENT', label: 'Mirza' }];

function open(menu: string) {
    const trigger = screen.getByRole('button', { name: new RegExp(menu) });
    fireEvent.keyDown(trigger, { key: 'Enter' });
}

/**
 * One change to the selected tickets (owner, 2026-12-26): a status, an agent or
 * a priority, sent with the tickets; resolving asks for the resolution first.
 */
describe('ticket bulk actions', () => {
    beforeEach(() => post.mockReset());

    it('sends the selected tickets with the priority chosen', async () => {
        render(
            <TicketBulkActions
                ids={['T1', 'T2']}
                statuses={statuses}
                agents={agents}
                priorities={priorities}
                onDone={() => {}}
            />,
        );

        open('support.bulk.priority_label');
        fireEvent.click(
            await screen.findByRole('menuitem', { name: 'Urgent' }),
        );

        expect(post).toHaveBeenCalledWith(
            expect.stringContaining('/support/bulk'),
            { tickets: ['T1', 'T2'], action: 'priority', priority: 'urgent' },
            expect.any(Object),
        );
    });

    it('asks for the resolution before resolving, and sends it once for them all', async () => {
        render(
            <TicketBulkActions
                ids={['T1', 'T2']}
                statuses={statuses}
                agents={agents}
                priorities={priorities}
                onDone={() => {}}
            />,
        );

        open('support.bulk.status_label');
        fireEvent.click(
            await screen.findByRole('menuitem', { name: 'Resolved' }),
        );

        expect(post).not.toHaveBeenCalled();

        const resolve = await screen.findByRole('button', {
            name: 'support.bulk.resolve',
        });
        expect(resolve).toBeDisabled();

        fireEvent.change(
            screen.getByRole('textbox', { name: 'support.bulk.resolve_title' }),
            { target: { value: 'Courier re-sent every parcel.' } },
        );
        fireEvent.click(resolve);

        expect(post).toHaveBeenCalledWith(
            expect.stringContaining('/support/bulk'),
            {
                tickets: ['T1', 'T2'],
                action: 'status',
                status: 'resolved',
                resolution_summary: 'Courier re-sent every parcel.',
            },
            expect.any(Object),
        );
    });
});
