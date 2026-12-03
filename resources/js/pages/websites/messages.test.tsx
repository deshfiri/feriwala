// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        setLayoutProps: () => undefined,
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: WebsiteMessages } = await import('./messages');

const website = {
    id: '01WEBSITE',
    name: 'Nasrin Fashion',
    host: 'nasrin.feriwala.shop',
    status: 'active',
    status_label: 'Active',
    is_live: true,
    connection_health: 'healthy',
    last_synced_at: null,
    outstanding_charges: 0,
    account: null,
    created_at: '2026-09-16T10:00:00+06:00',
};

describe('contact messages', () => {
    it('shows each message with a way to answer it', () => {
        render(
            <WebsiteMessages
                website={website}
                unread={1}
                messages={{
                    data: [
                        {
                            id: '01MSG',
                            name: 'Rahim',
                            email: 'rahim@example.com',
                            phone: '01812345678',
                            subject: 'Size question',
                            message: 'Do you have the blue panjabi in XL?',
                            read: false,
                            emailed: true,
                            received_at: '2026-12-02T10:00:00+06:00',
                        },
                    ],
                    current_page: 1,
                    last_page: 1,
                    total: 1,
                }}
            />,
        );

        expect(screen.getByText('Size question')).toBeInTheDocument();
        expect(
            screen.getByText('Do you have the blue panjabi in XL?'),
        ).toBeInTheDocument();
        expect(
            document.querySelector('a[href^="mailto:rahim@example.com"]'),
        ).not.toBeNull();
        expect(
            document.querySelector('a[href="tel:01812345678"]'),
        ).not.toBeNull();
    });

    it('says when there is nothing yet', () => {
        render(
            <WebsiteMessages
                website={website}
                unread={0}
                messages={{ data: [], current_page: 1, last_page: 1, total: 0 }}
            />,
        );

        expect(screen.getByText('website.messages.empty')).toBeInTheDocument();
    });
});
