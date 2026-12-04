import { useEffect } from 'react';
import { toast } from 'sonner';

/** When each message was last shown, so one error never stacks up. */
const shown = new Map<string, number>();

/** The same message again within this long is the same error. */
const SAME_ERROR_MS = 2000;

/**
 * Shows an error as a notification, never as text in the page: every error,
 * from a form field or an action, appears in the same place. The same
 * message from several fields or components at once shows once.
 */
export function useErrorToast(message?: string | null): void {
    useEffect(() => {
        if (!message) {
            return;
        }

        const now = Date.now();
        const last = shown.get(message) ?? 0;

        if (now - last < SAME_ERROR_MS) {
            return;
        }

        shown.set(message, now);
        toast.error(message);
    }, [message]);
}
