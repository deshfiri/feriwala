// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useBarMenuFocus } from './header-bar';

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
