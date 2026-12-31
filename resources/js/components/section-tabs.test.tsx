// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SectionTabs, { SectionTabPanel } from './section-tabs';

const { finish } = vi.hoisted(() => ({ finish: { current: () => {} } }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ component: '', url: '/' }),
    router: {
        on: (
            _name: string,
            listener: (event: { detail: { visit: object } }) => void,
        ) => {
            finish.current = () => listener({ detail: { visit: {} } });

            return () => {};
        },
    },
}));

const animate = vi.fn();

/** Tabs whose content the server sends: `active` changes when it has answered. */
function AnsweredTabs({ active }: { active: string }) {
    return (
        <>
            <SectionTabs
                items={[
                    { key: 'details', label: 'Details' },
                    { key: 'prices', label: 'Prices' },
                ]}
                active={active}
                onChange={() => {}}
            />
            <SectionTabPanel tab={active} active={active}>
                {active} panel
            </SectionTabPanel>
        </>
    );
}

const isLit = (name: string) =>
    screen.getByRole('tab', { name }).getAttribute('aria-selected') === 'true';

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

    it('lights the tab from the press on, and raises its panel when it is there', () => {
        const { rerender } = render(<AnsweredTabs active="details" />);

        fireEvent.click(screen.getByRole('tab', { name: 'Prices' }));
        expect(isLit('Prices')).toBe(true);
        expect(animate).not.toHaveBeenCalled();

        rerender(<AnsweredTabs active="prices" />);
        expect(animate).toHaveBeenCalledTimes(1);
        expect(animate.mock.contexts[0]).toBe(screen.getByRole('tabpanel'));

        // Back in the browser shows the first one again, as the page says.
        rerender(<AnsweredTabs active="details" />);
        expect(isLit('Details')).toBe(true);
        expect(animate).toHaveBeenCalledTimes(1);
    });

    it('lights the tab shown again when the other could not be opened', () => {
        render(<AnsweredTabs active="details" />);

        fireEvent.click(screen.getByRole('tab', { name: 'Prices' }));
        act(() => finish.current());

        expect(isLit('Details')).toBe(true);
    });

    it('is no tab panel on a page that shows no tabs', () => {
        render(
            <SectionTabPanel tab="details" active="details" alone>
                Only part
            </SectionTabPanel>,
        );

        expect(screen.getByText('Only part')).toBeTruthy();
        expect(screen.queryByRole('tabpanel')).toBeNull();
    });
});
