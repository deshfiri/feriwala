import type { HTMLAttributes } from 'react';
import { useErrorToast } from '@/hooks/use-error-toast';

/**
 * An error for a field or an action, shown as a notification rather than as
 * text in the page (Banij's rule: errors appear in one place). The message
 * stays in the page for screen readers only, and the field it belongs to
 * keeps its red border (`aria-invalid`).
 */
export default function InputError({
    message,
    ...props
}: HTMLAttributes<HTMLParagraphElement> & { message?: string }) {
    useErrorToast(message);

    return message ? (
        <p {...props} className="sr-only" role="status">
            {message}
        </p>
    ) : null;
}
