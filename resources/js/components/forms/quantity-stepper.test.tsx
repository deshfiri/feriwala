// @vitest-environment jsdom

import { cleanup, fireEvent, render } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import QuantityStepper from './quantity-stepper';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

afterEach(() => cleanup());

const input = () => document.querySelector('input') as HTMLInputElement;
const button = (name: string) =>
    document.querySelector(`button[aria-label="${name}"]`) as HTMLButtonElement;

describe('the quantity stepper', () => {
    it('saves each press of − or + straight away, within the limits', () => {
        const onCommit = vi.fn();
        render(
            <QuantityStepper
                name="quantity"
                defaultValue={2}
                min={1}
                max={3}
                label="Quantity"
                onCommit={onCommit}
            />,
        );

        fireEvent.click(button('common.increase'));
        expect(onCommit).toHaveBeenLastCalledWith(3);
        expect(input().value).toBe('3');
        expect(button('common.increase').disabled).toBe(true);
    });

    it('saves a typed number when the field is left, held to the minimum', () => {
        const onCommit = vi.fn();
        render(
            <QuantityStepper
                name="quantity"
                defaultValue={10}
                min={5}
                label="Quantity"
                onCommit={onCommit}
            />,
        );

        fireEvent.change(input(), { target: { value: '2' } });
        fireEvent.blur(input());

        expect(onCommit).toHaveBeenCalledWith(5);
        expect(input().value).toBe('5');
    });

    it('saves nothing when the quantity did not change', () => {
        const onCommit = vi.fn();
        render(
            <QuantityStepper
                name="quantity"
                defaultValue={4}
                label="Quantity"
                onCommit={onCommit}
            />,
        );

        fireEvent.blur(input());
        expect(onCommit).not.toHaveBeenCalled();
    });

    it('follows a quantity the form keeps, and leaves an untouched field empty', () => {
        const onValueChange = vi.fn();
        const { rerender } = render(
            <QuantityStepper
                name="kept"
                value=""
                onValueChange={onValueChange}
                min={0}
                max={3}
                label="Kept"
            />,
        );

        // Nothing entered yet: leaving the field does not fill in a number.
        fireEvent.blur(input());
        expect(onValueChange).not.toHaveBeenCalled();
        expect(input().value).toBe('');
        expect(input()).toHaveAttribute('role', 'spinbutton');
        expect(input()).toHaveAttribute('aria-valuemin', '0');
        expect(input()).toHaveAttribute('aria-valuemax', '3');

        fireEvent.click(button('common.increase'));
        expect(onValueChange).toHaveBeenLastCalledWith('1');

        // The form's value is what shows, whatever was typed before.
        rerender(
            <QuantityStepper
                name="kept"
                value="3"
                onValueChange={onValueChange}
                min={0}
                max={3}
                label="Kept"
            />,
        );
        expect(input().value).toBe('3');
        expect(input()).toHaveAttribute('aria-valuenow', '3');
        expect(button('common.increase').disabled).toBe(true);
    });
});
