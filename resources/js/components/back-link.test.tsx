// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { linkVisit, routerVisit } = vi.hoisted(() => ({
    linkVisit: vi.fn(),
    routerVisit: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { visit: routerVisit, on: () => () => {} },
        usePage: () => ({ props: { translations: {} } }),
        /*
         * An Inertia link: a real anchor. Its own onClick runs first; then,
         * as Inertia does, a plain press that nothing stopped is a visit.
         */
        Link: ({
            href,
            onClick,
            children,
            ...props
        }: {
            href: string | { url: string };
            onClick?: (event: MouseEvent) => void;
            children?: unknown;
        }) => {
            const url = typeof href === 'string' ? href : href.url;

            return createElement(
                'a',
                {
                    ...props,
                    href: url,
                    onClick: (event: MouseEvent) => {
                        onClick?.(event);

                        const plain =
                            event.button === 0 &&
                            !event.ctrlKey &&
                            !event.metaKey &&
                            !event.shiftKey &&
                            !event.altKey;

                        if (!event.defaultPrevented && plain) {
                            event.preventDefault();
                            linkVisit(url);
                        }
                    },
                },
                children as never,
            );
        },
    };
});

const { default: PageHeader } = await import('./page-header');
const { Breadcrumbs } = await import('./breadcrumbs');
const { rememberPlace } = await import('@/lib/back-navigation');

/** The browser's list of steps, the one before this being `previous`. */
function cameFrom(previous: string): void {
    (window as { navigation?: unknown }).navigation = {
        currentEntry: { index: 1 },
        entries: () => [{ url: previous }, { url: window.location.href }],
    };
}

describe('the way back', () => {
    let back: ReturnType<typeof vi.spyOn>;

    beforeEach(() => {
        sessionStorage.clear();
        linkVisit.mockClear();
        routerVisit.mockClear();
        back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
        delete (window as { navigation?: unknown }).navigation;
        window.history.replaceState({}, '', '/admin/orders/01J0ORDER');
    });

    afterEach(() => {
        back.mockRestore();
        delete (window as { navigation?: unknown }).navigation;
    });

    const header = () =>
        render(
            <PageHeader
                title="ORD-1001"
                back={{ href: '/admin/orders', label: 'Back to orders' }}
            />,
        );

    it('is a real link to the list, so it still opens in a new tab', () => {
        header();

        expect(
            screen.getByRole('link', { name: 'Back to orders' }),
        ).toHaveAttribute('href', '/admin/orders');
    });

    it('steps back to the list when that is where the order was opened from', () => {
        cameFrom(`${location.origin}/admin/orders?status=paid&page=3`);
        header();

        fireEvent.click(screen.getByRole('link', { name: 'Back to orders' }));

        expect(back).toHaveBeenCalledTimes(1);
        expect(linkVisit).not.toHaveBeenCalled();
    });

    it('opens the list where it was left when the order came from elsewhere', () => {
        window.history.replaceState({}, '', '/admin/orders?status=paid&page=3');
        rememberPlace();
        window.history.replaceState({}, '', '/admin/orders/01J0ORDER');
        cameFrom(`${location.origin}/dashboard`);
        header();

        fireEvent.click(screen.getByRole('link', { name: 'Back to orders' }));

        expect(back).not.toHaveBeenCalled();
        expect(routerVisit).toHaveBeenCalledWith(
            '/admin/orders?status=paid&page=3',
        );
        expect(linkVisit).not.toHaveBeenCalled();
    });

    it('goes where it says when the list was never seen in this tab', () => {
        header();

        fireEvent.click(screen.getByRole('link', { name: 'Back to orders' }));

        expect(back).not.toHaveBeenCalled();
        expect(routerVisit).not.toHaveBeenCalled();
        expect(linkVisit).toHaveBeenCalledWith('/admin/orders');
    });

    it('leaves a press with a key held, or another button, to the browser', () => {
        cameFrom(`${location.origin}/admin/orders?page=3`);
        header();
        const link = screen.getByRole('link', { name: 'Back to orders' });

        fireEvent.click(link, { ctrlKey: true });
        fireEvent.click(link, { metaKey: true });
        fireEvent.click(link, { shiftKey: true });
        fireEvent.click(link, { button: 1 });

        expect(back).not.toHaveBeenCalled();
        expect(routerVisit).not.toHaveBeenCalled();
    });

    it('takes a breadcrumb above the page back the same way', () => {
        cameFrom(`${location.origin}/admin/orders?search=rahim`);
        render(
            <Breadcrumbs
                breadcrumbs={[
                    { title: 'Orders', href: '/admin/orders' },
                    { title: 'ORD-1001', href: '/admin/orders/01J0ORDER' },
                ]}
            />,
        );

        fireEvent.click(screen.getByRole('link', { name: 'Orders' }));

        expect(back).toHaveBeenCalledTimes(1);
        expect(linkVisit).not.toHaveBeenCalled();
        // The page itself is named, not linked.
        expect(
            screen.queryByRole('link', { name: 'ORD-1001' }),
        ).not.toBeInTheDocument();
    });
});
