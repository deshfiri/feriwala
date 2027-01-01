import { parsePhone } from '@/lib/phone';

/** What a form holds for a box: its text, or nothing. */
const text = (value: unknown): string =>
    typeof value === 'string' ? value.trim() : '';

/**
 * Whether a business mobile, as typed, is the sign-in one: the business then
 * keeps using that, and follows it when it changes. Left empty means the same.
 */
export const isSignInMobile = (
    country: unknown,
    typed: unknown,
    signIn: string | null,
): boolean => {
    const number = text(typed);

    return (
        number === '' ||
        number === signIn ||
        (signIn !== null &&
            parsePhone(text(country) || 'BD', number)?.e164 === signIn)
    );
};

/** {@see isSignInMobile} for the business email. */
export const isSignInEmail = (typed: unknown, signIn: string): boolean =>
    text(typed) === '' ||
    text(typed).toLowerCase() === signIn.trim().toLowerCase();
