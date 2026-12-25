// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { barMenu, useBarMenuFocus } from './header-bar';

/**
 * A bar menu closing gives focus back to its button without scrolling the page
 * (found 2026-12-17: closing the bell or the account menu sent the page back
 * towards its top, the page's scroll padding making the browser "reveal" a
 * button already in view).
 */
function BarMenu() {
    const focus = useBarMenuFocus<HTMLButtonElement>();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button ref={focus.trigger} type="button">
                    Notifications
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent onCloseAutoFocus={focus.onCloseAutoFocus}>
                <DropdownMenuItem>A new device signed in</DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

afterEach(() => vi.restoreAllMocks());

describe('a bar menu closing', () => {
    it('gives focus back to its button without scrolling the page', async () => {
        const focus = vi.spyOn(HTMLElement.prototype, 'focus');
        render(<BarMenu />);
        const button = screen.getByRole('button', { name: 'Notifications' });

        fireEvent.pointerDown(button, { button: 0, ctrlKey: false });
        await screen.findByRole('menu');
        fireEvent.keyDown(screen.getByRole('menu'), { key: 'Escape' });

        await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
        await waitFor(() => expect(document.activeElement).toBe(button));

        const toButton = focus.mock.instances.findIndex(
            (element) => element === button,
        );

        expect(toButton).toBeGreaterThanOrEqual(0);
        expect(focus.mock.calls[toButton]).toEqual([{ preventScroll: true }]);
    });
});

/** A bar menu as the bar draws it: one of several, opened without a sheet. */
function NamedBarMenu({ name, item }: { name: string; item: string }) {
    const focus = useBarMenuFocus<HTMLButtonElement>();

    return (
        <DropdownMenu {...barMenu}>
            <DropdownMenuTrigger asChild>
                <button ref={focus.trigger} type="button">
                    {name}
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent onCloseAutoFocus={focus.onCloseAutoFocus}>
                <DropdownMenuItem>{item}</DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * One press from one bar menu to the next opens the next, and the first does
 * not take focus back from it (2026-12-24: the new menu shut at once, and the
 * first button's hint flashed).
 */
describe('a press on another bar menu while one is open', () => {
    it('opens that menu and leaves focus in it', async () => {
        render(
            <>
                <NamedBarMenu name="Language" item="English" />
                <NamedBarMenu name="Notifications" item="A new device" />
            </>,
        );
        const language = screen.getByRole('button', { name: 'Language' });
        const bell = screen.getByRole('button', { name: 'Notifications' });

        fireEvent.pointerDown(language, { button: 0, ctrlKey: false });
        await screen.findByText('English');

        fireEvent.pointerDown(bell, { button: 0, ctrlKey: false });
        await screen.findByText('A new device');
        await waitFor(() => expect(screen.queryByText('English')).toBeNull());

        expect(screen.getByText('A new device')).toBeTruthy();
        expect(document.activeElement).not.toBe(language);
    });
});
