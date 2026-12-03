// @vitest-environment jsdom

import { act, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

import { openCards } from '@/test/open-cards';
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({ errors: {}, processing: false }) as never,
            ),
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: StorefrontPolicies } = await import('./storefront-policies');

describe('storefront policies', () => {
    it('offers every page in English and Bangla, filled with what is saved', () => {
        render(
            <StorefrontPolicies
                policies={{
                    privacy_policy: {
                        en: ':shop keeps your details safe.',
                        bn: null,
                    },
                    terms_of_service: { en: null, bn: null },
                    delivery_return_policy: { en: null, bn: 'সাত দিনে ফেরত।' },
                }}
                pages={[
                    'privacy_policy',
                    'terms_of_service',
                    'delivery_return_policy',
                ]}
                locales={['en', 'bn']}
                max_length={20000}
            />,
        );

        // Closed, a page says what it has; nothing is open to change.
        expect(document.querySelectorAll('[role="textbox"]')).toHaveLength(0);

        // Each page sends the others back unchanged.
        act(() => {
            screen.getByRole('button', { name: /privacy_policy/ }).click();
        });
        expect(document.querySelectorAll('[role="textbox"]')).toHaveLength(2);
        expect(
            document.querySelector<HTMLInputElement>(
                'input[name="delivery_return_policy[bn]"]',
            )?.value,
        ).toBe('সাত দিনে ফেরত।');
        expect(
            document.querySelector('input[name="terms_of_service[bn]"]'),
        ).not.toBeNull();

        openCards();

        // One rich-text editor per page and language, each sending its HTML.
        expect(document.querySelectorAll('[role="textbox"]')).toHaveLength(6);
        expect(screen.getAllByRole('toolbar')).toHaveLength(6);
        expect(
            (
                document.querySelector(
                    'input[name="privacy_policy[en]"]',
                ) as HTMLInputElement
            ).value,
        ).toBe(':shop keeps your details safe.');
        expect(
            document.querySelector('#policy-delivery_return_policy-bn')
                ?.textContent,
        ).toBe('সাত দিনে ফেরত।');
        expect(
            document.querySelector('input[name="terms_of_service[bn]"]'),
        ).not.toBeNull();
    });
});
