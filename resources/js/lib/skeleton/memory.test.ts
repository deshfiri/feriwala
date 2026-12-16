// @vitest-environment jsdom

import { beforeEach, describe, expect, it } from 'vitest';
import {
    fetchShipped,
    forgetAll,
    knowRoutes,
    panelOf,
    patternOf,
    recall,
    remember,
    shipWith,
    traceFor,
    widthStep,
} from './memory';
import type { Trace } from './trace';

const trace = (name: string): Trace => ({ heads: [name], pieces: [[0]] });
const at = (width: number) => {
    Object.defineProperty(window, 'innerWidth', {
        value: width,
        configurable: true,
    });
};
const url = (path: string) => new URL(path, 'https://banij.test');

describe('remembering what screens look like', () => {
    beforeEach(() => {
        forgetAll();
        at(1440);
    });

    it('treats every record of a collection as one kind of screen', () => {
        expect(patternOf('/admin/orders/01J8Z3K4M5N6P7Q8R9S0T1V2W3/edit')).toBe(
            '/admin/orders/:id/edit',
        );
        expect(patternOf('/admin/products/42')).toBe('/admin/products/:id');
        expect(patternOf('/admin/products/')).toBe('/admin/products');
    });

    it('knows an address with a name in it from a page of that address', () => {
        expect(patternOf('/catalog/soft-pillow')).toBe('/catalog/soft-pillow');
        knowRoutes(['/catalog/:product', '/catalog/mine', '/support']);

        expect(patternOf('/catalog/soft-pillow')).toBe('/catalog/:id');
        expect(patternOf('/catalog/mine')).toBe('/catalog/mine');
        expect(patternOf('/support/new')).toBe('/support/new');
    });

    it('counts widths as the stylesheet does', () => {
        expect([390, 640, 768, 1024, 1280, 1536].map(widthStep)).toEqual([
            0, 1, 2, 3, 4, 5,
        ]);
    });

    it('uses the nearest width, but never a table for a list of cards', () => {
        remember('/orders', trace('computer'));
        at(1100);
        expect(recall('/orders')?.heads).toEqual(['computer']);
        at(390);
        expect(recall('/orders')).toBeNull();
        remember('/orders', trace('phone'));
        expect(recall('/orders')?.heads).toEqual(['phone']);
    });

    it('prefers the very page, then its kind, then what was shipped, then nothing', async () => {
        shipWith({
            partner: async () => ({
                default: {
                    routes: ['/orders/:order', '/customers'],
                    heads: ['shipped'],
                    screens: { '/orders/:order': { table: [[0]] } },
                },
            }),
        });

        // Asked for on the spot when it is not here yet.
        expect((await traceFor(url('/orders/42')))?.heads).toEqual(['shipped']);
        // Not shipped for this screen: nothing is better than a guess.
        expect(await traceFor(url('/customers'))).toBeNull();

        // Remembered before the routes came, or after: the same kind.
        remember('/orders/:id', trace('kind'));
        expect((await traceFor(url('/orders/42')))?.heads).toEqual(['kind']);

        remember('/orders/42?tab=money', trace('page'), false);
        expect((await traceFor(url('/orders/42?tab=money')))?.heads).toEqual([
            'page',
        ]);
        expect((await traceFor(url('/orders/43')))?.heads).toEqual(['kind']);
    });

    it('unpacks the files as they ship', async () => {
        // node's own, where a test's document has none.
        const { gzipSync } = await import('node:zlib');
        const shipped = {
            routes: ['/vendor/offers/:offer'],
            heads: ['packed'],
            screens: { '/vendor/offers/:offer': { table: [[0]] } },
        };

        shipWith({
            vendor: async () => ({
                default: {
                    gzip: gzipSync(JSON.stringify(shipped)).toString('base64'),
                },
            }),
        });
        await fetchShipped('vendor');

        expect((await traceFor(url('/vendor/offers/OF-1')))?.heads).toEqual([
            'packed',
        ]);
    });

    it('knows which panel a screen belongs to', () => {
        expect(panelOf('/admin/orders')).toBe('admin');
        expect(panelOf('/vendor')).toBe('vendor');
        expect(panelOf('/vendors-list')).toBe('partner');
        expect(panelOf('/orders')).toBe('partner');
    });
});
