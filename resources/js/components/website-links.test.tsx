// @vitest-environment jsdom

import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import WebsiteLinks, { type WebsiteLink } from '@/components/website-links';

vi.mock('@inertiajs/react', () => ({
    Link: ({
        href,
        children,
        ...rest
    }: {
        href: string;
        children: unknown;
    }) => (
        <a href={href} data-inertia="" {...rest}>
            {children as never}
        </a>
    ),
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
        locale: 'en',
    }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

function mount(websites: WebsiteLink[]): HTMLDivElement {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    act(() => root.render(<WebsiteLinks websites={websites} />));

    return container;
}

afterEach(() => {
    act(() => root.unmount());
    container.remove();
});

describe('WebsiteLinks', () => {
    it('says Not provided until a website is set up', () => {
        expect(mount([]).textContent).toBe('account.profile_edit.not_provided');
    });

    it("opens a partner's website on its page in the panel", () => {
        const view = mount([
            { address: 'shop.example.com', url: '/admin/websites/w1' },
        ]);
        const link = view.querySelector('a');

        expect(link?.getAttribute('href')).toBe('/admin/websites/w1');
        expect(link?.hasAttribute('data-inertia')).toBe(true);
        expect(link?.getAttribute('target')).toBeNull();
    });

    it('shows the first of several, and the rest behind "+N more"', () => {
        const view = mount([
            { address: 'one.example.com', url: '/admin/websites/1' },
            { address: 'two.example.com', url: '/admin/websites/2' },
            { address: 'three.example.com', url: '/admin/websites/3' },
        ]);

        expect(view.querySelectorAll('a')).toHaveLength(1);
        expect(view.textContent).toContain(
            'account.profile_edit.more {"count":2}',
        );

        act(() =>
            view
                .querySelector<HTMLButtonElement>('[data-test="website-more"]')
                ?.click(),
        );

        expect(view.querySelectorAll('a')).toHaveLength(3);
        expect(view.querySelector('[data-test="website-more"]')).toBeNull();
    });

    it("opens a vendor's own site in a new tab", () => {
        const link = mount([
            {
                address: 'vendor.example.com',
                url: 'https://vendor.example.com',
                external: true,
            },
        ]).querySelector('a');

        expect(link?.getAttribute('target')).toBe('_blank');
        expect(link?.getAttribute('rel')).toContain('noopener');
    });
});
