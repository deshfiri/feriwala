// @vitest-environment jsdom

import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const post = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Form: ({ children }: { children: (s: unknown) => unknown }) =>
            createElement(
                'form',
                null,
                children({ processing: false, errors: {} }) as never,
            ),
        router: { delete: vi.fn(), post },
        usePage: () => ({ props: { translations: {} } }),
    };
});

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
        locale: 'en',
        direction: 'ltr',
        available: [],
    }),
}));

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => () => Promise.resolve(true),
}));

const { default: DeliverySettingsIndex } = await import('./index');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

type Props = Parameters<typeof DeliverySettingsIndex>[0];

const charges: NonNullable<Props['charges']> = {
    rates: [
        {
            key: 'inside_dhaka',
            rule: {
                id: '01A',
                amount: money('80.00'),
                is_free: false,
                since: '2026-11-01T10:00:00+06:00',
            },
            wholesale: { amount: money('65.00'), is_free: false },
            preview: {
                subtotal: money('1000.00'),
                delivery: money('80.00'),
                is_free: false,
                delivery_tax: null,
                total: money('1080.00'),
            },
        },
        { key: 'sub_dhaka', rule: null, wholesale: null, preview: null },
        {
            key: 'outside_dhaka',
            rule: {
                id: '01B',
                amount: money('0.00'),
                is_free: true,
                since: '2026-11-01T10:00:00+06:00',
            },
            wholesale: null,
            preview: null,
        },
    ],
    ready: false,
    weight: {
        included_kg: '1',
        default_item_kg: '0',
        per_kg: [
            { zone: 'inside_dhaka', amount: money('0.00'), is_set: false },
            { zone: 'sub_dhaka', amount: money('20.00'), is_set: true },
            { zone: 'outside_dhaka', amount: money('0.00'), is_set: false },
        ],
        wholesale: {
            included_kg: null,
            per_kg: [
                { zone: 'inside_dhaka', amount: null },
                { zone: 'sub_dhaka', amount: money('12.00') },
                { zone: 'outside_dhaka', amount: null },
            ],
        },
    },
};

const zones: NonNullable<Props['zones']> = {
    codes: ['inside_dhaka', 'sub_dhaka', 'outside_dhaka'],
    areas: { inside_dhaka: 2, sub_dhaka: 1, outside_dhaka: 40 },
    districts: [
        {
            id: 7,
            name: { en: 'Dhaka', bn: 'ঢাকা' },
            aliases: [],
            zone: 'inside_dhaka',
            areas: 3,
            apart: 1,
        },
        {
            id: 9,
            name: { en: 'Bogura', bn: 'বগুড়া' },
            aliases: ['Bogra'],
            zone: 'outside_dhaka',
            areas: 40,
            apart: 0,
        },
    ],
    issues: { duplicate: 0, district: 1, spelling: 0, zone: 0 },
};

const area = (id: number, en: string, more = {}) => ({
    id,
    key: `area:26:${id}`,
    name: { en, bn: en },
    name_bn: null,
    district: { id: 7, name: { en: 'Dhaka', bn: 'ঢাকা' } },
    zone: 'inside_dhaka',
    own_zone: null,
    is_active: true,
    issues: [],
    similar_to: [],
    suggested_district: null,
    ...more,
});

const show = (props: Partial<Props> = {}) =>
    render(
        <DeliverySettingsIndex
            charges={charges}
            zones={zones}
            settings={null}
            rules={[]}
            courier_providers={[]}
            can={{ edit: true, manage_settings: true, manage_charges: true }}
            {...props}
        />,
    );

const tab = (name: string) =>
    userEvent.click(
        screen.getByRole('tab', { name: `delivery_zones.tabs.${name}` }),
    );

beforeEach(() => {
    post.mockClear();
    global.fetch = vi.fn(() =>
        Promise.resolve({
            ok: true,
            json: () =>
                Promise.resolve({
                    data: [
                        area(1, 'Dhanmondi'),
                        area(2, 'Joydebpur', {
                            issues: ['district'],
                            suggested_district: { id: 4, name: 'Gazipur' },
                        }),
                    ],
                    total: 120,
                    page: 1,
                    pages: 3,
                    issue_counts: zones.issues,
                }),
        }),
    ) as unknown as typeof fetch;
});

