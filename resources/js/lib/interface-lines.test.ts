import { afterEach, describe, expect, it } from 'vitest';
import { keepLines, keepLinesOfResponse, linesOf } from '@/lib/interface-lines';

const english = { common: { save: 'Save' } };
const bangla = { common: { save: 'সংরক্ষণ' } };
const page = (translations: unknown, more: object = {}) => ({
    component: 'orders/index',
    props: { translations, orders: [1, 2], ...more },
});

afterEach(() => {
    keepLines(page({}));
});

describe('the lines of the interface, kept in one place', () => {
    it('takes them out of the page that brought them', () => {
        const kept = keepLines(page(english));

        expect(kept.props.translations).toBe('kept');
        expect(kept.props.orders).toEqual([1, 2]);
        expect(linesOf(kept.props)).toBe(english);
    });

    it('leaves something in their place, so the server is not asked again', () => {
        // Inertia asks the server to leave out only what the page still holds.
        expect(keepLines(page(english)).props.translations).toBeDefined();
    });

    it('gives a later page, which was sent none, the same lines', () => {
        keepLines(page(english));

        expect(linesOf({ translations: 'kept' })).toBe(english);
        expect(linesOf({})).toBe(english);
        expect(linesOf(undefined)).toBe(english);
    });

    it('takes the lines of another language when they come', () => {
        keepLines(page(english));
        keepLines(page(bangla));

        expect(linesOf({ translations: 'kept' })).toBe(bangla);
    });

    it('keeps the lines it has when a page brings none', () => {
        keepLines(page(english));

        const later = page('kept');

        expect(keepLines(later)).toBe(later);
        expect(linesOf(later.props)).toBe(english);
    });

    it('reads a page that still holds its own, as on the server', () => {
        expect(linesOf({ translations: bangla })).toBe(bangla);
    });
});

describe('an answer from the server', () => {
    const answer = (data: unknown) => ({ status: 200, data });

    it('has its lines taken out before Inertia reads it', () => {
        const taken = keepLinesOfResponse(
            answer(JSON.stringify(page(english))),
        );

        expect(JSON.parse(taken.data as string).props).toEqual({
            translations: 'kept',
            orders: [1, 2],
        });
        expect(taken.status).toBe(200);
        expect(linesOf(undefined)).toEqual(english);
    });

    it('is left as it is when it brings no lines', () => {
        const plain = answer(JSON.stringify(page('kept')));

        expect(keepLinesOfResponse(plain)).toBe(plain);
    });

    it('is left as it is when it is not a page', () => {
        for (const data of [
            '<html>"translations":{</html>',
            new Blob(),
            null,
            { translations: {} },
        ]) {
            const other = answer(data);

            expect(keepLinesOfResponse(other)).toBe(other);
        }
    });
});
