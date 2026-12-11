// @vitest-environment jsdom

import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const translations = {
    orders: {
        contacts: {
            log: 'Log a contact',
            save: 'Save',
            empty: 'No contact yet.',
            follow_up: 'Follow up :at',
            channels: { call: 'Call', sms: 'SMS' },
            directions: { outbound: 'We called', inbound: 'They called' },
            outcomes: { reached: 'Reached', no_answer: 'No answer' },
            fields: {
                summary: 'What they said',
                summary_optional: 'What happened (optional)',
                next_step: 'Next step',
            },
        },
    },
};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations, locale: { current: 'en' } } }),
}));

vi.mock('@/lib/xsrf', () => ({ xsrfToken: () => 'token' }));

const { default: CustomerContactLog } = await import('./customer-contact-log');

const byTest = (name: string) =>
    Array.from(document.querySelectorAll<HTMLElement>(`[data-test="${name}"]`));
const oneByTest = (name: string) => byTest(name)[0];

const entry = {
    id: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    channel: 'call',
    direction: 'outbound' as const,
    outcome: 'no_answer',
    outcome_tone: 'warning' as const,
    summary: null,
    next_step: 'Try again tomorrow',
    follow_up_at: null,
    author: 'Rafi',
    at: '2026-12-11T09:00:00+06:00',
};

afterEach(() => vi.unstubAllGlobals());

describe('the customer contact log', () => {
    it('lists what was logged with its outcome and next step', () => {
        render(
            <CustomerContactLog
                log={{ entries: [entry], url: '/contacts', can_add: false }}
            />,
        );

        const row = oneByTest('customer-contact-entry');
        expect(within(row).getByText('No answer')).toBeTruthy();
        expect(row.textContent).toContain('Try again tomorrow');
        expect(oneByTest('customer-contact-open') ?? null).toBeNull();
    });

    it('logs a call and shows the saved entry first, without a reload', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            status: 201,
            json: async () => ({
                contact: {
                    ...entry,
                    id: '01ARZ3NDEKTSV4RRFFQ69G5FAW',
                    outcome: 'reached',
                    outcome_tone: 'success',
                    summary: 'Home after 5pm',
                },
            }),
        });
        vi.stubGlobal('fetch', fetchMock);

        render(
            <CustomerContactLog
                log={{ entries: [entry], url: '/contacts', can_add: true }}
            />,
        );

        fireEvent.click(oneByTest('customer-contact-open'));
        fireEvent.change(screen.getByLabelText('What they said'), {
            target: { value: '  Home after 5pm ' },
        });
        fireEvent.submit(oneByTest('customer-contact-form'));

        await waitFor(() =>
            expect(byTest('customer-contact-entry')).toHaveLength(2),
        );

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
        expect(url).toBe('/contacts');
        expect(JSON.parse(init.body as string)).toMatchObject({
            channel: 'call',
            direction: 'outbound',
            outcome: 'reached',
            summary: 'Home after 5pm',
            next_step: null,
            follow_up_at: null,
        });
        expect(byTest('customer-contact-entry')[0].textContent).toContain(
            'Home after 5pm',
        );
        expect(oneByTest('customer-contact-form') ?? null).toBeNull();
    });

    it("shows the server's reason when an entry is refused", async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: false,
                status: 422,
                json: async () => ({
                    errors: { summary: ['Say what the customer said.'] },
                }),
            }),
        );

        render(
            <CustomerContactLog
                log={{ entries: [], url: '/contacts', can_add: true }}
            />,
        );

        fireEvent.click(oneByTest('customer-contact-open'));
        fireEvent.submit(oneByTest('customer-contact-form'));

        expect(
            await screen.findByText('Say what the customer said.'),
        ).toBeTruthy();
    });
});
