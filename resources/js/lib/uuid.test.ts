import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { uuid } from '@/lib/uuid';

/**
 * Every key that makes a request safe to send twice comes from `uuid()`.
 * `crypto.randomUUID` is missing in Safari before 15.4, and in every browser
 * on a page opened without https (Banij on a phone over the local network),
 * so a form that called it directly threw before it could send (2026-12-28:
 * eleven of them, from wallet adjustments to new damages).
 */
function sourceFiles(folder: string): string[] {
    return readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
        const path = join(folder, entry.name);

        if (entry.isDirectory()) {
            return sourceFiles(path);
        }

        return /\.tsx?$/.test(path) && !/\.test\.tsx?$/.test(path)
            ? [path]
            : [];
    });
}

describe('uuid', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('makes a version 4 UUID where the browser has no randomUUID', () => {
        vi.stubGlobal('crypto', {
            getRandomValues: (bytes: Uint8Array) => bytes.fill(171),
        });

        expect(uuid()).toMatch(
            /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
        );
    });

    it('is the only way the screens make one', () => {
        const direct = sourceFiles('resources/js').filter(
            (path) =>
                !path.endsWith(join('lib', 'uuid.ts')) &&
                readFileSync(path, 'utf8').includes('crypto.randomUUID('),
        );

        expect(direct).toEqual([]);
    });
});
