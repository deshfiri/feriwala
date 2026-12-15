import { describe, expect, it } from 'vitest';
import { passkeyErrorMessage } from './passkey-error';

const t = (key: string) => `translated:${key}`;

const named = (name: string, message: string) =>
    Object.assign(new Error(message), { name });

describe('passkeyErrorMessage', () => {
    it("says what the browser itself answered in the person's language", () => {
        expect(
            passkeyErrorMessage(
                named('UserCancelledError', 'The passkey was cancelled.'),
                t,
            ),
        ).toBe('translated:security.passkeys.cancelled');
        expect(
            passkeyErrorMessage(named('PasskeyExistsError', 'Already.'), t),
        ).toBe('translated:security.passkeys.exists');
    });

    it("passes on the server's message, which arrives translated", () => {
        expect(passkeyErrorMessage(named('PasskeyError', 'এই পাসকী…'), t)).toBe(
            'এই পাসকী…',
        );
    });

    it('has nothing to say when nothing went wrong', () => {
        expect(passkeyErrorMessage(null, t)).toBeNull();
    });
});
