import type { Errors } from '@inertiajs/core';
import { useEffect } from 'react';
import { toast } from 'sonner';

/** When each message was last shown, so one error never stacks up. */
const shown = new Map<string, number>();

/** The same message again within this long is the same error. */
const SAME_ERROR_MS = 2000;

function show(message: string): void {
    const now = Date.now();

    if (now - (shown.get(message) ?? 0) < SAME_ERROR_MS) {
        return;
    }

    shown.set(message, now);
    toast.error(message);
}

/**
 * Says the same refusal again when the same mistake is made again. The field's
 * message has not changed, so on its own nothing would happen at all, and a
 * second wrong password looked as if the button did not work.
 */
export function repeatErrorToasts(errors: Errors): void {
    Object.values(errors)
        .flat()
        .filter((message) => shown.has(message))
        .forEach(show);
}

/**
 * Shows an error as a notification, never as text in the page: every error,
 * from a form field or an action, appears in the same place. The same
 * message from several fields or components at once shows once.
 */
export function useErrorToast(message?: string | null): void {
    useEffect(() => {
        if (message) {
            show(message);
        }
    }, [message]);
}
