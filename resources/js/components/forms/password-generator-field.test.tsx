// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { generatePassword } from '@/lib/password';

const translations = {
    common: {
        password_generator: {
            password: 'Password',
            confirmation: 'Confirm password',
            generate: 'Generate password',
            regenerate: 'Regenerate',
            show: 'Show',
            hide: 'Hide',
            copy: 'Copy',
            copied: 'Copied',
            copy_failed: 'Could not copy.',
            mismatch: 'The two passwords do not match.',
        },
    },
};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations, locale: { current: 'en' } } }),
}));

const { default: PasswordGeneratorField } =
    await import('./password-generator-field');

const password = () => screen.getByLabelText(/^Password/) as HTMLInputElement;
const confirmation = () =>
    screen.getByLabelText(/^Confirm password/) as HTMLInputElement;

afterEach(() => {
    vi.restoreAllMocks();
});

describe('generatePassword', () => {
    it('always holds a capital, a small letter, a digit and a symbol', () => {
        for (let i = 0; i < 200; i++) {
            const value = generatePassword();

            expect(value).toHaveLength(16);
            expect(value).toMatch(/[A-Z]/);
            expect(value).toMatch(/[a-z]/);
            expect(value).toMatch(/[2-9]/);
            expect(value).toMatch(/[!@#$%^&*]/);
            // Never a character that is easy to misread.
            expect(value).not.toMatch(/[O0Il1]/);
        }
    });

    it('does not repeat itself', () => {
        const values = new Set(
            Array.from({ length: 50 }, () => generatePassword()),
        );

        expect(values.size).toBe(50);
    });
});

describe('PasswordGeneratorField', () => {
    it('starts empty and hidden, with both boxes required', () => {
        render(<PasswordGeneratorField />);

        expect(password()).toHaveAttribute('type', 'password');
        expect(password()).toHaveAttribute('name', 'password');
        expect(password()).toBeRequired();
        expect(confirmation()).toHaveAttribute('name', 'password_confirmation');
        expect(confirmation()).toBeRequired();
        expect(password().value).toBe('');
        expect(screen.getByRole('button', { name: 'Copy' })).toBeDisabled();
    });

    it('generates a password, shows it and confirms it automatically', () => {
        render(<PasswordGeneratorField />);

        fireEvent.click(
            screen.getByRole('button', { name: 'Generate password' }),
        );

        expect(password().value).toHaveLength(16);
        expect(confirmation().value).toBe(password().value);
        expect(confirmation()).toHaveAttribute('readonly');
        expect(password()).toHaveAttribute('type', 'text');
        // No helper line under the confirmation box.
        expect(
            screen.queryByText(/confirmed automatically/i),
        ).not.toBeInTheDocument();
    });

    it('regenerates a different password', () => {
        render(<PasswordGeneratorField />);

        fireEvent.click(
            screen.getByRole('button', { name: 'Generate password' }),
        );
        const first = password().value;
        fireEvent.click(screen.getByRole('button', { name: 'Regenerate' }));

        expect(password().value).not.toBe(first);
        expect(confirmation().value).toBe(password().value);
    });

    it('asks for a typed password to be typed again', () => {
        render(<PasswordGeneratorField />);

        fireEvent.click(
            screen.getByRole('button', { name: 'Generate password' }),
        );
        fireEvent.change(password(), { target: { value: 'My-own-pass1' } });

        expect(confirmation().value).toBe('');
        expect(confirmation()).not.toHaveAttribute('readonly');

        fireEvent.change(confirmation(), { target: { value: 'different' } });
        expect(
            screen.getByText('The two passwords do not match.'),
        ).toBeInTheDocument();

        fireEvent.change(confirmation(), {
            target: { value: 'My-own-pass1' },
        });
        expect(
            screen.queryByText('The two passwords do not match.'),
        ).not.toBeInTheDocument();
    });

    it('shows and hides both boxes together', () => {
        render(<PasswordGeneratorField />);

        fireEvent.click(screen.getByRole('button', { name: 'Show' }));
        expect(password()).toHaveAttribute('type', 'text');
        expect(confirmation()).toHaveAttribute('type', 'text');

        fireEvent.click(screen.getByRole('button', { name: 'Hide' }));
        expect(password()).toHaveAttribute('type', 'password');
        expect(confirmation()).toHaveAttribute('type', 'password');
    });

    it('copies the password to the clipboard', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.assign(navigator, { clipboard: { writeText } });
        render(<PasswordGeneratorField />);

        fireEvent.click(
            screen.getByRole('button', { name: 'Generate password' }),
        );
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Copy' }));
        });

        expect(writeText).toHaveBeenCalledWith(password().value);
        expect(
            screen.getByRole('button', { name: 'Copied' }),
        ).toBeInTheDocument();
    });

    it('says so when the clipboard refuses', async () => {
        Object.assign(navigator, {
            clipboard: { writeText: vi.fn().mockRejectedValue(new Error()) },
        });
        render(<PasswordGeneratorField />);

        fireEvent.click(
            screen.getByRole('button', { name: 'Generate password' }),
        );
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Copy' }));
        });

        expect(screen.getByRole('alert')).toHaveTextContent('Could not copy.');
    });

    it('shows the server error under its own box', () => {
        render(
            <PasswordGeneratorField
                errors={{ password: 'The password is too weak.' }}
            />,
        );

        expect(
            screen.getByText('The password is too weak.'),
        ).toBeInTheDocument();
    });
});
