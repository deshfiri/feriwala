import type { PasskeyError } from '@laravel/passkeys';

/** What the browser can answer before the server is asked, by the error's name. */
const BROWSER_ANSWERS: Record<string, string> = {
    NotSupportedError: 'security.passkeys.unsupported',
    UserCancelledError: 'security.passkeys.cancelled',
    PasskeyExistsError: 'security.passkeys.exists',
};

/**
 * A failed passkey in the person's own language. The server's messages arrive
 * translated; the browser library's are English only.
 */
export function passkeyErrorMessage(
    error: PasskeyError | null,
    t: (key: string) => string,
): string | null {
    if (!error) {
        return null;
    }

    const key = BROWSER_ANSWERS[error.name];

    return key ? t(key) : error.message;
}
