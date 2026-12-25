// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SectionTabs, { SectionTabPanel } from './section-tabs';

const animate = vi.fn();

function Tabs() {
    const [active, setActive] = useState('details');

    return (
        <>
            <SectionTabs
                items={[
                    { key: 'details', label: 'Details' },
                    { key: 'prices', label: 'Prices' },
                ]}
                active={active}
                onChange={setActive}
            />
            <SectionTabPanel tab="details" active={active}>
                Details panel
            </SectionTabPanel>
            <SectionTabPanel tab="prices" active={active}>
                Prices panel
            </SectionTabPanel>
        </>
    );
}

beforeEach(() => {
    Element.prototype.animate = animate as never;
    Element.prototype.scrollTo = vi.fn() as never;
    window.matchMedia = vi.fn().mockReturnValue({
        matches: false,
    }) as unknown as typeof window.matchMedia;
});

afterEach(() => {
    cleanup();
    animate.mockReset();
});

/**
 * A tab's panel rises into place when its tab is chosen, as a page does
 * (owner, 2026-12-25: "make the tabs switching smooth like this").
 */
describe('switching tabs', () => {
    it('leaves the panel shown when the page opens still', () => {
        render(<Tabs />);

        expect(animate).not.toHaveBeenCalled();
    });

    it('raises the panel of the tab chosen', () => {
        render(<Tabs />);

        fireEvent.click(screen.getByRole('tab', { name: 'Prices' }));

        expect(screen.getByText('Prices panel')).toBeTruthy();
        expect(animate).toHaveBeenCalledTimes(1);
        expect(animate.mock.contexts[0]).toBe(screen.getByRole('tabpanel'));
    });
});
