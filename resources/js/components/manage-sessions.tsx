import { router } from '@inertiajs/react';
import { useState } from 'react';
import { ChevronDown, Monitor, Smartphone } from '@/components/icons';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import ConfirmButton from '@/components/confirm/confirm-button';
import ConfirmDialog from '@/components/forms/confirm-dialog';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';

export type AuthenticatedSession = {
    id: string;
    device: string;
    ip_address: string | null;
    last_active_diff: string;
    last_active_iso: string;
    signed_in_iso: string | null;
    is_current: boolean;
    ended: boolean;
    ended_reason: string | null;
};

export type Props = {
    sessions?: AuthenticatedSession[];
};

/**
 * Where this account is signed in, and how to end any of it (§6).
 *
 * The list is the security control, not decoration: somebody who suspects their
 * password has been taken needs to see the sessions they did not start and end
 * them without waiting for support. Sessions that have already finished stay on
 * the list because "was that me last Tuesday?" is a question about one of those.
 */
/** How many devices show before Show all: the rest are a press away. */
const FIRST_SHOWN = 5;

const looksLikePhone = (device: string) =>
    /iphone|ipad|android|mobile/i.test(device);

export default function ManageSessions({ sessions = [] }: Props) {
    const { t } = useTranslation();
    const [pending, setPending] = useState<string | null>(null);
    const [showAll, setShowAll] = useState(false);

    const others = sessions.filter(
        (session) => !session.is_current && !session.ended,
    );

    const endedLabel = (reason: string | null) =>
        t(`security.sessions.ended.${reason ?? 'unknown'}`);

    const signOut = (id: string) => {
        setPending(id);

        router.delete(SecurityController.destroySession.url(id), {
            preserveScroll: true,
            onFinish: () => setPending(null),
        });
    };

    const signOutOthers = () => {
        setPending('all');

        router.delete(SecurityController.destroyOtherSessions.url(), {
            preserveScroll: true,
            onFinish: () => setPending(null),
        });
    };

    /*
     * This device first, then the others still signed in, then the ones that
     * have ended, each in the order the server gives (latest first).
     */
    const ordered = [
        ...sessions.filter((session) => session.is_current),
        ...others,
        ...sessions.filter((session) => !session.is_current && session.ended),
    ];
    const shown = showAll ? ordered : ordered.slice(0, FIRST_SHOWN);
    const active = sessions.filter((session) => !session.ended).length;

    return (
        <SectionCard
            title={t('security.sessions.title')}
            badge={
                sessions.length > 0 && (
                    <StatusPill
                        tone="neutral"
                        label={t('security.sessions.active', { count: active })}
                    />
                )
            }
            contentClassName="p-0"
            actions={
                others.length > 0 && (
                    <ConfirmDialog
                        trigger={
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={pending !== null}
                                className="text-danger hover:text-danger"
                            >
                                {t('security.sessions.sign_out_others')}
                            </Button>
                        }
                        title={t('security.sessions.sign_out_others_title')}
                        description={t(
                            'security.sessions.sign_out_others_description',
                        )}
                        summary={others
                            .map((session) => session.device)
                            .join(', ')}
                        confirmLabel={t('security.sessions.sign_out_others')}
                        onConfirm={signOutOthers}
                        processing={pending === 'all'}
                        destructive
                    />
                )
            }
        >
            {sessions.length === 0 ? (
                <p className="text-muted-foreground p-6 text-center text-sm">
                    {t('security.sessions.empty')}
                </p>
            ) : (
                <ul className="divide-y" data-test="sessions-list">
                    {shown.map((session) => {
                        const Icon = looksLikePhone(session.device)
                            ? Smartphone
                            : Monitor;

                        return (
                            <li
                                key={session.id}
                                className="flex items-center justify-between gap-3 px-4 py-3 sm:px-5"
                            >
                                <div className="flex min-w-0 items-center gap-3">
                                    <span
                                        aria-hidden="true"
                                        className="bg-muted text-muted-foreground flex size-9 shrink-0 items-center justify-center rounded-lg"
                                    >
                                        <Icon className="size-4" />
                                    </span>

                                    <div className="min-w-0">
                                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <p className="truncate text-sm font-medium">
                                                {session.device}
                                            </p>
                                            {session.is_current && (
                                                <StatusPill
                                                    tone="success"
                                                    label={t(
                                                        'security.sessions.current',
                                                    )}
                                                />
                                            )}
                                        </div>
                                        <p className="text-muted-foreground text-sm sm:truncate">
                                            {session.ip_address ??
                                                t(
                                                    'security.sessions.unknown_address',
                                                )}
                                            {' · '}
                                            {session.ended
                                                ? endedLabel(
                                                      session.ended_reason,
                                                  )
                                                : t(
                                                      'security.sessions.last_active',
                                                      {
                                                          when: session.last_active_diff,
                                                      },
                                                  )}
                                        </p>
                                    </div>
                                </div>

                                {!session.is_current && !session.ended && (
                                    <ConfirmButton
                                        variant="ghost"
                                        size="sm"
                                        className="text-danger hover:bg-danger-subtle hover:text-danger shrink-0"
                                        disabled={pending !== null}
                                        onClick={() => signOut(session.id)}
                                    >
                                        {t('security.sessions.sign_out')}
                                    </ConfirmButton>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}

            {ordered.length > FIRST_SHOWN && (
                <div className="border-t px-4 py-2 sm:px-5">
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="w-full"
                        aria-expanded={showAll}
                        onClick={() => setShowAll(!showAll)}
                    >
                        {showAll
                            ? t('security.sessions.show_fewer')
                            : t('security.sessions.show_all', {
                                  count: ordered.length,
                              })}
                        <ChevronDown
                            className={showAll ? 'rotate-180' : undefined}
                        />
                    </Button>
                </div>
            )}
        </SectionCard>
    );
}
