// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const translations = {
    store_updates: {
        to_version: 'To :version',
        asked: 'Asked :when',
        heard: 'Heard :when',
        never_heard: 'Not heard from yet',
        partner: {
            title: 'Storefront version',
            description: 'The version your store runs.',
            up_to_date: 'Up to date',
            not_connected: 'Not connected yet.',
            no_updater: 'Needs one update by hand.',
            runs: 'Runs',
            seen: 'Seen :when',
            available: 'Version :version is available',
            update_now: 'Update now',
            confirm_title: 'Update your store?',
            confirm_update: 'Your store moves to :version.',
            whats_new: "What's new",
            updating: 'Updating to :version',
            going_back: 'Going back to :version',
            last_update: 'Last update',
            auto_title: 'Update automatically',
            auto_hint: 'New versions go in by themselves.',
            confirm_auto_off: 'New versions will wait for you.',
        },
    },
};

const router = vi.hoisted(() => ({
    post: vi.fn(),
    put: vi.fn(),
    reload: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router,
    usePage: () => ({ props: { translations, locale: { current: 'en' } } }),
}));

const { default: StoreVersionCard } = await import('./store-version-card');

type Store = Parameters<typeof StoreVersionCard>[0]['store'];

const store = (overrides: Partial<Store> = {}): Store => ({
    connected: true,
    version: '1.1.0',
    seen_at: new Date().toISOString(),
    newest: { version: '1.2.0', notes: 'Better cards', released_at: null },
    update_available: true,
    auto_update: true,
    update: null,
    can_update: true,
    ...overrides,
});

const update = {
    id: 1,
    status: 'asked',
    status_label: 'Asked',
    tone: 'info' as const,
    is_open: true,
    going_back: false,
    version: '1.2.0',
    from_version: '1.1.0',
    kind: 'partner' as const,
    kind_label: 'Partner',
    reason: null,
    detail: null,
    attempt: 1,
    asks: 1,
    started_at: null,
    asked_at: new Date().toISOString(),
    heard_at: null,
    finished_at: null,
};

beforeEach(() => {
    vi.spyOn(window, 'confirm').mockReturnValue(true);
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    router.post.mockReset();
    router.put.mockReset();
    router.reload.mockReset();
});

describe('the store version card', () => {
    it('offers the released version with what changed, and updates when confirmed', async () => {
        render(<StoreVersionCard website="w1" store={store()} canManage />);

        expect(
            screen.getByText('Version 1.2.0 is available'),
        ).toBeInTheDocument();
        expect(screen.getByText('Better cards')).toBeInTheDocument();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Update now' }));
        });

        expect(router.post).toHaveBeenCalledWith(
            expect.stringContaining('/websites/w1/store-update'),
            {},
            expect.any(Object),
        );
    });

    it('shows no buttons to somebody who may not manage the store', () => {
        render(
            <StoreVersionCard website="w1" store={store()} canManage={false} />,
        );

        expect(
            screen.queryByRole('button', { name: 'Update now' }),
        ).not.toBeInTheDocument();
        expect(screen.queryByRole('switch')).not.toBeInTheDocument();
    });

    it('says when the store is up to date', () => {
        render(
            <StoreVersionCard
                website="w1"
                store={store({ version: '1.2.0', update_available: false })}
                canManage
            />,
        );

        expect(screen.getByText('Up to date')).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Update now' }),
        ).not.toBeInTheDocument();
    });

    it('asks before turning automatic updates off', async () => {
        render(<StoreVersionCard website="w1" store={store()} canManage />);

        await act(async () => {
            fireEvent.click(screen.getByRole('switch'));
        });

        expect(window.confirm).toHaveBeenCalled();
        expect(router.put).toHaveBeenCalledWith(
            expect.stringContaining('/websites/w1/store-update/auto'),
            { enabled: false },
            expect.any(Object),
        );
    });

    it('follows an update under way', () => {
        vi.useFakeTimers();
        render(
            <StoreVersionCard
                website="w1"
                store={store({ update, can_update: false })}
                canManage
            />,
        );

        expect(screen.getByText('Updating to 1.2.0')).toBeInTheDocument();
        vi.advanceTimersByTime(5_000);
        expect(router.reload).toHaveBeenCalledWith({
            only: ['store_version'],
        });
    });

    it('says what to do for a store without the updater', () => {
        render(
            <StoreVersionCard
                website="w1"
                store={store({ version: null, update_available: false })}
                canManage
            />,
        );

        expect(
            screen.getByText('Needs one update by hand.'),
        ).toBeInTheDocument();
    });
});
