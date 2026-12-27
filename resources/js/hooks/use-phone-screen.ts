import { useSyncExternalStore } from 'react';

/** A phone's screen: under Tailwind's `sm`, written the same way. */
const PHONE_QUERY = '(width < 40rem)';

function subscribe(onChange: () => void): () => void {
    if (typeof window.matchMedia !== 'function') {
        return () => {};
    }

    const query = window.matchMedia(PHONE_QUERY);
    query.addEventListener('change', onChange);

    return () => query.removeEventListener('change', onChange);
}

function onPhone(): boolean {
    return (
        typeof window.matchMedia === 'function' &&
        window.matchMedia(PHONE_QUERY).matches
    );
}

/**
 * True on a phone's screen (under Tailwind's `sm`, 640px).
 *
 * For the few things measured or placed another way there. Prefer plain CSS
 * breakpoints wherever the markup is the same.
 */
export function usePhoneScreen(): boolean {
    return useSyncExternalStore(subscribe, onPhone, () => false);
}
