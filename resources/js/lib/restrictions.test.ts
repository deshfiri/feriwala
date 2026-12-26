import { describe, expect, it } from 'vitest';
import {
    formatRestrictionEnd,
    lockRestrictedEntries,
} from '@/lib/restrictions';
import type { NavItem } from '@/types';

const item = (title: string, url: string, items?: NavItem[]): NavItem => ({
    title,
    href: { url, method: 'get' },
    ...(items ? { items } : {}),
});

describe('lockRestrictedEntries (D137)', () => {
    const rules: Array<[string, string[]]> = [
        ['/withdrawals', ['wallet_withdrawal']],
        ['/content-library', ['content_library']],
    ];

    it('locks the restricted page, never the menu that holds it', () => {
        const [finance, library] = lockRestrictedEntries(
            [
                item('Finance', '/withdrawals', [
                    item('Wallet', '/wallet'),
                    item('Withdrawals', '/withdrawals'),
                ]),
                item('Content Library', '/content-library'),
            ],
            [{ feature: 'wallet_withdrawal', ends_at: null }],
            rules,
        );

        expect(finance.locked).toBeUndefined();
        expect(finance.items?.[0].locked).toBeUndefined();
        expect(finance.items?.[1].locked).toBe(true);
        expect(library.locked).toBeUndefined();
    });

    it('changes nothing when nothing is restricted', () => {
        const items = [item('Content Library', '/content-library')];

        expect(lockRestrictedEntries(items, [], rules)).toBe(items);
    });
});

describe('formatRestrictionEnd', () => {
    it('reads in Banij time with a capital PM', () => {
        expect(formatRestrictionEnd('2027-01-02T09:00:00Z', 'en')).toBe(
            '2 Jan 2027, 3:00 PM',
        );
    });
});
