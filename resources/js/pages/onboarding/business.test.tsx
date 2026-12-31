// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const sent = vi.fn();
vi.mock('@inertiajs/react', async () => {
    const { createElement, useRef, useState } = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children }: { href: string; children?: unknown }) =>
            createElement('a', { href }, children as never),
        usePage: () => ({ props: { translations: {} } }),
        useForm: (initial: Record<string, unknown>) => {
            const [data, setAll] = useState(initial);
            const shape = useRef((given: unknown) => given);

            return {
                data,
                errors: {},
                processing: false,
                setData: (key: string | object, value?: unknown) =>
                    typeof key === 'string'
                        ? setAll((now) => ({ ...now, [key]: value }))
                        : setAll(key as Record<string, unknown>),
                clearErrors: () => undefined,
                transform: (given: (data: unknown) => unknown) => {
                    shape.current = given;
                },
                submit: () => sent(shape.current(data)),
            };
        },
    };
});

vi.mock('@/components/onboarding/onboarding-steps', () => ({
    default: () => null,
}));

const { default: OnboardingBusiness } = await import('./business');

const personal = {
    mobile: '+8801715446970',
    mobile_country: 'BD',
    mobile_number: '1715446970',
    email: 'owner@example.com',
};

const show = async (
    business: Partial<
        Parameters<typeof OnboardingBusiness>[0]['business']
    > = {},
) => {
    await act(async () => {
        render(
            <OnboardingBusiness
                business={{
                    name: 'Rahim Traders',
                    mobile_country: 'BD',
                    mobile_number: '1715446970',
                    email: 'owner@example.com',
                    address: null,
                    ...business,
                }}
                personal={personal}
                dialling_codes={[
                    {
                        value: 'BD',
                        label: 'Bangladesh (+880)',
                        name: 'Bangladesh',
                        code: '880',
                    },
                ]}
                correction={null}
            />,
        );
    });
};

const mobile = () =>
    document.querySelector<HTMLInputElement>('input[name="mobile_number"]')!;
const email = () =>
    document.querySelector<HTMLInputElement>('input[name="email"]')!;
const road = () =>
    document.querySelector<HTMLInputElement>('input[name="detailed_address"]')!;
const save = () => fireEvent.submit(document.querySelector('form')!);
beforeEach(() => {
    sent.mockClear();
    vi.stubGlobal(
        'fetch',
        vi.fn(() =>
            Promise.resolve({
                ok: true,
                json: () => Promise.resolve({ data: [] }),
            }),
        ),
    );
});

describe('business setup (D150, D153)', () => {
    it('asks for no domain and has nothing to tick', async () => {
        await show();

        expect(document.querySelector('[name^="domain"]')).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
    });

    it('keeps it all in one card: the name, the contacts, and the address last', async () => {
        await show();

        expect(
            screen
                .getAllByRole('heading')
                .map((one) => one.textContent)
                .filter((one) => one !== 'onboarding.business.title'),
        ).toEqual(['onboarding.business.shop', 'onboarding.business.address']);
        expect(
            [
                ...document.querySelectorAll(
                    'input[name="name"], input[name="detailed_address"], input[name="mobile_number"], input[name="email"]',
                ),
            ].map((one) => one.getAttribute('name')),
        ).toEqual(['name', 'mobile_number', 'email', 'detailed_address']);
    });

    it('goes on with the mobile and email given at registration', async () => {
        await show();
        save();

        expect(sent).toHaveBeenCalledWith(
            expect.objectContaining({
                use_personal_mobile: true,
                use_personal_email: true,
                has_address: false,
            }),
        );
    });

    it('takes another mobile and email as they are typed, with nothing to verify', async () => {
        await show();

        fireEvent.change(mobile(), { target: { value: '01811112222' } });
        fireEvent.change(email(), { target: { value: 'shop@example.com' } });

        // Back and Save, and nothing about verifying.
        expect(
            screen
                .getAllByRole('button')
                .filter((one) => /verif|contact/.test(one.textContent)),
        ).toEqual([]);
        expect(screen.queryByText(/contact_hint/)).toBeNull();

        save();

        expect(sent).toHaveBeenLastCalledWith(
            expect.objectContaining({
                use_personal_mobile: false,
                use_personal_email: false,
                mobile_number: expect.stringContaining('1811112222'),
                email: 'shop@example.com',
            }),
        );

        fireEvent.change(mobile(), { target: { value: '01715446970' } });
        fireEvent.change(email(), { target: { value: 'Owner@Example.com' } });
        save();

        expect(sent).toHaveBeenLastCalledWith(
            expect.objectContaining({
                use_personal_mobile: true,
                use_personal_email: true,
            }),
        );
    });

    it('sends an address once any of it is given, and none with nothing in it', async () => {
        await show();
        expect(road().getAttribute('aria-required')).toBeNull();

        fireEvent.change(road(), { target: { value: 'House 4, Road 2' } });
        expect(road().getAttribute('aria-required')).toBe('true');

        save();
        expect(sent).toHaveBeenLastCalledWith(
            expect.objectContaining({ has_address: true }),
        );

        fireEvent.change(road(), { target: { value: '' } });

        save();
        expect(sent).toHaveBeenLastCalledWith(
            expect.objectContaining({
                has_address: false,
                detailed_address: '',
            }),
        );
    });
});
