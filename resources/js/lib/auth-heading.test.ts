import { describe, expect, it } from 'vitest';
import { authHeading } from './auth-heading';

const pages = Object.keys(import.meta.glob('../pages/auth/*.tsx'))
    .filter((file) => !file.endsWith('.test.tsx'))
    .map((file) => file.replace('../pages/', '').replace('.tsx', ''));

describe('the name of each page under auth', () => {
    // Without one the page stops with an error, so a new page is never left
    // nameless in the first HTML.
    it.each(pages)('%s has a name', (page) => {
        expect(authHeading(page, {}).titleKey).toMatch(/^[a-z_]+\./);
    });

    it.each([
        ['auth/login', 'auth.login.heading'],
        ['auth/forgot-password', 'auth.forgot.heading'],
    ])('names %s by whose it is', (page, heading) => {
        const titles = (['partner', 'admin', 'supplier'] as const).map(
            (portal) => authHeading(page, { portal }).titleKey,
        );

        expect(titles).toEqual([
            `${heading}.partner`,
            `${heading}.admin`,
            `${heading}.supplier`,
        ]);
    });

    it('says what came of a contact check before its channel', () => {
        const title = (props: Parameters<typeof authHeading>[1]) =>
            authHeading('auth/verify-contact', props).titleKey;

        expect(title({ channel: 'mobile' })).toBe(
            'contact_verification.page.mobile_title',
        );
        expect(title({ channel: 'mobile', verified: true })).toBe(
            'contact_verification.page.done_title',
        );
        expect(title({ verified: true, expired: true })).toBe(
            'contact_verification.page.expired_title',
        );
    });

    it('refuses a page it does not know', () => {
        expect(() => authHeading('auth/unheard-of', {})).toThrow(
            'auth/unheard-of needs a name',
        );
    });
});
