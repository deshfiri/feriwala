// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { openCards } from '@/test/open-cards';
import type { PlatformCard } from './marketing';

vi.mock('@/hooks/use-opening-path', () => ({ useOpeningPath: () => null }));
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
            children: (s: {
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

const { default: WebsiteMarketing } = await import('./marketing');

const website = {
    id: '01WEBSITE',
    name: 'Nasrin Fashion',
    host: 'nasrin.example',
    status: 'active',
    status_label: 'Active',
    is_live: true,
    connection_health: 'healthy',
    last_synced_at: null,
    outstanding_charges: 0,
    account: null,
    created_at: '2026-09-16T10:00:00+06:00',
};

function card(overrides: Partial<PlatformCard> = {}): PlatformCard {
    return {
        platform: 'meta',
        label: 'Meta',
        fields: ['pixel_id', 'test_event_code'],
        secret_fields: ['capi_access_token'],
        choices: { browser_tags: ['pixel', 'gtm'] },
        enabled: true,
        settings: { pixel_id: '1234567890123' },
        secrets_set: { capi_access_token: true },
        status: 'connected',
        status_checked_at: null,
        last_success_at: '2026-12-02T10:00:00+06:00',
        last_failure_at: null,
        last_error: null,
        feed_url: 'https://nasrin.example/feeds/meta.xml',
        feed_last_fetched_at: null,
        feed_item_count: null,
        offline_conversions_url: null,
        counts: { sent: 4, pending: 0, failed: 1, duplicates: 2 },
        log: [
            {
                id: '01EV',
                event: 'Purchase',
                source: 'order',
                status: 'failed',
                attempts: 2,
                duplicates: 0,
                error: 'HTTP 400: bad token',
                response_status: 400,
                is_test: false,
                created_at: '2026-12-02T10:00:00+06:00',
                sent_at: null,
            },
        ],
        ...overrides,
    };
}

describe('marketing & tracking', () => {
    it('shows each platform with its ids, never a saved secret, its feed and its failed events', () => {
        render(
            <WebsiteMarketing
                website={website}
                options={{
                    cod_purchase_trigger: 'confirmed',
                    consent_mode: 'granted',
                    report_milestones: false,
                }}
                triggers={['placed', 'confirmed', 'delivered']}
                platforms={[card()]}
            />,
        );

        expect(screen.getByText('1234567890123')).toBeInTheDocument();
        openCards();
        expect(screen.getByDisplayValue('1234567890123')).toBeInTheDocument();
        const token = document.querySelector(
            'input[name="capi_access_token"]',
        ) as HTMLInputElement;
        expect(token.type).toBe('password');
        expect(token.value).toBe('');
        expect(
            document.querySelector(
                'input[name="clear[]"][value="capi_access_token"]',
            ),
        ).not.toBeNull();
        expect(
            screen.getByText('https://nasrin.example/feeds/meta.xml'),
        ).toBeInTheDocument();
        expect(screen.getByText('HTTP 400: bad token')).toBeInTheDocument();
        expect(
            (
                document.querySelector(
                    'input[name="cod_purchase_trigger"][value="confirmed"]',
                ) as HTMLInputElement
            ).checked,
        ).toBe(true);
    });
});
