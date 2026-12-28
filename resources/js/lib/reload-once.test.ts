import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchedAhead, startReloadingOnMissingCode } from '@/lib/reload-once';

/** A browser that keeps what listens to it, and counts how often it reloads. */
function browser() {
    const kept = new Map<string, string>();
    const listeners = new Map<string, (event: Event) => void>();
    const reload = vi.fn();

    vi.stubGlobal('window', {
        addEventListener: (name: string, listener: (event: Event) => void) =>
            listeners.set(name, listener),
        sessionStorage: {
            getItem: (key: string) => kept.get(key) ?? null,
            setItem: (key: string, value: string) => kept.set(key, value),
        },
        location: { reload },
    });

    const codeIsGone = () => {
        const event = new Event('vite:preloadError', { cancelable: true });
        listeners.get('vite:preloadError')?.(event);

        return event;
    };

    return { codeIsGone, reload };
}

afterEach(() => vi.unstubAllGlobals());

describe('a page whose code is gone since the last deploy', () => {
    it('is loaded again once, and not a second time right after', () => {
        const { codeIsGone, reload } = browser();
        startReloadingOnMissingCode();

        expect(codeIsGone().defaultPrevented).toBe(true);
        expect(reload).toHaveBeenCalledTimes(1);

        // Still gone after loading again: the error is shown, not another reload.
        expect(codeIsGone().defaultPrevented).toBe(false);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('does not reload for code fetched ahead: whatever is typed here stays', () => {
        const { codeIsGone, reload } = browser();
        startReloadingOnMissingCode();

        fetchedAhead.begins('orders/index');
        expect(codeIsGone().defaultPrevented).toBe(false);
        expect(reload).not.toHaveBeenCalled();

        // Its answer is in, so the page is being opened: now it matters.
        fetchedAhead.ends('orders/index');
        codeIsGone();
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('leaves the page server alone, which has no window', () => {
        vi.stubGlobal('window', undefined);

        expect(() => startReloadingOnMissingCode()).not.toThrow();
    });
});
