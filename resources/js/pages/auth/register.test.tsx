// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({ children }: { children?: ReactNode }) =>
            createElement('a', { href: '#' }, children),
        Form: ({
            children,
        }: {
            children: (state: Record<string, unknown>) => ReactNode;
        }) =>
            createElement(
                'form',
                {},
                children({ errors: {}, processing: false }),
            ),
        usePage: () => ({
            props: {
                translations: {
                    auth: {
                        register: {
                            agree: 'You accept the :terms and the :privacy.',
                            terms: 'terms',
                            privacy: 'privacy policy',
                        },
                    },
                },
            },
            url: '/register',
        }),
    };
});

const warmPage = vi.hoisted(() => vi.fn());
vi.mock('@/lib/warm-next-page', () => ({ warmPage }));

const { default: Register } = await import('./register');

const show = (referralCode: string | null) =>
    render(
        <Register
            passwordRules=""
            countries={[{ value: 'BD', label: 'Bangladesh' }]}
            defaultCountry="BD"
            genders={[]}
            diallingCodes={[
                {
                    value: 'BD',
                    label: 'Bangladesh (+880)',
                    name: 'Bangladesh',
                    code: '880',
                },
            ]}
            referralCode={referralCode}
        />,
    );

const field = (name: string) =>
    document.querySelector<HTMLInputElement>(`[name="${name}"]`);

// The owner, 2026-12-30: nothing to tick, and no partner code to type.
describe('opening an account', () => {
    it('accepts the terms by creating it, and links to what is accepted', () => {
        show(null);

        expect(screen.queryAllByRole('checkbox')).toHaveLength(0);
        // The next page's code is there before the form is sent.
        expect(warmPage).toHaveBeenCalledWith('auth/verify');
        expect(field('terms_accepted')?.value).toBe('1');
        expect(field('privacy_accepted')?.value).toBe('1');
        expect(
            screen
                .getAllByRole('link')
                .map((link) => link.getAttribute('href')),
        ).toEqual([
            'https://www.banij.co/policies/terms',
            'https://www.banij.co/policies/privacy',
            '#',
        ]);
    });

    it('asks for no partner code, but keeps the one a partner’s link came with', () => {
        show(null);
        expect(field('referral_code')).toBeNull();

        show('ABCD2345');
        expect(field('referral_code')?.type).toBe('hidden');
        expect(field('referral_code')?.value).toBe('ABCD2345');
    });
});
