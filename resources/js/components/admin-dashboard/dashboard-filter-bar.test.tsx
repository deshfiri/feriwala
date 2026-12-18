// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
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

describe('the dashboard filters', () => {
    const filters: DashboardFilterState = {
        period: 'last_7_days',
        from: '2026-12-09',
        to: '2026-12-15',
        previous_from: '2026-12-02',
        previous_to: '2026-12-08',
        partner: { value: 'P1', label: 'Karim' },
        website: null,
        granularity: 'day',
    };
    // The period is chosen from a dropdown, as on Learning analytics.
    const choose = (key: string) =>
        fireEvent.change(
            screen.getByLabelText('dashboard.admin.filters.period'),
            { target: { value: key } },
        );

    it('changes the period in one choice and keeps the partner chosen', () => {
        render(
            <DashboardFilterBar
                filters={filters}
                partners={[{ value: 'P1', label: 'Karim' }]}
                websites={[]}
                url="/admin/dashboard"
            />,
        );

        choose('this_month');

        expect(get).toHaveBeenCalledWith(
            '/admin/dashboard',
            { period: 'this_month', partner: 'P1' },
            expect.anything(),
        );
    });

    it('never names the business on a partner’s own dashboard', () => {
        render(
            <DashboardFilterBar
                filters={filters}
                partners={[]}
                websites={[]}
                url="/dashboard"
            />,
        );

        choose('today');

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'today' },
            expect.anything(),
        );
    });

    it('offers a partner all their websites, not "this partner\u2019s"', () => {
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

    it('asks for both dates before a custom period, and sends them', () => {
        render(
            <DashboardFilterBar
                filters={filters}
                partners={[]}
                websites={[]}
                url="/dashboard"
            />,
        );

        choose('custom');
        expect(get).not.toHaveBeenCalled();

        fireEvent.change(
            screen.getByLabelText('dashboard.admin.filters.from'),
            { target: { value: '2026-12-01' } },
        );
        fireEvent.submit(
            screen
                .getByRole('button', { name: 'dashboard.admin.filters.apply' })
                .closest('form')!,
        );

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            expect.objectContaining({
                period: 'custom',
                from: '2026-12-01',
                to: '2026-12-15',
            }),
            expect.anything(),
        );
    });

    it('goes back to the overall view of its own dashboard', () => {
        render(
            <DashboardFilterBar
                filters={filters}
                partners={[]}
                websites={[]}
                url="/dashboard"
            />,
        );

        fireEvent.click(
            screen.getByRole('button', {
                name: 'dashboard.admin.filters.reset',
            }),
        );

        expect(get).toHaveBeenCalledWith('/dashboard', {}, expect.anything());
    });

    describe('a custom range', () => {
        const period = () =>
            screen.getByLabelText<HTMLSelectElement>(
                'dashboard.admin.filters.period',
            );
        const button = (name: string) => screen.queryByRole('button', { name });
        const inForce: DashboardFilterState = {
            ...filters,
            period: 'custom',
            from: '2026-12-09',
            to: '2026-12-30',
        };

        it('closes on Cancel and leaves the period as it was', () => {
            render(
                <DashboardFilterBar
                    filters={filters}
                    partners={[]}
                    websites={[]}
                    url="/dashboard"
                />,
            );

            choose('custom');
            fireEvent.click(button('common.actions.cancel')!);

            expect(
                screen.queryByLabelText('dashboard.admin.filters.from'),
            ).toBeNull();
            expect(period().value).toBe('last_7_days');
            expect(get).not.toHaveBeenCalled();
        });

        it('in force, opens its dates with Change dates and closes them on Cancel', () => {
            render(
                <DashboardFilterBar
                    filters={inForce}
                    partners={[]}
                    websites={[]}
                    url="/dashboard"
                />,
            );

            // Applied already: the dates are said, not asked for again.
            expect(
                screen.queryByLabelText('dashboard.admin.filters.from'),
            ).toBeNull();

            fireEvent.click(button('dashboard.admin.filters.change_dates')!);
            expect(
                screen.getByLabelText<HTMLInputElement>(
                    'dashboard.admin.filters.from',
                ).value,
            ).toBe('2026-12-09');

            fireEvent.change(
                screen.getByLabelText('dashboard.admin.filters.from'),
                { target: { value: '2026-12-01' } },
            );
            fireEvent.click(button('common.actions.cancel')!);

            expect(
                screen.queryByLabelText('dashboard.admin.filters.from'),
            ).toBeNull();
            expect(period().value).toBe('custom');
            expect(get).not.toHaveBeenCalled();

            // Opened again, it holds the dates in force, not the ones dropped.
            fireEvent.click(button('dashboard.admin.filters.change_dates')!);
            expect(
                screen.getByLabelText<HTMLInputElement>(
                    'dashboard.admin.filters.from',
                ).value,
            ).toBe('2026-12-09');
        });

        it('closes once applied', () => {
            render(
                <DashboardFilterBar
                    filters={filters}
                    partners={[]}
                    websites={[]}
                    url="/dashboard"
                />,
            );

            choose('custom');
            fireEvent.change(
                screen.getByLabelText('dashboard.admin.filters.from'),
                { target: { value: '2026-12-01' } },
            );
            fireEvent.click(button('dashboard.admin.filters.apply')!);

            expect(get).toHaveBeenCalledTimes(1);
            expect(
                screen.queryByLabelText('dashboard.admin.filters.from'),
            ).toBeNull();
        });
    });
});
