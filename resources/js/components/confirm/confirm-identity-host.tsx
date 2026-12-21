import { HttpResponseError } from '@inertiajs/core';
import { http, progress } from '@inertiajs/react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type FormEvent,
} from 'react';
import { LogoImage } from '@/components/app-logo-icon';
import ConfirmPasswordFields from '@/components/confirm/confirm-password-fields';
import { PasskeyVerifyButton } from '@/components/passkey-verify';
import { translatorOf, type Translate } from '@/hooks/use-translation';
import AuthFrame from '@/layouts/auth/auth-frame';
import { confirmThrough, shownProps, type Whose } from '@/lib/confirm-in-place';
import { linesOf } from '@/lib/interface-lines';
import { signInPortals } from '@/lib/sign-in-portal';

// Partners and staff confirm at one address; a Vendor has their own.
const pagesOf = (whose: Whose) =>
    signInPortals[whose === 'supplier' ? 'supplier' : 'partner'];

/** Why the password was not taken, or null when their session is over. */
function refusal(error: unknown, t: Translate): string | null {
    if (!(error instanceof HttpResponseError)) {
        return t('errors.kinds.network.reason');
    }

    const { status, data, headers } = error.response;

    if (status === 401 || status === 419) {
        return null;
    }

    if (status === 429) {
        return t('auth.throttle', { seconds: headers['retry-after'] ?? '60' });
    }

    try {
        const said = JSON.parse(data) as {
            message?: string;
            errors?: { password?: string[] };
        };

        return (
            said.errors?.password?.[0] ??
            said.message ??
            t('errors.kinds.server.reason')
        );
    } catch {
        return t('errors.kinds.server.reason');
    }
}

function ConfirmScreen({
    whose,
    onAnswer,
}: {
    whose: Whose;
    onAnswer: (yes: boolean) => void;
}) {
    const t = translatorOf(linesOf(undefined));
    const pages = pagesOf(whose);
    const { branding, name } = shownProps();
    const [error, setError] = useState<string>();
    const [busy, setBusy] = useState(false);
    const title = t('auth.confirm.title');

    // The tab says where the person is, and then again where they were.
    useEffect(() => {
        const before = document.title;

        document.title = `${title} - ${name ?? 'Banij'}`;

        return () => {
            document.title = before;
        };
    }, [title, name]);

    // Nothing is loading while it waits for a person.
    useEffect(() => {
        progress.hide();

        return () => progress.reveal(true);
    }, []);

    const send = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const form = event.currentTarget;
        const password = new FormData(form).get('password');

        setBusy(true);
        setError(undefined);

        try {
            const { action, method } = pages.confirmPassword();

            await http.getClient().request({
                method,
                url: action,
                data: { password },
                headers: { Accept: 'application/json' },
            });
            onAnswer(true);
        } catch (failure) {
            const why = refusal(failure, t);

            // Signed out meanwhile: what was being done says so, and how to sign in.
            if (why === null) {
                onAnswer(true);

                return;
            }

            form.reset();
            setError(why);
            setBusy(false);
        }
    };

    return (
        <AuthFrame
            title={title}
            description={t('auth.confirm.description')}
            titleAs={DialogPrimitive.Title}
            descriptionAs={DialogPrimitive.Description}
            logo={
                <div className="mb-1 flex h-10 items-center justify-center">
                    <LogoImage
                        url={branding?.logo_url}
                        name={name}
                        className="h-10 w-auto max-w-56"
                    />
                </div>
            }
            foot={
                <div className="flex justify-center border-t pt-6">
                    <button
                        type="button"
                        onClick={() => onAnswer(false)}
                        className="text-muted-foreground hover:text-foreground focus-visible:ring-ring rounded-sm text-sm underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-none"
                    >
                        {t('auth.confirm.go_back')}
                    </button>
                </div>
            }
        >
            <div>
                <PasskeyVerifyButton
                    routes={pages.confirmPasskey}
                    label={t('auth.confirm.passkey')}
                    loadingLabel={t('auth.confirm.passkey_loading')}
                    separator={t('auth.confirm.separator')}
                    t={t}
                    onVerified={() => onAnswer(true)}
                />

                <form onSubmit={send}>
                    <ConfirmPasswordFields
                        t={t}
                        id="confirm-identity-password"
                        error={error}
                        processing={busy}
                    />
                </form>
            </div>
        </AuthFrame>
    );
}

/** How long the browser is given to say it went back a step. */
const STEP_BACK_MS = 500;

/**
 * The confirmation page, for somebody in the middle of something (D91): the same
 * page as `auth/confirm-password`, drawn over theirs, which stays as it is
 * underneath — what they typed, the window they had open, where they had
 * scrolled. Once confirmed it is gone, and what they were doing finishes.
 *
 * It is a step in the browser's history of its own, so Back, a phone's too,
 * returns to what they were doing instead of leaving it.
 *
 * Mounted once beside the page (app.tsx), so it outlives any page and has no
 * page to read its words from.
 */
export default function ConfirmIdentityHost() {
    const [asked, setAsked] = useState<{ whose: Whose; id: number } | null>(
        null,
    );
    const answer = useRef<((yes: boolean) => void) | null>(null);
    const undone = useRef<(() => void) | null>(null);

    const give = useCallback((yes: boolean) => {
        const say = answer.current;

        if (say === null) {
            return;
        }

        // Answered once; the step is undone first, for the answer may open a page.
        answer.current = null;
        let gone = false;
        const leave = () => {
            if (!gone) {
                gone = true;
                undone.current = null;
                setAsked(null);
                say(yes);
            }
        };

        undone.current = leave;
        window.setTimeout(leave, STEP_BACK_MS);
        window.history.back();
    }, []);

    useEffect(() => {
        // Heard before Inertia, which would open the page underneath afresh.
        const onStep = (event: PopStateEvent) => {
            if (undone.current !== null) {
                event.stopImmediatePropagation();
                undone.current();
            } else if (answer.current !== null) {
                event.stopImmediatePropagation();
                const say = answer.current;

                answer.current = null;
                setAsked(null);
                say(false);
            }
        };

        return confirmThrough((whose) => {
            const answered = new Promise<boolean>((resolve) => {
                answer.current = resolve;
            });

            window.history.pushState(window.history.state, '');
            setAsked((last) => ({ whose, id: (last?.id ?? 0) + 1 }));

            return { answer: answered, close: () => give(false) };
        }, onStep);
    }, [give]);

    return (
        <DialogPrimitive.Root open={asked !== null}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Content
                    className="bg-background fixed inset-0 z-50 overflow-y-auto outline-none"
                    onEscapeKeyDown={(event) => event.preventDefault()}
                    // Ready to type in, where it would begin on the passkey.
                    onOpenAutoFocus={(event) => {
                        event.preventDefault();
                        (event.currentTarget as HTMLElement | null)
                            ?.querySelector<HTMLInputElement>(
                                'input[name=password]',
                            )
                            ?.focus();
                    }}
                >
                    {asked && (
                        <ConfirmScreen
                            key={asked.id}
                            whose={asked.whose}
                            onAnswer={give}
                        />
                    )}
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
