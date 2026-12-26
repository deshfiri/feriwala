// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const sent = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        usePage: () => ({ props: { translations: {} } }),
        router: { on: vi.fn(() => () => {}), delete: vi.fn() },
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = React.useState(initial);
            const latest = React.useRef(data);
            latest.current = data;

            return {
                data,
                setData: (
                    key: keyof T | ((current: T) => T),
                    value?: unknown,
                ) =>
                    setState((current) =>
                        typeof key === 'function'
                            ? key(current)
                            : { ...current, [key]: value },
                    ),
                errors: {},
                processing: false,
                isDirty: false,
                post: (url: string) => sent('post', url, latest.current),
                put: (url: string) => sent('put', url, latest.current),
            };
        },
    };
});

const { default: ProfitProtectionPanel } =
    await import('./profit-protection-panel');
type Props = Parameters<typeof ProfitProtectionPanel>[0];

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const categories = [
    { value: 'cat-kitchen', label: 'Kitchen', note: null },
    { value: 'cat-lights', label: 'Lights', note: null },
];

function rule(
    i: number,
    overrides: Partial<Props['protection']['overrides'][number]> = {},
): Props['protection']['overrides'][number] {
    return {
        id: `rule-${i}`,
        target: 'product',
        target_id: `prod-${i}`,
        label: `Product ${String(i).padStart(2, '0')}`,
        sku: `SKU-${i}`,
        image: null,
        minimum_profit: money('50.00'),
        minimum_profit_percent: null,
        operational_cost: null,
        coupons_allowed: true,
        ...overrides,
    };
}

function panel(protection: Partial<Props['protection']> = {}) {
    const { container } = render(
        <ProfitProtectionPanel
            protection={{
                configured: true,
                general: {
                    minimum_profit: money('20.00'),
                    minimum_profit_percent: '5',
                    operational_cost: money('15.00'),
                    coupons_allowed: true,
                },
                overrides: [],
                ...protection,
            }}
            categories={categories}
            canEdit
        />,
    );

    return container;
}

const marked = (scope: ParentNode, name: string) =>
    scope.querySelector<HTMLElement>(`[data-test="${name}"]`);

describe('profit protection', () => {
    it('says what is not set yet, and Set it now opens the rule for all products', () => {
        const container = panel({ configured: false, general: null });

        const general = marked(container, 'profit-general')!;
        expect(
            within(general).getAllByText('billing.profit_rules.not_set_value'),
        ).toHaveLength(4);

        fireEvent.click(marked(container, 'profit-set-now')!);

        const drawer = screen.getByRole('dialog');
        expect(
            within(drawer).getByText('billing.profit_rules.general'),
        ).toBeInTheDocument();
        expect(
            within(drawer).queryByText('billing.profit_rules.section.covers'),
        ).toBeNull();
    });

    it('lists many own rules ten at a time, and finds one by name or BPC', () => {
        const container = panel({
            overrides: Array.from({ length: 14 }, (_, i) => rule(i + 1)),
        });

        expect(
            container.querySelectorAll('[data-test="profit-override"]'),
        ).toHaveLength(10);

        fireEvent.change(marked(container, 'profit-search')!, {
            target: { value: 'SKU-12' },
        });

        const rows = container.querySelectorAll(
            '[data-test="profit-override"]',
        );
        expect(rows).toHaveLength(1);
        expect(rows[0]).toHaveTextContent('Product 12');
    });

    it('filters to categories or products', () => {
        const container = panel({
            overrides: [
                ...Array.from({ length: 5 }, (_, i) => rule(i + 1)),
                rule(9, {
                    target: 'category',
                    target_id: 'cat-kitchen',
                    label: 'Kitchen',
                    sku: null,
                    coupons_allowed: false,
                }),
            ],
        });

        fireEvent.change(marked(container, 'profit-filter')!, {
            target: { value: 'category' },
        });

        const rows = container.querySelectorAll(
            '[data-test="profit-override"]',
        );
        expect(rows).toHaveLength(1);
        expect(rows[0]).toHaveTextContent('Kitchen');
        expect(rows[0]).toHaveTextContent('billing.profit_rules.no_coupons');
    });

    it('adds a category’s own rule: one picked in the panel, sent with its figures', () => {
        const container = panel();

        fireEvent.click(marked(container, 'profit-add')!);
        const drawer = screen.getByRole('dialog');

        fireEvent.click(
            within(drawer).getByRole('button', {
                name: 'billing.profit_rules.choose.category',
            }),
        );
        const picker = screen.getAllByRole('dialog').at(-1)!;
        fireEvent.click(
            within(picker).getByRole('button', { name: 'Kitchen' }),
        );

        // Picking one closes the panel and shows it as the rule's.
        expect(screen.getAllByRole('dialog')).toHaveLength(1);
        expect(marked(drawer, 'coupon-picked')).toHaveTextContent('Kitchen');

        fireEvent.click(
            within(drawer).getByRole('button', {
                name: 'billing.profit_rules.save',
            }),
        );
        expect(sent).toHaveBeenLastCalledWith(
            'post',
            expect.stringContaining('profit-rules'),
            expect.objectContaining({
                target: 'category',
                id: 'cat-kitchen',
                coupons_allowed: true,
            }),
        );
    });

    it('hides the figures when coupons are off, and opens an existing rule on what it covers', () => {
        const container = panel({ overrides: [rule(1)] });

        fireEvent.click(
            container.querySelectorAll<HTMLElement>(
                '[data-test="profit-override-edit"]',
            )[0],
        );
        const drawer = screen.getByRole('dialog');

        expect(drawer).toHaveTextContent('Product 01');
        expect(drawer).toHaveTextContent('SKU-1');
        expect(
            within(drawer).queryByRole('button', {
                name: 'billing.profit_rules.choose.product',
            }),
        ).toBeNull();
        expect(
            within(drawer).getByText('billing.profit_rules.section.figures'),
        ).toBeInTheDocument();

        fireEvent.click(
            within(marked(drawer, 'profit-coupons-allowed')!).getByRole(
                'switch',
            ),
        );

        expect(
            within(drawer).queryByText('billing.profit_rules.section.figures'),
        ).toBeNull();
    });
});
