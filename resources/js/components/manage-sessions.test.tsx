// @vitest-environment jsdom

import { act, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    router: { delete: vi.fn() },
    usePage: () => ({ props: { translations: {} } }),
}));

const { default: ManageSessions } = await import('./manage-sessions');

const manageSessionsRow = (
    id: string,
    extra: Record<string, unknown> = {},
) => ({
    id,
    device: `Device ${id}`,
    ip_address: '127.0.0.1',
    last_active_diff: '1 minute ago',
    last_active_iso: '2026-12-27T00:00:00Z',
    signed_in_iso: null,
    is_current: false,
    ended: false,
    ended_reason: null,
    ...extra,
});

/**
 * Where you are signed in (Settings, 2026-12-27): this device first, the
 * others still signed in after it, the ended ones last, five at a time.
 */
describe('the devices card', () => {
    it('puts this device first, shows five, and the rest on Show all', () => {
        const sessions = [
            manageSessionsRow('ended', {
                ended: true,
                ended_reason: 'signed_out',
            }),
            ...['a', 'b', 'c', 'd', 'e'].map((id) => manageSessionsRow(id)),
            manageSessionsRow('here', { is_current: true }),
        ];

        render(<ManageSessions sessions={sessions} />);

        const devices = () =>
            screen.getByRole('list').querySelectorAll('li p.font-medium');
        const names = () => [...devices()].map((node) => node.textContent);

        expect(names()).toEqual([
            'Device here',
            'Device a',
            'Device b',
            'Device c',
            'Device d',
        ]);

        act(() => {
            screen
                .getByRole('button', { name: /security.sessions.show_all/ })
                .click();
        });

        expect(names()).toHaveLength(7);
        expect(names().at(-1)).toBe('Device ended');
    });

    it('offers no Show all when everything fits', () => {
        render(
            <ManageSessions
                sessions={[manageSessionsRow('here', { is_current: true })]}
            />,
        );

        expect(
            screen.queryByRole('button', {
                name: /security.sessions.show_all/,
            }),
        ).toBeNull();
    });
});
