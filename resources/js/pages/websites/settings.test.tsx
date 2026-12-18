// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { openCards } from '@/test/open-cards';
import type { WebsiteDetail } from '@/types/website';

/** The part of the page that is open, as the address names it. */
let section = '';

vi.mock('@/hooks/use-opening-path', () => ({ useOpeningPath: () => null }));
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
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
        useForm: () => ({ post: vi.fn(), processing: false, errors: {} }),
        usePage: () => ({
            props: { translations: {} },
            // Each part at its own address (D68).
            url: `/websites/01WEBSITE/settings/${section}`,
        }),
    };
});

const { default: WebsiteSettings } = await import('./settings');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

function website(overrides: Partial<WebsiteDetail> = {}): WebsiteDetail {
    return {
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
        subdomain: 'nasrin',
        domain: null,
        requested_address: null,
        tagline: 'Everyday cotton',
        about: null,
        theme: 'classic',
        primary_color: '#111111',
        secondary_color: '#f97316',
        logo_url: null,
        banner_url: null,
        contact: {
            email: 'hello@nasrin.example',
            phone: null,
            address: null,
        },
        charges_summary: {
            setup: money('0.00'),
            domain: money('0.00'),
            hosting: money('0.00'),
            required_deposit: money('0.00'),
            minimum_balance: money('0.00'),
        },
        lifecycle: {
            activated_at: null,
            expires_at: null,
            grace_ends_at: null,
            suspended_at: null,
            suspension_reason: null,
            maintenance_message: null,
        },
        connection: {
            health: 'healthy',
            health_label: 'Healthy',
            api_connected_at: null,
            webhook_connected_at: null,
            last_synced_at: null,
        },
        charges: [],
        domains: [],
        hostings: [],
        history: [],
        ...overrides,
    };
}

const themes = [
    { value: 'classic', label: 'Classic' },
    { value: 'modern', label: 'Modern' },
    { value: 'minimal', label: 'Minimal' },
];

const limits = {
    max_bytes: 2 * 1024 * 1024,
    accepted: ['image/jpeg', 'image/png', 'image/webp'],
};

beforeEach(() => {
    section = '';
});