describe('delivery settings, the charges', () => {
    it('shows what each zone costs, as the server worked it out', () => {
        show();

        expect(screen.getByText('৳80.00')).toBeInTheDocument();
        expect(screen.getByText('৳1080.00')).toBeInTheDocument();
        expect(
            screen.getAllByText('delivery_charges.free').length,
        ).toBeGreaterThan(0);
        expect(
            screen.getAllByText('delivery_charges.not_set').length,
        ).toBeGreaterThan(0);
        expect(
            screen.getByText('delivery_charges.customer_not_ready'),
        ).toBeInTheDocument();
        expect(screen.getByText('৳20.00')).toBeInTheDocument();
    });

    it('opens the form only when Edit is pressed', async () => {
        const { container } = show();

        expect(container.querySelector('input[name="amount"]')).toBeNull();

        await userEvent.click(
            screen.getByRole('button', {
                name: /delivery_charges.rates.inside_dhaka.title/,
            }),
        );

        expect(container.querySelector('input[name="rate"]')).toHaveValue(
            'inside_dhaka',
        );
        expect(container.querySelector('input[name="amount"]')).toHaveValue(
            '80.00',
        );

        await userEvent.click(
            screen.getByRole('button', { name: /delivery_zones.weight.title/ }),
        );
        expect(
            container.querySelector('input[name="per_kg_sub_dhaka"]'),
        ).toHaveValue('20.00');
    });

    it('shows wholesale its own charge, and an empty box where it pays the normal one', async () => {
        const { container } = show();
        const box = (name: string) =>
            container.querySelector(`input[name="${name}"]`);

        expect(screen.getByText('৳65.00')).toBeInTheDocument();
        expect(screen.getByText('৳12.00')).toBeInTheDocument();
        // The two zones without one.
        expect(
            screen.getAllByText('delivery_charges.same_as_normal'),
        ).toHaveLength(2);

        await userEvent.click(
            screen.getByRole('button', {
                name: /delivery_charges.rates.inside_dhaka.title/,
            }),
        );
        expect(box('wholesale_amount')).toHaveValue('65.00');

        await userEvent.click(
            screen.getByRole('button', { name: /delivery_zones.weight.title/ }),
        );
        expect(box('wholesale_included_kg')).toHaveValue('');
        expect(box('wholesale_per_kg_sub_dhaka')).toHaveValue('12.00');
        expect(box('wholesale_per_kg_outside_dhaka')).toHaveValue('');
        expect(box('wholesale_per_kg_outside_dhaka')).toHaveAttribute(
            'placeholder',
            'delivery_charges.same_as_normal',
        );
    });

    it('offers no change to someone who may only look, and no tab they may not open', () => {
        show({
            zones: null,
            can: { edit: false, manage_settings: false, manage_charges: false },
        });

        expect(
            screen.queryByRole('button', { name: /common.actions.edit/ }),
        ).not.toBeInTheDocument();
        expect(screen.getAllByRole('tab')).toHaveLength(1);
    });
});

