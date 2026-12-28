// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ComponentProps } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
        locale: 'en',
        direction: 'ltr',
        available: [],
    }),
}));

const { default: AreaPicker } = await import('./area-picker');

const name = (en: string, bn = en) => ({ en, bn });

const DISTRICTS = [
    { id: 'district:30:26', name: name('Dhaka', 'ঢাকা'), aliases: [] },
    { id: 'district:50:13', name: name('Bogura'), aliases: ['Bogra'] },
];

const AREAS: Record<string, unknown[]> = {
    'district:30:26': [
        {
            id: 'area:26:aminbazar',
            name: name('Amin Bazar'),
            aliases: [],
            replaces: null,
            postal_code: '1348',
            postal_codes: ['1348'],
        },
        {
            id: 'area:26:savar',
            name: name('Savar'),
            aliases: ['Sabhar'],
            replaces: 'upazila:26:200',
            postal_code: '1340',
            postal_codes: ['1340', '1344'],
        },
    ],
    'district:50:13': [
        {
            id: 'area:13:sherpur',
            name: name('Sherpur'),
            aliases: [],
            replaces: null,
        },
    ],
};

beforeEach(() => {
    global.fetch = vi.fn((url: string) =>
        Promise.resolve({
            ok: true,
            json: () =>
                Promise.resolve({
                    data: url.startsWith('/areas/')
                        ? AREAS[decodeURIComponent(url.slice(7))]
                        : DISTRICTS,
                }),
        }),
    ) as unknown as typeof fetch;
});

const open = (props: Partial<ComponentProps<typeof AreaPicker>> = {}) => {
    const onChange = vi.fn();

    const view = render(
        <AreaPicker
            districtsUrl="/districts"
            areasUrl={areasUrl}
            onChange={onChange}
            {...props}
        />,
    );

    return {
        onChange,
        view,
        posted: () =>
            view.container.querySelector<HTMLInputElement>(
                'input[name="area_id"]',
            )?.value,
    };
};

const areasUrl = (district: string) => `/areas/${encodeURIComponent(district)}`;
const place = (source_id: string) => ({
    id: 1,
    source_id,
    name_en: 'x',
    name_bn: 'x',
});

