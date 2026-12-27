// @vitest-environment jsdom

import { useState } from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { OrderPhoneField } from './order-address-fields';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

const codes = [
    {
        value: 'BD',
        label: 'Bangladesh (+880)',
        name: 'Bangladesh',
        code: '880',
    },
    { value: 'GB', label: 'United Kingdom (+44)', name: 'UK', code: '44' },
];

const typed = (text: string) => {
    const onChange = vi.fn();
    render(
        <OrderPhoneField
            id="phone"
            label="Mobile"
            value=""
            codes={codes}
            onChange={onChange}
        />,
    );
    fireEvent.change(screen.getByLabelText('Mobile'), {
        target: { value: text },
    });

    return onChange;
};

describe('the mobile number of an order', () => {
    it('starts on Bangladesh and gives the whole number', () => {
        const onChange = typed('01712345678');

        expect(screen.getByText('+880')).toBeInTheDocument();
        expect(onChange).toHaveBeenLastCalledWith('+8801712345678');
    });

    it('keeps the country of a number pasted in full', () => {
        const onChange = typed('+44 7400 123456');

        expect(screen.getByText('+44')).toBeInTheDocument();
        expect(onChange).toHaveBeenLastCalledWith('+447400123456');
    });

    it('says a typed number is wrong, though the form already holds it', () => {
        function Form() {
            const [value, setValue] = useState('');

            return (
                <OrderPhoneField
                    id="phone"
                    label="Mobile"
                    value={value}
                    codes={codes}
                    onChange={setValue}
                />
            );
        }

        render(<Form />);
        const field = screen.getByLabelText<HTMLInputElement>('Mobile');
        fireEvent.change(field, { target: { value: '12345' } });
        fireEvent.blur(field);

        expect(field.validity.valid).toBe(false);
        expect(screen.getByRole('alert')).toBeInTheDocument();
    });
});
