// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const sent = vi.fn();
/**
 * What the server answers, by the end of the address asked; null refuses, and
 * 'busy' is no answer at all, as when asked too often.
 */
const answers: Record<string, unknown> = {};
const asked = vi.fn();
const notice = vi.fn();

vi.mock('sonner', () => ({ toast: { error: notice } }));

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
        useHttp: () => {
            const shape = useRef<() => unknown>(() => ({}));

            return {
                errors: {},
                processing: false,
                clearErrors: () => undefined,
                transform: (given: () => unknown) => {
                    shape.current = given;
                },
                // As Inertia does: a refusal resolves too, with no answer.
                submit: (
                    { url }: { url: string },
                    {
                        onSuccess,
                        onHttpException,
                    }: {
                        onSuccess: (answer: unknown) => void;
                        onHttpException: () => void;
                    },
                ) => {
                    asked(url, shape.current());
                    const answer =
                        answers[
                            Object.keys(answers).find((end) =>
                                url.endsWith(end),
                            ) ?? ''
                        ];

                    if (answer === 'busy') {
                        onHttpException();

                        return Promise.reject(new Error('429'));
                    }

                    if (answer !== null) {
                        onSuccess(answer);
                    }

                    return Promise.resolve(answer ?? undefined);
                },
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
    proved: { mobile: string | null; email: string | null } = {
        mobile: null,
        email: null,
    },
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
                proved={proved}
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
const verify = () => screen.queryByText('onboarding.contact.verify');
const press = (label: string) =>
    act(async () => {
        fireEvent.click(screen.getByText(label));
    });

beforeEach(() => {
    sent.mockClear();
    asked.mockClear();
    notice.mockClear();
    Object.assign(answers, {
        '/mobile/code': { sent: true, mobile: '+8801811112222' },
        '/business/mobile': { verified: true, mobile: '+8801811112222' },
        '/email/link': { sent: true },
    });
    // The boxes for the code look for what covers them, which jsdom cannot say.
    document.elementFromPoint = () => null;
    vi.stubGlobal(
        'fetch',
        vi.fn((url: string) =>
            Promise.resolve({
                ok: true,
                json: () =>
                    Promise.resolve(
                        String(url).endsWith('/business/contact')
                            ? { mobile: null, email: 'shop@example.com' }
                            : { data: [] },
                    ),
            }),
        ),
    );
});

afterEach(() => vi.useRealTimers());

describe('business setup (D150)', () => {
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

    it('needs nothing proved while the registered mobile and email stand', async () => {
        await show();

        expect(screen.queryByText('onboarding.details.verified')).toBeNull();
        expect(verify()).toBeNull();

        save();

        expect(sent).toHaveBeenCalledWith(
            expect.objectContaining({
                use_personal_mobile: true,
                use_personal_email: true,
                has_address: false,
            }),
        );
    });

    it('asks to verify another mobile or email, and not once the first is back', async () => {
        await show();

        fireEvent.change(mobile(), { target: { value: '01811112222' } });
        fireEvent.change(email(), { target: { value: 'shop@example.com' } });

        // One under each field, saying what is new.
        expect(screen.getByText('onboarding.contact.new_number')).toBeTruthy();
        expect(screen.getByText('onboarding.contact.new_address')).toBeTruthy();
        expect(screen.queryByRole('dialog')).toBeNull();

        save();

        expect(sent).toHaveBeenLastCalledWith(
            expect.objectContaining({
                use_personal_mobile: false,
                use_personal_email: false,
            }),
        );

        fireEvent.change(mobile(), { target: { value: '01715446970' } });
        fireEvent.change(email(), { target: { value: 'Owner@Example.com' } });

        expect(verify()).toBeNull();
    });

    it('takes a mobile and email of its own that were proved before', async () => {
        await show(
            { mobile_number: '1811112222', email: 'shop@example.com' },
            { mobile: '+8801811112222', email: 'shop@example.com' },
        );

        expect(verify()).toBeNull();

        save();

        expect(sent).toHaveBeenCalledWith(
            expect.objectContaining({
                use_personal_mobile: false,
                use_personal_email: false,
            }),
        );
    });

    it('verifies a mobile or email only once it is complete', async () => {
        await show();
        const field = mobile();
        field.focus();
        fireEvent.change(field, { target: { value: '0181111' } });
        expect(verify()).toBeNull();

        fireEvent.change(field, { target: { value: '01811112222' } });
        expect(verify()).toBeTruthy();
        // The strip comes without taking the cursor out of the field.
        expect(document.activeElement).toBe(field);

        fireEvent.change(field, { target: { value: '01715446970' } });
        fireEvent.change(email(), { target: { value: 'shop@' } });
        expect(verify()).toBeNull();
    });

    it('proves a new mobile in a popup, which closes and opens again without another code', async () => {
        await show();
        fireEvent.change(mobile(), { target: { value: '01811112222' } });
        await press('onboarding.contact.verify');

        expect(screen.getByRole('dialog').textContent).toContain(
            'onboarding.actions.verify_mobile',
        );
        expect(asked).toHaveBeenCalledTimes(1);

        await press('common.actions.cancel');
        expect(screen.queryByRole('dialog')).toBeNull();
        await press('onboarding.contact.verify');
        expect(screen.getByRole('dialog')).toBeTruthy();
        expect(asked).toHaveBeenCalledTimes(1);

        await act(async () => {
            fireEvent.change(
                document.querySelector('[autocomplete="one-time-code"]')!,
                { target: { value: '123456' } },
            );
        });

        expect(asked).toHaveBeenLastCalledWith(
            expect.stringMatching(/\/business\/mobile$/),
            expect.objectContaining({ code: '123456' }),
        );
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(verify()).toBeNull();
    });

    it('verifies a whole code from the button too, and never saves the page with it', async () => {
        answers['/business/mobile'] = null;
        await show();
        fireEvent.change(mobile(), { target: { value: '01811112222' } });
        await press('onboarding.contact.verify');
        const form = screen.getByRole('dialog').querySelector('form')!;
        const button = form.querySelector<HTMLButtonElement>(
            'button[type="submit"]',
        )!;
        const type = (value: string) =>
            act(async () => {
                fireEvent.change(form.querySelector('input')!, {
                    target: { value },
                });
            });
        const submit = () =>
            act(async () => {
                fireEvent.submit(form);
            });

        await type('12345');
        expect(button.disabled).toBe(true);
        await submit();
        expect(asked).toHaveBeenCalledTimes(1);

        await type('123456');
        expect(asked).toHaveBeenCalledTimes(2);
        expect(button.disabled).toBe(false);
        await submit();
        expect(asked).toHaveBeenCalledTimes(3);
        // The popup's own form is not the page's.
        expect(sent).not.toHaveBeenCalled();
    });

    it('keeps the popup open on a wrong code, and opens none when nothing was sent', async () => {
        answers['/business/mobile'] = null;
        answers['/email/link'] = null;
        await show();
        fireEvent.change(mobile(), { target: { value: '01811112222' } });
        await press('onboarding.contact.verify');
        await act(async () => {
            fireEvent.change(
                document.querySelector('[autocomplete="one-time-code"]')!,
                { target: { value: '111111' } },
            );
        });

        expect(screen.getByRole('dialog')).toBeTruthy();

        await press('Close');
        expect(verify()).toBeTruthy();

        fireEvent.change(mobile(), { target: { value: '01715446970' } });
        fireEvent.change(email(), { target: { value: 'shop@example.com' } });
        await press('onboarding.contact.verify');

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('says so when a request is not answered, instead of doing nothing', async () => {
        Object.assign(answers, {
            '/mobile/code': 'busy',
            '/email/link': 'busy',
        });
        await show();

        fireEvent.change(mobile(), { target: { value: '01811112222' } });
        await press('onboarding.contact.verify');
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(notice).toHaveBeenCalledTimes(1);

        fireEvent.change(mobile(), { target: { value: '01715446970' } });
        fireEvent.change(email(), { target: { value: 'shop@example.com' } });
        await press('onboarding.contact.verify');
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(notice).toHaveBeenCalledTimes(2);
    });

    it('waits in a popup for the link of a new email, and closes once it is opened', async () => {
        await show();
        fireEvent.change(email(), { target: { value: 'shop@example.com' } });
        vi.useFakeTimers();
        await press('onboarding.contact.verify');

        expect(screen.getByRole('dialog').textContent).toContain(
            'onboarding.contact.link_waiting',
        );
        expect(
            screen
                .getByText('onboarding.contact.send_again_in')
                .hasAttribute('disabled'),
        ).toBe(true);

        await act(async () => {
            await vi.advanceTimersByTimeAsync(4100);
        });

        expect(screen.queryByRole('dialog')).toBeNull();
        expect(verify()).toBeNull();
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
