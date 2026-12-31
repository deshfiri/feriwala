// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.fn();
const put = vi.fn();
let sent: Record<string, unknown> = {};

vi.mock('@inertiajs/react', async () => {
    const { createElement, useState } = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children }: { href: unknown; children: unknown }) =>
            createElement(
                'a',
                {
                    href:
                        typeof href === 'string'
                            ? href
                            : (href as { url: string }).url,
                },
                children as never,
            ),
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = useState<T>(initial);
            let transform: (value: T) => Record<string, unknown> = (value) =>
                value;

            return {
                data,
                setData: (key: keyof T, value: unknown) =>
                    setState((previous) => ({ ...previous, [key]: value })),
                transform: (
                    callback: (value: T) => Record<string, unknown>,
                ) => {
                    transform = callback;
                },
                post: (url: string) => {
                    sent = transform(data);
                    post(url);
                },
                put: (url: string) => {
                    sent = transform(data);
                    put(url);
                },
                processing: false,
                errors: {},
            };
        },
        usePage: () => ({ props: { translations: {}, permissions: {} } }),
    };
});

// The editor is a contenteditable of its own; a plain box stands in for it.
vi.mock('@/components/forms/rich-text-editor', async () => {
    const { createElement } = await import('react');

    return {
        RICH_TEXT: '',
        default: ({ id }: { id: string }) => createElement('textarea', { id }),
    };
});

const { ConfirmProvider } =
    await import('@/components/confirm/confirm-provider');
const { default: NotificationForm } = await import('./form');

function renderNotificationForm(
    notification: Parameters<typeof NotificationForm>[0]['notification'] = null,
) {
    return render(
        <ConfirmProvider>
            <NotificationForm
                panel="partners"
                notification={notification}
                languages={[
                    { value: 'en', label: 'English' },
                    { value: 'bn', label: 'বাংলা' },
                ]}
                kinds={[
                    { value: 'announcement', label: 'Announcement' },
                    { value: 'notice', label: 'Important notice' },
                ]}
                audiences={{ all: 7, activated: 5, onboarding: 2 }}
                sms_max={480}
                email_delivery={{ transport: 'smtp', delivers: true }}
            />
        </ConfirmProvider>,
    );
}

describe('the notification form', () => {
    beforeEach(() => {
        post.mockClear();
        put.mockClear();
        sent = {};
    });

    it('saves a draft without asking', () => {
        renderNotificationForm();

        fireEvent.click(
            screen.getByRole('button', { name: 'announcements.save.draft' }),
        );

        expect(post).toHaveBeenCalledWith('/admin/notifications/partners');
        expect(sent).toMatchObject({ intent: 'draft', scheduled_at: null });
    });

    it('is English until Bangla is chosen, then sends and spells the text as Bangla', () => {
        renderNotificationForm();

        const subject = screen.getByLabelText('announcements.email_subject');

        expect(screen.getByLabelText('English')).toBeChecked();
        expect(subject).toHaveAttribute('lang', 'en');

        fireEvent.click(screen.getByLabelText('বাংলা'));
        fireEvent.click(
            screen.getByRole('button', { name: 'announcements.save.draft' }),
        );

        expect(subject).toHaveAttribute('lang', 'bn');
        expect(sent).toMatchObject({ locale: 'bn' });
    });

    it('asks before publishing, and sends nothing until confirmed', async () => {
        renderNotificationForm();

        fireEvent.click(
            screen.getByRole('button', { name: 'announcements.save.publish' }),
        );
        const dialog = await screen.findByRole('dialog');

        expect(post).not.toHaveBeenCalled();

        fireEvent.click(
            within(dialog).getByRole('button', {
                name: 'announcements.save.publish',
            }),
        );
        await vi.waitFor(() => expect(post).toHaveBeenCalled());

        expect(sent).toMatchObject({ intent: 'publish', scheduled_at: null });
    });

    it('schedules for the moment chosen, with its offset', () => {
        renderNotificationForm();

        fireEvent.click(
            screen.getByText('announcements.when_options.schedule'),
        );
        fireEvent.click(screen.getByLabelText('announcements.scheduled_at'));
        const press = (selector: string) =>
            fireEvent.click(document.querySelector(selector)!);
        press('[data-test="date-heading"]');
        press('[data-test="date-heading"]');
        press('[data-option="2027"]');
        press('[data-option="2027-01"]');
        press('[data-day="2027-01-05"]');
        fireEvent.click(screen.getByLabelText(/^common.date_field.hour/));
        press('[data-option="9"]');
        press('[data-option="30"]');
        fireEvent.click(screen.getByText('common.date_field.am'));
        fireEvent.click(screen.getByText('common.date_field.done'));
        fireEvent.click(
            screen.getByRole('button', { name: 'announcements.save.schedule' }),
        );

        expect(sent).toMatchObject({
            intent: 'schedule',
            scheduled_at: new Date('2027-01-05T09:30').toISOString(),
        });
    });

    it('changes a saved notification in place, keeping its schedule', () => {
        renderNotificationForm({
            id: '01NOTE',
            kind: 'notice',
            locale: 'en',
            channels: ['bell'],
            audience: 'all',
            email_subject: 'Eid hours',
            email_body: null,
            sms_body: null,
            status: 'scheduled',
            scheduled_at: '2027-01-05T03:30:00+00:00',
            selected: [],
        });

        fireEvent.click(
            screen.getByRole('button', { name: 'announcements.save.schedule' }),
        );

        expect(put).toHaveBeenCalledWith(
            '/admin/notifications/partners/01NOTE',
        );
        expect(sent).toMatchObject({
            kind: 'notice',
            email_subject: 'Eid hours',
            scheduled_at: '2027-01-05T03:30:00.000Z',
        });
    });
});
