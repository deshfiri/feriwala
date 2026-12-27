// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    Sidebar,
    SidebarContent,
    SidebarMenuButton,
    SidebarProvider,
    SidebarTrigger,
} from '@/components/ui/sidebar';
import { TooltipProvider } from '@/components/ui/tooltip';

vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => true }));

describe('the slide-out menu', () => {
    afterEach(cleanup);

    beforeEach(() => {
        render(
            <TooltipProvider delayDuration={0}><SidebarProvider>
                <SidebarTrigger />
                <Sidebar>
                    <SidebarContent>
                        <SidebarMenuButton tooltip="Products">
                            Products
                        </SidebarMenuButton>
                    </SidebarContent>
                </Sidebar>
            </SidebarProvider></TooltipProvider>,
        );
    });

    it('closes on the first Esc, with no hidden hint in the way', async () => {
        fireEvent.click(screen.getByRole('button'));
        const first = await screen.findByRole('button', { name: 'Products' });
        fireEvent.focus(first);
        expect(screen.queryByRole('tooltip')).toBeNull();

        fireEvent.keyDown(first, { key: 'Escape' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });
});
