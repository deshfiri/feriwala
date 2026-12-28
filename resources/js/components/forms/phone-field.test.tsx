// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { describe, expect, it, vi } from 'vitest';
import PhoneField from './phone-field';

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
    {
        value: 'GB',
        label: 'United Kingdom (+44)',
        name: 'United Kingdom',
        code: '44',
    },
];

function Field({ only = codes }: { only?: typeof codes }) {
    const [country, setCountry] = useState('BD');
    const [number, setNumber] = useState('');

    return (
        <PhoneField
            name="mobile"
            aria-label="mobile"
            codes={only}
            country={country}
            number={number}
            onCountryChange={setCountry}
            onNumberChange={setNumber}
        />
    );
}

const field = () => screen.getByLabelText<HTMLInputElement>('mobile');
const type = (text: string) =>
    fireEvent.change(field(), { target: { value: text } });

describe('the phone field', () => {
    it('writes a right number neatly and says nothing', () => {
        render(<Field />);
        type('01712345678');
        fireEvent.blur(field());

        expect(field().value).toBe('1712-345678');
        expect(field().validity.valid).toBe(true);
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('draws no tick beside a right number (owner, 2026-12-25)', () => {
        const { container } = render(<Field />);
        type('01712345678');

        expect(container.querySelector('svg.text-success')).toBeNull();
        expect(container.querySelector('[data-test="phone-ok"]')).toBeNull();
    });

    it('does not let a wrong number through', () => {
        render(<Field />);
        type('0171234567');
        fireEvent.blur(field());

        expect(field().validity.valid).toBe(false);
        expect(screen.getByRole('alert')).toBeTruthy();
    });

    it('takes the country of a number pasted in full', () => {
        render(<Field />);
        type('+44 7400 123456');

        expect(screen.getByText('+44')).toBeTruthy();
        expect(field().value).toBe('7400 123456');
    });

    it('checks again when another code is chosen', () => {
        render(<Field />);
        type('01712345678');
        fireEvent.click(screen.getByRole('button'));
        fireEvent.change(screen.getByRole('combobox'), {
            target: { value: '44' },
        });
        fireEvent.keyDown(screen.getByRole('combobox'), { key: 'Enter' });

        expect(screen.getByText('+44')).toBeTruthy();
        expect(field().validity.valid).toBe(false);
    });

    it('stays selected when tabbed into, so typing replaces the number', () => {
        render(<Field />);
        type('01712345678');
        fireEvent.blur(field());
        field().select();
        fireEvent.focus(field());

        expect(field().value).toBe('1712345678');
        expect(field().selectionStart).toBe(0);
        expect(field().selectionEnd).toBe(10);
    });

    it('keeps the one country there is, and takes no other', () => {
        render(<Field only={codes.slice(0, 1)} />);
        expect(screen.queryByRole('button')).toBeNull();
        type('+44 7400 123456');

        expect(screen.getByText('+880')).toBeTruthy();
        expect(field().validity.valid).toBe(false);

        type('+8801712345678');
        expect(field().value).toBe('1712-345678');
        expect(field().validity.valid).toBe(true);
    });
});
