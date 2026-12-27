// @vitest-environment jsdom

import { act, cleanup, fireEvent, render } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ReasonTextarea from './reason-textarea';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

afterEach(() => cleanup());

const select = () => document.querySelector('select') as HTMLSelectElement;
const posted = () =>
    new FormData(document.querySelector('form')!).get('reason');

/** A click on a reason in the list: the value, `input`, then `change`. */
const pick = (value: string) => {
    select().value = value;
    fireEvent.input(select());
    fireEvent.change(select());
};

describe('the reason list', () => {
    it('keeps the reason clicked and posts its words, in a form that redraws as it is filled (the Edit details pop-up)', () => {
        function Watched() {
            const [, setCount] = useState(0);

            return (
                <form onInput={() => setCount((count) => count + 1)}>
                    <ReasonTextarea
                        context="account_details"
                        name="reason"
                        required
                    />
                </form>
            );
        }

        render(<Watched />);

        // The reason is taken on `input` alone, so a redraw before `change`
        // cannot lose it.
        select().value = 'typo_correction';
        fireEvent.input(select());
        expect(posted()).toBe('reasons.items.typo_correction');

        fireEvent.change(select());

        expect(select().value).toBe('typo_correction');
        expect(posted()).toBe('reasons.items.typo_correction');
        // Chosen, the list asks no more.
        expect(select().required).toBe(false);
    });

    it('demands a reason where it is a security matter, and only there', () => {
        const { unmount } = render(
            <form>
                <ReasonTextarea
                    context="account_details"
                    name="reason"
                    required
                />
            </form>,
        );
        expect(select().required).toBe(true);
        unmount();

        render(
            <form>
                <ReasonTextarea context="order_status" name="reason" required />
            </form>,
        );
        expect(select().required).toBe(false);
    });

    it('opens a box for a reason of their own under Other, and posts what is typed', () => {
        render(
            <form>
                <ReasonTextarea
                    context="account_details"
                    name="reason"
                    required
                />
            </form>,
        );

        pick('__other');
        const box = document.querySelector('textarea') as HTMLTextAreaElement;
        fireEvent.change(box, { target: { value: 'Asked by phone today.' } });

        expect(box.required).toBe(true);
        expect(posted()).toBe('Asked by phone today.');
    });

    it('follows a controlled form: picked, then cleared after saving', () => {
        let clear = () => {};

        function Controlled() {
            const [reason, setReason] = useState('');
            clear = () => setReason('');

            return (
                <form>
                    <ReasonTextarea
                        context="order_status"
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                    <output>{reason}</output>
                </form>
            );
        }

        render(<Controlled />);

        pick(select().options[1].value);
        expect(document.querySelector('output')!.textContent).toBe(
            select().options[1].textContent,
        );

        act(() => clear());

        expect(select().value).toBe('');
    });
});
