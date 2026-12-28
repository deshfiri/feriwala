// @vitest-environment jsdom

import { beforeEach, describe, expect, it } from 'vitest';
import {
    fetchShipped,
    forgetAll,
    knowRoutes,
    pageAt,
    panelOf,
    patternOf,
    recall,
    remember,
    rememberLead,
    rememberScreen,
    screenOf,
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

        await rememberScreen(url('/orders/42?tab=money'), trace('page'));
        expect((await traceFor(url('/orders/42?tab=money')))?.heads).toEqual([
            'page',
        ]);
        expect((await traceFor(url('/orders/43')))?.heads).toEqual(['kind']);
    });

    it('keeps the tabs of one page apart, and falls back on the page itself', async () => {
        expect(screenOf(url('/admin/orders/42?tab=money&page=2'))).toBe(
            '/admin/orders/:id?tab=money',
        );
        // A search, an id, a date: no look of its own, and nothing of anybody's.
        expect(screenOf(url('/orders?search=Rahim&view=01J8Z3K4M5'))).toBe(
            '/orders',
        );

        await rememberScreen(url('/orders/42'), trace('first tab'));
        await rememberScreen(url('/orders/42?tab=money'), trace('money'));

        const drawn = async (path: string) =>
            (await traceFor(url(path)))?.heads[0];

        expect(await drawn('/orders/43')).toBe('first tab');
        expect(await drawn('/orders/43?tab=money')).toBe('money');
        expect(await drawn('/orders/43?tab=notes')).toBe('first tab');
    });

    it('never lets a searched list stand for the list itself', async () => {
        // The only one known so far: better than nothing.
        await rememberScreen(url('/customers?search=x'), trace('empty'));
        expect((await traceFor(url('/customers')))?.heads).toEqual(['empty']);

        await rememberScreen(url('/customers'), trace('full'));
        await rememberScreen(url('/customers?search=x'), trace('empty'));
        expect((await traceFor(url('/customers')))?.heads).toEqual(['full']);
        expect((await traceFor(url('/customers?search=x')))?.heads).toEqual([
            'empty',
        ]);
    });

    it('draws the page an address leads to, for as long as it leads there', async () => {
        const site = url('/admin/websites/7');

        await rememberScreen(
            url('/admin/websites/7/integration'),
            trace('banij link'),
        );
        expect(await traceFor(url('/admin/websites/8'))).toBeNull();

        rememberLead(site, url('/admin/websites/7/integration'));
        expect((await traceFor(url('/admin/websites/8')))?.heads).toEqual([
            'banij link',
        ]);

        // Now it opens a page of its own.
        rememberLead(site, site);
        await rememberScreen(site, trace('own'));
        expect((await traceFor(url('/admin/websites/8')))?.heads).toEqual([
            'own',
        ]);
    });

    it('draws the parts of a website each as itself, and what a shipped address leads to', async () => {
        shipWith({
            partner: async () => ({
                default: {
                    routes: [
                        '/websites/:website',
                        '/websites/:website/settings/design',
                        '/websites/:website/settings/social',
                    ],
                    heads: ['design', 'social'],
                    screens: {
                        '/websites/:website/settings/design': { table: [[0]] },
                        '/websites/:website/settings/social': { table: [[1]] },
                    },
                    leads: {
                        '/websites/:website':
                            '/websites/:website/settings/design',
                    },
                },
            }),
        });

        const drawn = async (path: string) =>
            (await traceFor(url(path)))?.pieces;

        expect(await drawn('/websites/7/settings/design')).toEqual([[0]]);
        expect(await drawn('/websites/7/settings/social')).toEqual([[1]]);
        expect(await drawn('/websites/7')).toEqual([[0]]);

        await rememberScreen(
            url('/websites/7/settings/design'),
            trace('seen design'),
        );
        expect(await drawn('/websites/9/settings/social')).toEqual([[1]]);
    });

    it('knows which page an address opens, itself or by where it leads', async () => {
        shipWith({
            partner: async () => ({
                default: {
                    routes: [
                        '/orders/:order',
                        '/settings',
                        '/settings/profile',
                    ],
                    heads: [],
                    screens: {},
                    leads: { '/settings': '/settings/profile' },
                    pages: {
                        '/orders/:order': 'orders/show',
                        '/settings/profile': 'settings/profile',
                    },
                },
            }),
        });

        // Not here yet: nothing is known, and nothing is guessed.
        expect(pageAt('/orders/42')).toBeNull();
        await fetchShipped('partner');
        expect(pageAt('/orders/42')).toBe('orders/show');
        expect(pageAt('/settings')).toBe('settings/profile');
        expect(pageAt('/customers')).toBeNull();
    });

    it('lets go of what it remembers of a screen that was drawn anew', async () => {
        const ship = (print: string) =>
            shipWith({
                vendor: async () => ({
                    default: {
                        routes: ['/vendor/stock'],
                        heads: [`shipped ${print}`],
                        screens: { '/vendor/stock': { table: [[0]] } },
                        prints: { '/vendor/stock': print },
                    },
                }),
            });
        const stock = url('/vendor/stock');

        ship('old');
        await rememberScreen(stock, trace('as it was'));
        expect((await traceFor(url('/vendor/stock?page=2')))?.heads).toEqual([
            'as it was',
        ]);

        // A trace kept with another print is of the old design.
        remember('/vendor/stock', trace('as it was'), 'older still');
        expect((await traceFor(url('/vendor/stock?page=2')))?.heads).toEqual([
            'shipped old',
        ]);
    });

    it('fetches a panel once, however many ask for it at the same time', async () => {
        let asked = 0;

        shipWith({
            admin: async () => {
                asked++;

                return { default: { routes: [], heads: [], screens: {} } };
            },
        });
        await Promise.all([fetchShipped('admin'), fetchShipped('admin')]);
        await fetchShipped('admin');

        expect(asked).toBe(1);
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
