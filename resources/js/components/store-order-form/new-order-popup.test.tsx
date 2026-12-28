// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { NewOrderFormData } from './new-order-form';

const page = vi.hoisted(() => ({ restrictions: [] as unknown[] }));
const sent = vi.hoisted(() => ({
    post: vi.fn(),
    processing: false,
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));
vi.mock('@/hooks/use-working-account', () => ({
    useWorkingAccount: () => ({ restrictions: page.restrictions }),
}));
vi.mock('@inertiajs/react', async () => {
    const actual =
        await vi.importActual<typeof import('@inertiajs/react')>(
            '@inertiajs/react',
        );

    return {
        ...actual,
        usePage: () => ({ props: {}, url: '/orders' }),
        useForm: (start: Record<string, string>) => {
            const form = actual.useForm(start);

            return { ...form, post: sent.post, processing: sent.processing };
        },
    };
});

const { NewOrderLink, NewOrderPopup } = await import('./new-order-popup');

// The popup fetches the form's code as it opens; here it is read beforehand.
await import('./new-order-form');

const data: NewOrderFormData = {
    storefronts: [
        {
            value: '01SHOP',
            label: 'My Shop',
            payment_methods: ['cod', 'online'],
            cod_maximum: null,
        },
    ],
    payment_windows: [{ minutes: 60, label: '1 hour' }],
    default_payment_window: 60,
    dialling_codes: [
        {
            value: 'BD',
            label: 'Bangladesh (+880)',
            name: 'Bangladesh',
            code: '880',
        },
    ],
    prefill: null,
    urls: {
        products: '/store-orders/products',
        quote: '/store-orders/quote',
        store: '/store-orders',
        customers: '/store-orders/customers',
        back: '/store-orders',
    },
};

let answer: () => Response;

const orderPage = () => (
    <NewOrderPopup>
        <NewOrderLink href="/store-orders/create?repeat=01OLD">
            New order
        </NewOrderLink>
    </NewOrderPopup>
);

const open = async () => {
    fireEvent.click(screen.getByRole('link', { name: 'New order' }));
    await screen.findByLabelText('store_orders.create.customer_name');
};
const closeIt = () =>
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
const typeName = () =>
    fireEvent.change(
        screen.getByLabelText('store_orders.create.customer_name'),
        { target: { value: 'Karim' } },
    );

describe('New order popup', () => {
    beforeEach(() => {
        page.restrictions = [];
        sent.processing = false;
        sent.post.mockReset();
        answer = () => Response.json(data);
        vi.stubGlobal('matchMedia', () => ({
            matches: true,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        }));
        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string) =>
                url.startsWith('/store-orders/create')
                    ? answer()
                    : Response.json({ data: [] }),
            ),
        );
    });
    afterEach(() => {
        cleanup();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('opens the form over the page, from what its link starts it on', async () => {
        render(orderPage());
        expect(fetch).not.toHaveBeenCalled();

        await open();

        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(vi.mocked(fetch).mock.calls[0]).toEqual([
            '/store-orders/create?repeat=01OLD',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        ]);
    });

    it('stands in its own outline until the form is there', async () => {
        let send = () => {};
        vi.stubGlobal(
            'fetch',
            vi.fn(
                () =>
                    new Promise((resolve) => {
                        send = () => resolve(answer());
                    }),
            ),
        );
        render(orderPage());
        fireEvent.click(screen.getByRole('link', { name: 'New order' }));

        const dialog = await screen.findByRole('dialog');
        expect(dialog.querySelector('[data-skeleton]')).not.toBeNull();
        expect(
            screen.queryByLabelText('store_orders.create.customer_name'),
        ).toBeNull();

        await act(async () => send());
        await waitFor(() =>
            expect(dialog.querySelector('form')).toBeInTheDocument(),
        );
        // Whole under the outline, which then comes off it.
        await waitFor(() =>
            expect(dialog.querySelector('[data-skeleton]')).toBeNull(),
        );
    });

    it('leaves a click for a new tab, and one with no popup around it, to the browser', () => {
        render(orderPage());
        const link = screen.getByRole('link', { name: 'New order' });
        expect(fireEvent.click(link, { ctrlKey: true })).toBe(true);
        expect(fireEvent.click(link, { metaKey: true })).toBe(true);
        expect(screen.queryByRole('dialog')).toBeNull();

        cleanup();
        render(<NewOrderLink href="/store-orders/create">Alone</NewOrderLink>);
        expect(fireEvent.click(screen.getByRole('link'))).toBe(true);
    });

    it('closes at once untouched, and asks first when something was entered', async () => {
        const agree = vi.spyOn(window, 'confirm').mockReturnValue(false);
        render(orderPage());
        await open();
        closeIt();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(agree).not.toHaveBeenCalled();

        await open();
        typeName();
        closeIt();
        await waitFor(() => expect(agree).toHaveBeenCalledOnce());
        expect(screen.getByRole('dialog')).toBeInTheDocument();

        agree.mockReturnValue(true);
        closeIt();
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        // Opened again, it is a fresh form.
        await open();
        expect(
            screen.getByLabelText('store_orders.create.customer_name'),
        ).toHaveValue('');
    });

    it('closes the open list on Escape, not the window under it', async () => {
        render(orderPage());
        await open();
        const search = document.querySelector<HTMLInputElement>(
            '[data-test="customer-lookup"]',
        )!;
        act(() => search.focus());
        expect(search).toHaveAttribute('aria-expanded', 'true');

        fireEvent.keyDown(search, { key: 'Escape' });
        expect(screen.getByRole('dialog')).toBeInTheDocument();
        expect(search).toHaveAttribute('aria-expanded', 'false');

        fireEvent.keyDown(search, { key: 'Escape' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('does not close while the order is being placed, and closes once it is', async () => {
        const view = render(orderPage());
        await open();
        fireEvent.submit(document.querySelector('form')!);
        const [url, options] = sent.post.mock.calls[0];
        expect(url).toBe('/store-orders');

        sent.processing = true;
        view.rerender(orderPage());
        typeName();
        closeIt();
        expect(screen.getByRole('dialog')).toBeInTheDocument();

        act(() => void options.onSuccess());
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('says so when it could not be fetched, and tries again', async () => {
        answer = () => new Response('', { status: 500 });
        render(orderPage());
        fireEvent.click(screen.getByRole('link', { name: 'New order' }));
        const retry = await screen.findByRole('button', {
            name: 'common.actions.retry',
        });

        answer = () => Response.json(data);
        fireEvent.click(retry);
        await screen.findByLabelText('store_orders.create.customer_name');
    });

    it('holds only the locked state while staff have it restricted', () => {
        page.restrictions = [
            { feature: 'manual_order_creation', ends_at: null },
        ];
        render(orderPage());
        fireEvent.click(screen.getByRole('link', { name: 'New order' }));

        expect(
            document.querySelector('[data-test="restricted-state"]'),
        ).not.toBeNull();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('opens where the browser has no crypto.randomUUID: an older Safari, or no https', async () => {
        vi.stubGlobal('crypto', {
            getRandomValues: (bytes: Uint8Array) => bytes.fill(7),
        });
        render(orderPage());
        await open();

        expect(screen.getByRole('dialog')).toBeInTheDocument();
    });
});
