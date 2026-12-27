// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import {
    afterAll,
    afterEach,
    beforeAll,
    describe,
    expect,
    it,
    vi,
} from 'vitest';
import type { DashboardFilterState } from '@/types/admin-dashboard';

const { get } = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    router: { get },
    usePage: () => ({
        props: { translations: {}, locale: { current: 'en' } },
    }),
}));

const { default: DashboardFilterBar } = await import('./dashboard-filter-bar');

afterEach(() => {
    cleanup();
    get.mockClear();
});

/** As the server sends it, on 15 December 2026. */
const filters: DashboardFilterState = {
    period: 'last_7_days',
    from: '2026-12-09',
    to: '2026-12-15',
    previous_from: '2026-12-02',
    previous_to: '2026-12-08',
    partner: { value: 'P1', label: 'Karim' },
    website: null,
    granularity: 'day',
    today: '2026-12-15',
    ranges: {
        today: { from: '2026-12-15', to: '2026-12-15' },
        yesterday: { from: '2026-12-14', to: '2026-12-14' },
        last_7_days: { from: '2026-12-09', to: '2026-12-15' },
        last_30_days: { from: '2026-11-16', to: '2026-12-15' },
        last_90_days: { from: '2026-09-17', to: '2026-12-15' },
        last_365_days: { from: '2025-12-16', to: '2026-12-15' },
        this_month: { from: '2026-12-01', to: '2026-12-15' },
        last_month: { from: '2026-11-01', to: '2026-11-30' },
        this_year: { from: '2026-01-01', to: '2026-12-15' },
        all_time: { from: null, to: '2026-12-15' },
    },
};

const bar = (partners = false, url = '/dashboard') =>
    render(
        <DashboardFilterBar
            filters={filters}
            partners={partners ? [{ value: 'P1', label: 'Karim' }] : []}
            websites={[]}
            url={url}
        />,
    );

const panel = () => document.querySelector('[data-test="period-panel"]');
const open = () =>
    fireEvent.click(document.querySelector('[data-test="period-trigger"]')!);
const preset = (key: string) =>
    fireEvent.click(document.querySelector(`[data-period="${key}"]`)!);
const day = (value: string) =>
    document.querySelector<HTMLButtonElement>(`[data-day="${value}"]`)!;
const press = (name: string) =>
    fireEvent.click(screen.getByRole('button', { name }));

describe('the dashboard filters', () => {
    it('applies a quick period from the picker and keeps the partner chosen', () => {
        bar(true, '/admin/dashboard');

        open();
        preset('this_month');
        expect(get).not.toHaveBeenCalled();
        press('dashboard.admin.filters.apply');

        expect(get).toHaveBeenCalledWith(
            '/admin/dashboard',
            { period: 'this_month', partner: 'P1' },
            expect.anything(),
        );
        expect(panel()).toBeNull();
    });

    it('never names the business on a partner’s own dashboard', () => {
        bar();

        open();
        preset('today');
        press('dashboard.admin.filters.apply');

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'today' },
            expect.anything(),
        );
    });

    it('shows a quick period’s days as the server gave them', () => {
        bar();

        open();
        preset('last_month');

        expect(
            document.querySelector('[data-test="period-range"]')!.textContent,
        ).toContain('Nov 30, 2026');
        expect(day('2026-11-01').getAttribute('aria-pressed')).toBe('true');
        expect(day('2026-11-30').getAttribute('aria-pressed')).toBe('true');
    });

    it('brings a panel opened low on the screen into view, down to Apply', () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;
        bar();

        open();

        expect(scrollIntoView.mock.contexts).toEqual([panel()]);
        expect(scrollIntoView).toHaveBeenCalledWith(
            expect.objectContaining({ block: 'nearest' }),
        );
    });

    it('picks a custom range from two days, in either order', () => {
        bar();

        open();
        fireEvent.click(day('2026-12-12'));
        // The second day is still to come: nothing to apply yet.
        expect(
            screen.getByRole('button', {
                name: 'dashboard.admin.filters.apply',
            }),
        ).toBeDisabled();
        fireEvent.click(day('2026-12-03'));
        press('dashboard.admin.filters.apply');

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'custom', from: '2026-12-03', to: '2026-12-12' },
            expect.anything(),
        );
    });

    it('offers no day after today', () => {
        bar();

        open();

        expect(day('2026-12-15')).not.toBeDisabled();
        expect(day('2026-12-16')).toBeDisabled();
        expect(
            screen.getByRole('button', {
                name: 'dashboard.admin.filters.next_month',
            }),
        ).toBeDisabled();
    });

    it('closes on Cancel, and on Escape, with nothing changed', () => {
        bar();

        open();
        preset('last_90_days');
        press('common.actions.cancel');

        expect(panel()).toBeNull();
        expect(get).not.toHaveBeenCalled();

        // Opened again, it shows the period in force, not the one dropped.
        open();
        expect(
            document
                .querySelector('[data-period="last_7_days"]')!
                .getAttribute('aria-pressed'),
        ).toBe('true');

        fireEvent.keyDown(document, { key: 'Escape' });
        expect(panel()).toBeNull();
        expect(get).not.toHaveBeenCalled();
    });

    it('fetches the same figures again on Refresh', () => {
        bar();

        press('dashboard.admin.filters.refresh');

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'last_7_days' },
            expect.anything(),
        );
    });

    it('offers a partner all their websites, not "this partner’s"', () => {
        render(
            <DashboardFilterBar
                filters={filters}
                partners={[]}
                websites={[{ value: 'W1', label: 'Karim Shop' }]}
                url="/dashboard"
            />,
        );

        expect(
            screen.getByPlaceholderText('dashboard.admin.filters.all_websites'),
        ).toBeTruthy();
    });

    it('clears a chosen website with its ×, and has no Reset beside it', () => {
        render(
            <DashboardFilterBar
                filters={{
                    ...filters,
                    partner: null,
                    website: { value: 'W1', label: 'Karim Shop' },
                }}
                partners={[]}
                websites={[{ value: 'W1', label: 'Karim Shop' }]}
                url="/dashboard"
            />,
        );

        expect(
            screen.queryByRole('button', {
                name: 'dashboard.admin.filters.reset',
            }),
        ).toBeNull();

        press('dashboard.admin.filters.clear_website');

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'last_7_days' },
            expect.anything(),
        );
    });
});

describe('the period on a phone', () => {
    const computer = window.matchMedia;

    beforeAll(() => {
        window.matchMedia = vi.fn().mockReturnValue({
            matches: true,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
        }) as unknown as typeof window.matchMedia;
    });
    afterAll(() => {
        window.matchMedia = computer;
    });

    it('opens over the page, out of the row its button is in', () => {
        const { container } = bar();

        open();

        const dialog = screen.getByRole('dialog', {
            name: 'dashboard.admin.filters.choose_period',
        });
        expect(dialog).toBe(panel());
        expect(container).not.toContainElement(dialog);

        preset('this_month');
        press('dashboard.admin.filters.apply');

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'this_month' },
            expect.anything(),
        );
        expect(panel()).toBeNull();
    });

    it('closes on Escape with nothing changed', () => {
        bar();

        open();
        preset('today');
        fireEvent.keyDown(document, { key: 'Escape' });

        expect(panel()).toBeNull();
        expect(get).not.toHaveBeenCalled();
    });
});
