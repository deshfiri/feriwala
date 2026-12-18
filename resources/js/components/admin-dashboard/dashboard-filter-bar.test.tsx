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
    const period = (key: string) =>
        screen.getByRole('radio', {
            name: `dashboard.admin.filters.presets.${key}`,
        });

    it('changes the period in one press and keeps the partner chosen', () => {
        render(
            <DashboardFilterBar
                filters={filters}
                partners={[{ value: 'P1', label: 'Karim' }]}
                websites={[]}
                url="/admin/dashboard"
            />,
        );

        fireEvent.click(period('this_month'));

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

        fireEvent.click(period('today'));

        expect(get).toHaveBeenCalledWith(
            '/dashboard',
            { period: 'today' },
            expect.anything(),
        );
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

        fireEvent.click(period('custom'));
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
});
