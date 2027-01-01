import { describe, expect, it } from 'vite-plus/test';
import { isSignInEmail, isSignInMobile } from './sign-in-contact';

const SIGN_IN = '+8801712345678';

describe('a business contact typed in an edit pop-up', () => {
    it('is the sign-in mobile however the number is written, or left empty', () => {
        for (const typed of ['1712345678', '01712345678', '+8801712345678']) {
            expect(isSignInMobile('BD', typed, SIGN_IN)).toBe(true);
        }

        expect(isSignInMobile('BD', '', SIGN_IN)).toBe(true);
    });

    it('is its own once the number differs, half typed included', () => {
        expect(isSignInMobile('BD', '1812345678', SIGN_IN)).toBe(false);
        expect(isSignInMobile('BD', '171234', SIGN_IN)).toBe(false);
        expect(isSignInMobile('BD', '1712345678', null)).toBe(false);
    });

    it('compares emails without case, and empty is the sign-in one', () => {
        expect(isSignInEmail(' Rahim@Example.com ', 'rahim@example.com')).toBe(
            true,
        );
        expect(isSignInEmail('', 'rahim@example.com')).toBe(true);
        expect(isSignInEmail('shop@example.com', 'rahim@example.com')).toBe(
            false,
        );
    });
});
