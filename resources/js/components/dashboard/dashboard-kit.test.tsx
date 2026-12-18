// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { DashboardFilterState, Measure } from '@/types/business-dashboard';

const { get, reload } = vi.hoisted(() => ({ get: vi.fn(), reload: vi.fn() }));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { get, reload },
        usePage: () => ({
            props: { translations: {}, locale: { current: 'en' } },
        }),
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children: ReactNode;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children,
            ),
    };
});

const { Change, Figure } = await import('./figure');
const { default: LoadError } = await import('./load-error');
const { default: PerformanceCard } = await import('./performance-card');
const { default: Queues } = await import('./queues');
const { default: Segments } = await import('./segments');
const { default: DashboardToolbar } = await import('./toolbar');
const { TooltipProvider } = await import('@/components/ui/tooltip');

afterEach(() => {
    cleanup();
    get.mockClear();
    reload.mockClear();
});

const measure = (key: string, formatted: string): Measure => ({
    key,
    label: key,
    hint: `${key} hint`,
    metric: {
        kind: 'money',
        formatted,
        available: true,
        previous: '৳10.00',
        change: { percent: '12.5', direction: 'up' },
    },
    series: [
        {
            key,
            label: key,
            tone: 1,
            points: [{ label: '1 Dec', value: 10, formatted }],
        },
    ],
    ticks: [],
    empty: false,
});

describe('a figure', () => {
    it('keeps every digit the server wrote, its paisa only quieter', () => {
        const { container } = render(<Figure value="৳1,234,567.80" />);

        expect(container).toHaveTextContent('৳1,234,567.80');
        expect(container.querySelector('span span')).toHaveTextContent('.80');
    });

    it('leaves a count, and a loss, as they are', () => {
        const { container } = render(
            <>
                <Figure value="1,342" />
                <Figure value="৳-120.00" />
            </>,
        );

        expect(container).toHaveTextContent('1,342৳-120.00');
    });

    it('says which way it moved in words, not by colour alone', () => {
        render(<Change change={{ percent: '4.0', direction: 'down' }} />);

        expect(
            screen.getByText('dashboard.kit.change.down'),
        ).toBeInTheDocument();
    });
});

describe('the performance card', () => {
    const performance = {
        granularity: 'day' as const,
        measures: [measure('sales', '৳500.00'), measure('profit', '৳90.00')],
    };

    it('opens on the first figure and draws whichever is chosen', () => {
        render(<PerformanceCard performance={performance} />);

        const [sales, profit] = screen.getAllByRole('tab');

        expect(sales).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tabpanel')).toHaveTextContent('sales hint');

        fireEvent.click(profit);

        expect(profit).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tabpanel')).toHaveTextContent('profit hint');
    });

    it('moves between the figures with the arrow keys, and round the ends', () => {
        render(<PerformanceCard performance={performance} />);

        const [sales, profit] = screen.getAllByRole('tab');

        fireEvent.keyDown(sales, { key: 'ArrowLeft' });
        expect(profit).toHaveFocus();
        expect(profit).toHaveAttribute('aria-selected', 'true');

        fireEvent.keyDown(profit, { key: 'ArrowRight' });
        expect(sales).toHaveFocus();
    });

    it('is nothing at all for somebody with no figures to see', () => {
        const { container } = render(
            <PerformanceCard performance={{ ...performance, measures: [] }} />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});

describe('the queues', () => {
    const queues = [
        { key: 'kyc', label: 'KYC', value: 3, href: '/kyc' },
        { key: 'refunds', label: 'Refunds', value: 0, href: '/refunds' },
    ];

    it('shows only what is waiting, with the clear ones a press away', () => {
        render(<Queues title="Needs attention" queues={queues} clearable />);

        expect(screen.getByRole('link', { name: /KYC/ })).toHaveAttribute(
            'href',
            '/kyc',
        );
        expect(screen.queryByRole('link', { name: /Refunds/ })).toBeNull();

        fireEvent.click(screen.getByRole('button'));

        expect(
            screen.getByRole('link', { name: /Refunds/ }),
        ).toBeInTheDocument();
    });

    it('says so when nothing waits', () => {
        render(<Queues title="Needs attention" queues={[queues[1]]} />);

        expect(
            screen.getByText('dashboard.admin.queues.clear_help'),
        ).toBeInTheDocument();
    });
});

it('lists a part with nothing in it, and gives it no room in the bar', () => {
    const { container } = render(
        <TooltipProvider>
            <Segments
                segments={[
                    {
                        key: 'a',
                        label: 'Delivered',
                        tone: 'success',
                        value: 4,
                        formatted: '4',
                        share: '100.0',
                    },
                    {
                        key: 'b',
                        label: 'Returned',
                        tone: 'neutral',
                        value: 0,
                        formatted: '0',
                        share: '0.0',
                    },
                ]}
            />
        </TooltipProvider>,
    );

    expect(screen.getByText('Returned')).toBeInTheDocument();
    expect(container.querySelectorAll('[style*="flex-grow"]')).toHaveLength(1);
});

it('asks again for only the part that failed', () => {
    render(<LoadError only={['profit']} />);
    fireEvent.click(screen.getByRole('button'));

    expect(reload).toHaveBeenCalledWith(
        expect.objectContaining({ only: ['profit'] }),
    );
});

describe('the filters', () => {
    const filters: DashboardFilterState = {
        period: 'last_7_days',
        from: '2026-12-09',
        to: '2026-12-15',
        previous_from: '2026-12-02',
        previous_to: '2026-12-08',
        previous_until: null,
        partner: { value: 'P1', label: 'Karim' },
        website: null,
    };
    const period = (key: string) =>
        screen.getByRole('radio', {
            name: `dashboard.admin.filters.presets.${key}`,
        });

    it('changes the period in one press and keeps the partner chosen', () => {
        render(
            <DashboardToolbar
                filters={filters}
                partners={[{ value: 'P1', label: 'Karim' }]}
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

    it('asks for both dates before a custom period, and sends them', () => {
        render(<DashboardToolbar filters={filters} url="/dashboard" />);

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
        render(<DashboardToolbar filters={filters} url="/vendor/dashboard" />);

        fireEvent.click(
            screen.getByRole('button', {
                name: 'dashboard.admin.filters.reset',
            }),
        );

        expect(get).toHaveBeenCalledWith(
            '/vendor/dashboard',
            {},
            expect.anything(),
        );
    });
});
