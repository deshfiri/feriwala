// @vitest-environment jsdom

import { afterEach, describe, expect, it, vi } from 'vitest';
import { keepLines, linesOf, withLinesOf } from '@/lib/interface-lines';

const english = { common: { save: 'Save' } };
const page = (translations: unknown) => ({
    component: 'auth/login',
    props: { translations, name: 'Banij' },
});
const address = '/interface-lines/translations-en-0123456789abcdef';
const answer = (body: unknown, ok = true) =>
    ({ ok, json: () => Promise.resolve(body) }) as Response;

afterEach(() => {
    keepLines(page({}));
    vi.useRealTimers();
    vi.restoreAllMocks();
    document.cookie = 'banij_lines=; path=/; max-age=0';
});

/**
 * A page loaded afresh carries the address of its lines, not the lines
 * (LinesOutsidePage.php, 2026-12-25): they were 96% of it.
 */
describe('the first page of a visit', () => {
    it('fetches its lines from their address and keeps them', async () => {
        const fetchLines = vi.fn().mockResolvedValue(answer(english));

        const ready = await withLinesOf(page(address), fetchLines);

        expect(fetchLines).toHaveBeenCalledWith(address, {
            credentials: 'same-origin',
        });
        expect(ready.props.translations).toBe('kept');
        expect(ready.props.name).toBe('Banij');
        expect(linesOf(undefined)).toEqual(english);
    });

    it('takes the lines a page still carries itself, fetching nothing', async () => {
        const fetchLines = vi.fn();

        const ready = await withLinesOf(page(english), fetchLines);

        expect(fetchLines).not.toHaveBeenCalled();
        expect(ready.props.translations).toBe('kept');
        expect(linesOf(undefined)).toEqual(english);
    });

    it('tries again when the address does not answer at first', async () => {
        vi.useFakeTimers();
        const fetchLines = vi
            .fn()
            .mockRejectedValueOnce(new TypeError('offline'))
            .mockResolvedValue(answer(english));

        const ready = withLinesOf(page(address), fetchLines);
        await vi.advanceTimersByTimeAsync(400);

        expect((await ready).props.translations).toBe('kept');
        expect(fetchLines).toHaveBeenCalledTimes(2);
    });

    it('loads the page again carrying its lines when the address never answers', async () => {
        vi.useFakeTimers();
        const reload = vi.fn();
        vi.spyOn(window, 'location', 'get').mockReturnValue({
            reload,
        } as unknown as Location);
        const fetchLines = vi.fn().mockResolvedValue(answer(null, false));

        void withLinesOf(page(address), fetchLines);
        await vi.advanceTimersByTimeAsync(3000);

        expect(fetchLines).toHaveBeenCalledTimes(3);
        expect(document.cookie).toContain('banij_lines=inline');
        expect(reload).toHaveBeenCalledOnce();
    });
});