describe('website settings', () => {
    it('shows one part at a time, and sends the rest back unchanged', () => {
        const page = () => (
            <WebsiteSettings
                website={website({ about: '<p>Since 1990.</p>' })}
                themes={themes}
                image_limits={limits}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />
        );
        const value = (name: string) =>
            [...document.querySelectorAll<HTMLInputElement>(`[name="${name}"]`)]
                .filter((field) => field.type !== 'radio' || field.checked)
                .map((field) => field.value);

        // Every card that saves the one form carries all of its fields, once.
        for (const part of ['design', 'home', 'details']) {
            section = part;
            const { unmount } = render(page());

            expect(value('name')).toEqual([]);
            openCards();

            const forms = [...document.querySelectorAll('form')].filter(
                (form) => form.querySelector('[name="name"]'),
            );
            // Home has no form of its own now the banner is gone (2026-12-19).
            expect(forms).toHaveLength(
                part === 'details' ? 3 : part === 'home' ? 0 : 1,
            );

            for (const form of forms) {
                const inForm = (name: string) =>
                    [
                        ...form.querySelectorAll<HTMLInputElement>(
                            `[name="${name}"]`,
                        ),
                    ]
                        .filter(
                            (field) => field.type !== 'radio' || field.checked,
                        )
                        .map((field) => field.value);

                expect(inForm('name')).toEqual(['Nasrin Fashion']);
                expect(inForm('tagline')).toEqual(['Everyday cotton']);
                expect(inForm('about')).toEqual(['<p>Since 1990.</p>']);
                expect(inForm('theme')).toEqual(['classic']);
                expect(inForm('primary_color')).toEqual(['#111111']);
                expect(inForm('secondary_color')).toEqual(['#f97316']);
                expect(inForm('contact_email')).toEqual([
                    'hello@nasrin.example',
                ]);
                expect(inForm('contact_phone')).toEqual(['']);
                expect(inForm('contact_address')).toEqual(['']);
                expect(inForm('banner_link_url')).toEqual(['']);
            }

            unmount();
        }

        section = 'social';
        render(page());
        expect(value('name')).toEqual([]);
        expect(
            screen.getAllByRole('link', { current: 'page' })[0],
        ).toHaveTextContent(/website\.menu\.social/i);
    });

    it('offers to remove an image only once there is one', () => {
        const { unmount } = render(
            <WebsiteSettings
                website={website()}
                themes={themes}
                image_limits={limits}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        openCards();
        expect(
            screen.queryByRole('button', { name: 'website.settings.remove' }),
        ).not.toBeInTheDocument();

        unmount();

        render(
            <WebsiteSettings
                website={website({
                    logo_url: 'https://example.test/storage/websites/logo.png',
                })}
                themes={themes}
                image_limits={limits}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        openCards();
        expect(
            screen.getAllByRole('button', { name: 'website.settings.remove' }),
        ).toHaveLength(1);
    });

    it('takes a favicon, and offers no way to create a product', () => {
        render(
            <WebsiteSettings
                website={website()}
                themes={themes}
                image_limits={limits}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        openCards();
        expect(
            document.querySelector('input[name="image"][id="website-favicon"]'),
        ).not.toBeNull();

        // §16.3: no product is authored from website management (P5-14).
        expect(
            screen.queryByRole('button', { name: /product/i }),
        ).not.toBeInTheDocument();
    });

    it('holds the social links the storefront shows', () => {
        section = 'social';

        render(
            <WebsiteSettings
                website={website({
                    social_links: { facebook: 'https://facebook.com/nasrin' },
                })}
                themes={themes}
                social_networks={['facebook', 'whatsapp']}
                image_limits={limits}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        expect(
            document.querySelector('textarea[name="privacy_policy"]'),
        ).toBeNull();
        expect(
            screen.getByText('https://facebook.com/nasrin'),
        ).toBeInTheDocument();
        openCards();
        expect(
            screen.getByDisplayValue('https://facebook.com/nasrin'),
        ).toBeInTheDocument();
        expect(
            document.querySelector('input[name="social_links[whatsapp]"]'),
        ).not.toBeNull();
    });
    it("lists the slider's pictures in order, to move, hide, change or remove, and adds one more", () => {
        section = 'home';

        const slide = (id: string, extra: Record<string, unknown> = {}) => ({
            id,
            image_url: `https://cdn.example/${id}.jpg`,
            title: null,
            link_url: null,
            is_active: true,
            ...extra,
        });

        render(
            <WebsiteSettings
                website={website({
                    slides: [
                        slide('01SA', {
                            title: 'Eid sale',
                            link_url: '/category/eid',
                        }),
                        slide('01SB', { is_active: false }),
                        slide('01SC'),
                    ],
                })}
                themes={themes}
                image_limits={limits}
                slide_limit={10}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        const list = screen.getByRole('list', { name: 'website.slides.list' });
        const items = list.querySelectorAll(':scope > li');
        expect(items).toHaveLength(3);
        expect(items[0].textContent).toContain('Eid sale');
        expect(items[0].textContent).toContain('/category/eid');
        expect(items[1].textContent).toContain('website.slides.hidden');

        const ups = screen.getAllByRole('button', {
            name: 'website.slides.move_up',
        });
        const downs = screen.getAllByRole('button', {
            name: 'website.slides.move_down',
        });
        expect(ups[0]).toBeDisabled();
        expect(ups[1]).toBeEnabled();
        expect(downs[2]).toBeDisabled();

        // Moving the second slide up posts every slide, in the new order.
        const order = Array.from(
            ups[1]
                .closest('form')!
                .querySelectorAll<HTMLInputElement>('input[name="slides[]"]'),
        ).map((input) => input.value);
        expect(order).toEqual(['01SB', '01SA', '01SC']);

        // A hidden slide offers to be shown again.
        expect(
            screen
                .getByRole('button', { name: 'website.slides.show' })
                .closest('form')!
                .querySelector<HTMLInputElement>('input[name="is_active"]')!
                .value,
        ).toBe('1');
        expect(
            screen.getAllByRole('button', { name: 'website.slides.hide' }),
        ).toHaveLength(2);

        expect(
            screen.getByText('website.slides.add_title'),
        ).toBeInTheDocument();
        expect(
            document.querySelector(
                'input[id="slide-new-image"][name="image"][required]',
            ),
        ).not.toBeNull();
        // One picture a slide: the storefront scales it to a phone.
        expect(
            document.querySelector(
                'input[id="slide-new-mobile"][name="mobile_image"]',
            ),
        ).toBeNull();
    });

    it('says the slider is full instead of offering another', () => {
        section = 'home';

        render(
            <WebsiteSettings
                website={website({
                    slides: [
                        {
                            id: '01SA',
                            image_url: 'https://cdn.example/a.jpg',
                            title: null,
                            link_url: null,
                            is_active: true,
                        },
                    ],
                })}
                themes={themes}
                image_limits={limits}
                slide_limit={1}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        expect(screen.getByText('website.slides.full')).toBeInTheDocument();
        expect(
            document.querySelector('input[id="slide-new-image"]'),
        ).toBeNull();
    });

    it('lets the shop switch online payment off, and says when Banij cannot take it anyway', () => {
        section = 'checkout';

        render(
            <WebsiteSettings
                website={website()}
                themes={themes}
                image_limits={limits}
                online_payment={{ enabled: true, available: false }}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        expect(
            document.querySelector('[data-test="online-payment-unavailable"]'),
        ).not.toBeNull();
        openCards();

        const box = document.querySelector<HTMLInputElement>(
            'input[type="checkbox"][name="enabled"]',
        );
        expect(
            screen.getByText('payment_hub.website.title'),
        ).toBeInTheDocument();
        expect(box?.checked).toBe(true);
        expect(box?.closest('form')?.getAttribute('action')).toContain(
            '/settings/online-payment',
        );
    });
});
