import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import StoreUpdateProgress, {
    ago,
    type StoreUpdateRow,
} from '@/components/store-update-progress';
import ToggleSwitch from '@/components/toggle-switch';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { storeUpdate } from '@/routes/websites';
import { auto as autoRoute } from '@/routes/websites/store-update';

/** What the server says about a store's version (StoreUpdateView::forWebsite). */
export type StoreVersion = {
    connected: boolean;
    version: string | null;
    seen_at: string | null;
    /** What its hosting lacks to update itself, in words, or null. */
    needs?: string | null;
    newest: {
        version: string;
        notes: string | null;
        released_at: string | null;
    } | null;
    update_available: boolean;
    auto_update: boolean;
    update: StoreUpdateRow | null;
    can_update: boolean;
};

/**
 * A partner's own store and new storefront versions (D51): the version it runs,
 * the newest Banij has released and what changed, "Update now", whether new
 * versions go in by themselves, and how the last update went. Followed while an
 * update is under way.
 */
export default function StoreVersionCard({
    website,
    store,
    canManage,
}: {
    /** The website's public id. */
    website: string;
    store: StoreVersion;
    canManage: boolean;
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const updating = store.update?.is_open ?? false;

    useEffect(() => {
        if (!updating) {
            return;
        }

        const timer = window.setInterval(
            () => router.reload({ only: ['store_version'] }),
            5_000,
        );

        return () => window.clearInterval(timer);
    }, [updating]);

    const updateNow = () =>
        router.post(
            storeUpdate.url(website),
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => setError(undefined),
                onError: (errors) => setError(errors.store_update),
            },
        );

    const setAuto = async (enabled: boolean) => {
        if (
            !enabled &&
            !(await confirm({
                description: t('store_updates.partner.confirm_auto_off'),
            }))
        ) {
            return;
        }

        router.put(
            autoRoute.url(website),
            { enabled },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );
    };

    return (
        <SectionCard
            title={t('store_updates.partner.title')}
            description={t('store_updates.partner.description')}
            actions={
                store.version &&
                !store.update_available &&
                !updating && (
                    <StatusPill
                        tone="success"
                        label={t('store_updates.partner.up_to_date')}
                    />
                )
            }
        >
            <div className="space-y-4">
                {!store.connected ? (
                    <p className="text-muted-foreground text-sm">
                        {t('store_updates.partner.not_connected')}
                    </p>
                ) : !store.version ? (
                    <Notice tone="warning" inset>
                        {t('store_updates.partner.no_updater')}
                    </Notice>
                ) : (
                    <>
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <p className="text-sm">
                                {t('store_updates.partner.runs')}{' '}
                                <span className="font-semibold tabular-nums">
                                    {store.version}
                                </span>
                            </p>
                            {store.seen_at && (
                                <p className="text-muted-foreground text-xs">
                                    {t('store_updates.partner.seen', {
                                        when: ago(store.seen_at, locale),
                                    })}
                                </p>
                            )}
                        </div>

                        {store.needs && (
                            <Notice tone="warning" inset>
                                {t('store_updates.needs_title', {
                                    what: store.needs,
                                })}
                            </Notice>
                        )}

                        {store.update_available && store.newest && (
                            <div className="bg-muted/40 space-y-3 rounded-lg border p-4">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <p className="text-sm font-semibold">
                                        {t('store_updates.partner.available', {
                                            version: store.newest.version,
                                        })}
                                    </p>
                                    {canManage && store.can_update && (
                                        <ConfirmButton
                                            disabled={busy}
                                            confirm={{
                                                title: t(
                                                    'store_updates.partner.confirm_title',
                                                ),
                                                description: t(
                                                    'store_updates.partner.confirm_update',
                                                    {
                                                        version:
                                                            store.newest
                                                                .version,
                                                    },
                                                ),
                                                destructive: false,
                                            }}
                                            onClick={updateNow}
                                            data-test="store-update-now"
                                        >
                                            {t(
                                                'store_updates.partner.update_now',
                                            )}
                                        </ConfirmButton>
                                    )}
                                </div>
                                {store.newest.notes && (
                                    <div className="space-y-1">
                                        <p className="text-muted-foreground text-xs font-medium">
                                            {t(
                                                'store_updates.partner.whats_new',
                                            )}
                                        </p>
                                        <p className="text-sm whitespace-pre-line">
                                            {store.newest.notes}
                                        </p>
                                    </div>
                                )}
                                <InputError message={error} />
                            </div>
                        )}

                        {store.update && (
                            <div className="space-y-1.5">
                                <p className="text-muted-foreground text-xs font-medium">
                                    {updating
                                        ? t(
                                              store.update.going_back
                                                  ? 'store_updates.partner.going_back'
                                                  : 'store_updates.partner.updating',
                                              {
                                                  version:
                                                      (store.update.going_back
                                                          ? store.update
                                                                .from_version
                                                          : store.update
                                                                .version) ?? '',
                                              },
                                          )
                                        : t(
                                              'store_updates.partner.last_update',
                                          )}
                                </p>
                                <StoreUpdateProgress update={store.update} />
                            </div>
                        )}
                    </>
                )}

                {canManage && store.connected && (
                    <div className="flex items-start justify-between gap-4 border-t pt-4">
                        <div className="space-y-0.5">
                            <p className="text-sm font-medium">
                                {t('store_updates.partner.auto_title')}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                {t('store_updates.partner.auto_hint')}
                            </p>
                        </div>
                        <ToggleSwitch
                            checked={store.auto_update}
                            onCheckedChange={(next) => void setAuto(next)}
                            label={t('store_updates.partner.auto_title')}
                            busy={busy}
                        />
                    </div>
                )}
            </div>
        </SectionCard>
    );
}
