// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const asked = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement, useRef } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', {}, children as never),
        usePage: () => ({ props: { translations: {} } }),
        useForm: () => {
            const shape = useRef<() => unknown>(() => ({}));

            return {
                errors: {},
                processing: false,
                clearErrors: () => undefined,
                transform: (given: () => unknown) => {
                    shape.current = given;
                },
                submit: (
                    { url }: { url: string },
                    { onSuccess }: { onSuccess?: () => void },
                ) => {
                    asked(url, shape.current());

                    onSuccess?.();
                },
            };
        },
    };
});

vi.mock('@/components/onboarding/onboarding-steps', () => ({
    default: () => null,
}));

const { default: VerifyMobile } = await import('./verify-mobile');

const show = (code_pending: boolean) =>
    act(async () => {
        render(
            <VerifyMobile
                mobile="+88017****5678"
                code_pending={code_pending}
                code_length={6}
            />,
        );
    });

const press = (label: string) =>
    act(async () => {
        fireEvent.click(screen.getByText(label));
    });

beforeEach(() => {
    asked.mockClear();
    document.elementFromPoint = () => null;
});

const boxes = () =>
    document.querySelector<HTMLInputElement>('[autocomplete="one-time-code"]');
const type = (value: string) =>
    act(async () => {
        fireEvent.change(boxes()!, { target: { value } });
    });

describe('verifying the mobile given at registration (D150)', () => {
    it('sends nothing by opening, and asks for no code before one is sent', async () => {
        await show(false);
        expect(asked).not.toHaveBeenCalled();
        expect(boxes()).toBeNull();

        await press('common.verify_mobile.send');
        expect(asked).toHaveBeenCalledTimes(1);
    });

    it('takes the code on the page, never in a popup, and verifies it on the last digit', async () => {
        await show(true);
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(document.activeElement).toBe(boxes());

        const verify = () =>
            screen
                .getByText('onboarding.contact.verify')
                .closest<HTMLButtonElement>('button')!;
        await type('12345');
        expect(verify().disabled).toBe(true);
        expect(asked).not.toHaveBeenCalled();

        await type('123456');
        expect(verify().disabled).toBe(false);
        expect(asked).toHaveBeenLastCalledWith(expect.any(String), {
            code: '123456',
        });
    });

    it('can send another code while one is out', async () => {
        await show(true);
        await press('onboarding.contact.send_again');

        expect(asked).toHaveBeenCalledTimes(1);
        // It waits a minute before the next one.
        expect(screen.queryByText('onboarding.contact.send_again')).toBeNull();
    });
});
