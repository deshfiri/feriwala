// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { SidebarProvider, useSidebar } from '@/components/ui/sidebar';
import { TooltipProvider } from '@/components/ui/tooltip';
import SidebarToggle from './sidebar-toggle';

const screenSize = vi.hoisted(() => ({ mobile: false }));

vi.mock('@/hooks/use-mobile', () => ({
    useIsMobile: () => screenSize.mobile,
}));
vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

function Rail() {
    const { state, openMobile } = useSidebar();

    return <output>{`${state} ${openMobile ? 'out' : 'in'}`}</output>;
}

const show = () =>
    render(
        <TooltipProvider>
            <SidebarProvider>
                <SidebarToggle />
                <Rail />
            </SidebarProvider>
        </TooltipProvider>,
    );
const button = () => screen.getByRole('button', { name: 'nav.toggle_sidebar' });
const drawn = (name: string) => button().querySelector(`.lucide-${name}`);

describe("the top bar's menu button", () => {
    beforeEach(() => {
        screenSize.mobile = false;
    });
    afterEach(cleanup);

    it('folds the rail and opens it again, its arrow pointing the way it will go', () => {
        show();
        expect(drawn('panel-left-close')).toHaveClass('size-5', 'lg:size-4.5');
        expect(drawn('panel-left-open')).toBeNull();

        fireEvent.click(button());
        expect(screen.getByRole('status')).toHaveTextContent('collapsed in');
        expect(drawn('panel-left-open')).not.toBeNull();
        expect(drawn('panel-left-close')).toBeNull();

        fireEvent.click(button());
        expect(screen.getByRole('status')).toHaveTextContent('expanded in');
        expect(drawn('panel-left-close')).not.toBeNull();
    });

    it('is the three-line menu below the computer size, and slides the menu out', () => {
        screenSize.mobile = true;
        show();

        expect(drawn('menu')).toHaveClass('lg:hidden');
        expect(drawn('panel-left-close')).toHaveClass('hidden', 'lg:block');

        fireEvent.click(button());
        expect(screen.getByRole('status')).toHaveTextContent('expanded out');
    });
});