describe('choosing an address by district, then area', () => {
    it('opens the areas once a district is chosen, and posts the area alone', async () => {
        const { onChange, posted } = open();

        expect(screen.getByLabelText('address.fields.area')).toBeDisabled();

        await userEvent.click(screen.getByLabelText('address.fields.district'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Dhaka' }),
        );
        await userEvent.click(screen.getByLabelText('address.fields.area'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Savar' }),
        );

        expect(posted()).toBe('area:26:savar');
        expect(onChange).toHaveBeenLastCalledWith('area:26:savar');
        expect(screen.getByLabelText('address.fields.area')).toHaveValue(
            'Savar',
        );
    });

    it('opens the areas by itself once the district is chosen, by click or by Enter', async () => {
        const { posted } = open();
        const area = screen.getByLabelText('address.fields.area');

        await userEvent.click(screen.getByLabelText('address.fields.district'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Bogura' }),
        );

        expect(area).toHaveFocus();
        expect(
            await screen.findByRole('option', { name: 'Sherpur' }),
        ).toBeInTheDocument();

        await userEvent.click(screen.getByLabelText('address.fields.district'));
        await userEvent.keyboard('dhaka{Enter}');

        expect(area).toHaveFocus();
        await screen.findByRole('option', { name: 'Savar' });
        await userEvent.keyboard('savar{Enter}');

        expect(posted()).toBe('area:26:savar');
        expect(screen.queryByRole('listbox')).toBeNull();
    });

    it('opens the districts when Area is pressed before there is one', async () => {
        const { view } = open();

        // A field that is off takes no press itself: what is around it does.
        await userEvent.click(
            view.container.querySelector('#address-area')!.parentElement!,
        );

        expect(screen.getByLabelText('address.fields.district')).toHaveFocus();
        expect(
            await screen.findByRole('option', { name: 'Dhaka' }),
        ).toBeInTheDocument();
    });

    it('floats its list over the dialog it is in, not inside the clipped form', async () => {
        render(
            <div role="dialog" data-testid="dialog">
                <div style={{ overflow: 'hidden' }} data-testid="form">
                    <AreaPicker districtsUrl="/districts" areasUrl={areasUrl} />
                </div>
            </div>,
        );

        await userEvent.click(screen.getByLabelText('address.fields.district'));
        await screen.findByRole('option', { name: 'Dhaka' });
        const list = screen.getByRole('listbox');

        expect(screen.getByTestId('dialog')).toContainElement(list);
        expect(screen.getByTestId('form')).not.toContainElement(list);
    });

    it('finds a place by an older spelling, the other language, or without its spaces', async () => {
        open();
        const district = screen.getByLabelText('address.fields.district');

        await userEvent.click(district);
        await screen.findByRole('option', { name: 'Dhaka' });

        await userEvent.type(district, 'bogra');
        expect(screen.getAllByRole('option')).toHaveLength(1);
        expect(
            screen.getByRole('option', { name: 'Bogura' }),
        ).toBeInTheDocument();

        await userEvent.clear(district);
        await userEvent.type(district, 'ঢাকা');
        await userEvent.keyboard('{Enter}');

        const area = screen.getByLabelText('address.fields.area');
        await userEvent.click(area);
        await screen.findByRole('option', { name: 'Savar' });
        await userEvent.type(area, 'aminb');
        await userEvent.keyboard('{Enter}');

        expect(area).toHaveValue('Amin Bazar');
    });

    it('forgets the area when the district changes', async () => {
        const { posted } = open({
            initial: {
                district: place('26'),
                upazila: null,
                area: { id: 'area:26:savar', name: name('Savar') },
            },
        });

        expect(await screen.findByDisplayValue('Savar')).toBeInTheDocument();

        await userEvent.click(screen.getByLabelText('address.fields.district'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Bogura' }),
        );

        expect(posted()).toBe('');
    });

    it('opens an address saved with the older list on the area that stands for it', async () => {
        const { posted } = open({
            initial: { district: place('26'), upazila: place('200') },
        });

        expect(await screen.findByDisplayValue('Savar')).toBeInTheDocument();
        expect(posted()).toBe('area:26:savar');
    });

    it('asks again when the saved area is no longer offered', async () => {
        const { posted, onChange } = open({
            initial: {
                district: place('26'),
                upazila: null,
                area: { id: 'area:26:gone', name: name('Gone') },
            },
        });

        await screen.findByDisplayValue('Dhaka');
        await vi.waitFor(() => expect(onChange).toHaveBeenLastCalledWith(''));
        expect(posted()).toBe('');
    });

    it("sends the area's postcode without ever showing it", async () => {
        const onPostcodeChange = vi.fn();
        const { view } = open({ onPostcodeChange, postcodeName: 'postcode' });
        const sent = () =>
            view.container.querySelector<HTMLInputElement>(
                'input[name="postcode"]',
            )?.value;

        expect(sent()).toBe('');

        await userEvent.click(screen.getByLabelText('address.fields.district'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Dhaka' }),
        );
        await userEvent.click(screen.getByLabelText('address.fields.area'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Savar' }),
        );

        expect(sent()).toBe('1340');
        expect(onPostcodeChange).toHaveBeenLastCalledWith('1340');

        // Nothing about the postcode is on screen: no line, no box, no "Change".
        expect(screen.queryByText(/postcode/i)).toBeNull();
        expect(screen.queryByLabelText('address.fields.postcode')).toBeNull();

        // Another area: that area's own postcode.
        await userEvent.click(screen.getByLabelText('address.fields.area'));
        await userEvent.click(
            await screen.findByRole('option', { name: 'Amin Bazar' }),
        );

        expect(sent()).toBe('1348');
    });

    it('shows what the server refused', () => {
        open({ error: 'Choose an area' });

        expect(screen.getByText('Choose an area')).toBeInTheDocument();
    });
});