describe('delivery settings, the areas', () => {
    it('moves the ticked areas, or everything the search found', async () => {
        show();
        await tab('areas');

        await userEvent.click(
            await screen.findByRole('checkbox', { name: 'Dhanmondi' }),
        );
        await userEvent.selectOptions(
            screen.getByLabelText('delivery_zones.move_to'),
            'sub_dhaka',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'delivery_zones.move' }),
        );

        expect(post.mock.calls[0][1]).toEqual({
            zone: 'sub_dhaka',
            areas: [1],
        });

        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Joydebpur' }),
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'delivery_zones.choose_found' }),
        );
        await userEvent.selectOptions(
            screen.getByLabelText('delivery_zones.move_to'),
            'district',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'delivery_zones.move' }),
        );

        expect(post.mock.calls[1][1]).toEqual({
            zone: 'district',
            all: true,
            filter: {},
        });
    });

    it('says what is worth checking, and takes "these are right"', async () => {
        show();
        await tab('areas');

        expect(
            await screen.findByText('delivery_zones.checks.why.district'),
        ).toBeInTheDocument();

        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Joydebpur' }),
        );
        await userEvent.click(
            screen.getByRole('button', {
                name: 'delivery_zones.checks.accept',
            }),
        );

        expect(post.mock.calls[0][1]).toEqual({ areas: [2] });
    });

    it('divides the areas by zone, with how many each zone has', async () => {
        show();
        await tab('areas');

        const sub = screen.getByRole('button', {
            name: /status\.delivery_area\.sub_dhaka/,
        });
        expect(sub).toHaveTextContent('1');
        expect(
            screen.getByRole('button', { name: /delivery_zones\.all_zones/ }),
        ).toHaveTextContent('43');

        await userEvent.click(sub);

        expect(sub).toHaveAttribute('aria-pressed', 'true');
        await vi.waitFor(() =>
            expect(
                vi
                    .mocked(global.fetch)
                    .mock.calls.some(([url]) =>
                        String(url).includes('zone=sub_dhaka'),
                    ),
            ).toBe(true),
        );
    });

    it('forgets what was ticked when the search changes', async () => {
        show();
        await tab('areas');
        await userEvent.click(
            await screen.findByRole('checkbox', { name: 'Dhanmondi' }),
        );
        await userEvent.type(
            screen.getByLabelText('delivery_zones.areas.search'),
            'x',
        );

        expect(
            screen.queryByRole('button', { name: 'delivery_zones.move' }),
        ).not.toBeInTheDocument();
    });

    it('opens an area to change it', async () => {
        show();
        await tab('areas');
        await userEvent.click(
            await screen.findByRole('button', {
                name: 'common.actions.edit: Dhanmondi',
            }),
        );

        const dialog = within(screen.getByRole('dialog'));
        expect(dialog.getByDisplayValue('Dhanmondi')).toBeInTheDocument();
        expect(dialog.getByDisplayValue('Dhaka')).toBeInTheDocument();
    });

    it('has nothing to tick for someone who may only look', async () => {
        show({
            can: { edit: false, manage_settings: false, manage_charges: false },
        });
        await tab('areas');

        expect(await screen.findByText('Dhanmondi')).toBeInTheDocument();
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    });
});

describe('delivery settings, the districts', () => {
    it('finds a district by an older spelling and moves it', async () => {
        show();
        await tab('districts');
        await userEvent.type(
            screen.getByLabelText('delivery_zones.districts.search'),
            'bogra',
        );

        expect(screen.queryByText('Dhaka')).not.toBeInTheDocument();

        await userEvent.click(screen.getByRole('checkbox', { name: 'Bogura' }));
        await userEvent.selectOptions(
            screen.getByLabelText('delivery_zones.move_to'),
            'sub_dhaka',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'delivery_zones.move' }),
        );

        expect(post.mock.calls[0][1]).toEqual({
            districts: [9],
            zone: 'sub_dhaka',
        });
    });
});

describe('delivery settings, the shipments', () => {
    it('shows what is saved, offers it to change, and has no COD fee, which the Platform fee replaced', async () => {
        const { container } = show({
            settings: {
                volumetric_divisor: 5000,
                use_greater_of_actual_and_volumetric: true,
                additional_per_kg_charge: money('0.00'),
                per_box_charge: money('0.00'),
                fragile_handling_charge: money('0.00'),
                minimum_charge: money('50.00'),
                maximum_charge: null,
                free_delivery_threshold: null,
            },
        });
        await tab('shipments');

        expect(
            screen.getByText('delivery_settings.admin.minimum_charge'),
        ).toBeInTheDocument();

        await userEvent.click(
            screen.getByRole('button', {
                name: /delivery_settings.admin.settings_title/,
            }),
        );

        expect(
            container.querySelector('input[name="minimum_charge"]'),
        ).toHaveValue('50.00');
        expect(container.querySelector('input[name*="fee"]')).toBeNull();
    });
});
