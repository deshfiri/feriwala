// @vitest-environment jsdom

import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const { page } = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown> },
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { put: vi.fn() },
}));

vi.mock('@/components/ui/tooltip', async () => {
    const { createElement, Fragment } = await import('react');

    return {
        Tooltip: ({ children }: { children: ReactNode }) =>
            createElement(Fragment, null, children),
        TooltipTrigger: ({ children }: { children: ReactNode }) =>
            createElement(Fragment, null, children),
        TooltipContent: () => null,
    };
});

const { default: LanguageSwitcher } = await import('./language-switcher');

const english = { value: 'en', label: 'English' };
const bangla = { value: 'bn', label: 'বাংলা' };

const withLocale = (current: string, available = [english, bangla]) => {
    page.props = {
        translations: {
            common: {
                language: { label: 'Language', switch: 'Change language' },
            },
        },
        locale: { current, direction: 'ltr', available },
    };
};

afterEach(cleanup);

/**
 * The language switcher (D6) in each place it sits: the top bar, the foot of
 * the slide-out menu where a phone keeps it, and a signed-out screen.
 */
describe('the language switcher', () => {
    it('names the language in use at the foot of the menu, after what the control does', () => {
        withLocale('bn');

        render(<LanguageSwitcher variant="menu" />);

        expect(
            screen.getByRole('button', { name: 'Change language বাংলা' }),
        ).toHaveTextContent('বাংলা');
    });

    it('is a control named for what it does in the top bar, with the code of the language in use', () => {
        withLocale('en');

        render(<LanguageSwitcher variant="header" />);

        expect(
            screen.getByRole('button', { name: 'Change language' }),
        ).toHaveTextContent('en');
    });

    it('is the same control on a signed-out screen', () => {
        withLocale('en');

        render(<LanguageSwitcher />);

        expect(
            screen.getByRole('button', { name: 'Change language' }),
        ).toBeInTheDocument();
    });

    it('draws nothing when there is only one language to choose', () => {
        withLocale('en', [english]);

        const { container } = render(<LanguageSwitcher variant="menu" />);

        expect(container).toBeEmptyDOMElement();
    });
});
