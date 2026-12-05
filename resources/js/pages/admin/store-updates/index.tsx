import { Head, router } from '@inertiajs/react';
import {
    ArrowUpCircle,
    CheckCircle2,
    MonitorSmartphone,
    PowerOff,
    Store,
    Wrench,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import StoreUpdateProgress, {
    ago,
    type StoreUpdateRow,
} from '@/components/store-update-progress';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import {
    autoUpdate,
    change,
    index,
    push,
    release as releaseRoute,
    store,
    withdraw,
} from '@/routes/admin/store-updates';
import type { Column, Paginator } from '@/types';
import CodeButton from './code-button';

/** A refusal said out loud: a button that seems to do nothing is worse. */
const sayRefusal = (errors: Record<string, string>) => {
    const message = Object.values(errors)[0];

    if (message) {
        toast.error(message);
    }
};

type Release = {
    id: string;
    version: string;
    notes: string | null;
    status: 'receiving' | 'ready' | 'released' | 'withdrawn';
    status_label: string;
    size_mb: number;
    ready_at: string | null;
    stores: number;
};

type Newest = Release & {
    released_at: string | null;
    released_by: string | null;
    tried: boolean;
    behind: number;
    auto: number;
    can_release: boolean;
};

type Rollout = {
    id: string;
    kind: 'push' | 'release' | 'partner';
    kind_label: string;
    version: string;
    status: string;
    status_label: string;
    tone: StatusTone;
    is_open: boolean;
    stopped_because: string | null;
    started_by: string | null;
    started_at: string;
    finished_at: string | null;
    tally: {
        total: number;
        waiting: number;
        at_work: number;
        updated: number;
        trouble: number;
        other: number;
    };
    working: { store: string; what: string }[];
};

type StoreRow = {
    id: string;
    name: string;
    partner: string;
    address: string | null;
    version: string | null;
    php: string | null;
    /** What its hosting lacks to update itself, in words, or null. */
    needs?: string | null;
    seen_at: string | null;
    behind: boolean;
    auto_update: boolean;
    update:
        | (StoreUpdateRow & { can_try_again: boolean; can_go_back: boolean })
        | null;
};

type Props = {
    /** Whether Banij holds the key that proves versions genuine. */
    set_up: boolean;
    health: {
        scheduler_quiet: boolean;
        worker_quiet: boolean;
        scheduler_seen: string | null;
        worker_seen: string | null;
    };
    newest: Newest | null;
    released: string | null;
    releases: Release[];
    rollouts: { open: Rollout[]; recent: Rollout[] };
    counts: {
        stores: number;
        current: number;
        behind: number;
        without_updater: number;
        auto_off: number;
    };
    stores: Paginator<StoreRow>;
    filters: { search: string | null; show: string | null };
    can: { manage: boolean };
};

const LIVE = ['rollouts', 'stores', 'counts', 'health', 'newest', 'releases'];

/**
 * Admin → Websites → Store updates (D49, D51): the newest storefront version,
 * trying it on chosen stores, releasing it to every store, what is updating
 * now, and where each store stands.
 */
export default function StoreUpdates(props: Props) {
    const { t, locale } = useTranslation();
    const { rollouts, newest, can, counts, health } = props;

    // Watched while anything is at work, and only then.
    const watching =
        rollouts.open.length > 0 ||
        props.stores.data.some((row) => row.update?.is_open);

    useEffect(() => {
        if (!watching) {
            return;
        }

        const timer = window.setInterval(
            () => router.reload({ only: LIVE }),
            5_000,
        );

        return () => window.clearInterval(timer);
    }, [watching]);

    return (
        <>
            <Head title={t('store_updates.title')} />

            <PageContainer>
                <PageHeader title={t('store_updates.title')} />

                {!props.set_up && (
                    <Notice
                        tone="warning"
                        title={t('store_updates.not_set_up')}
                    >
                        {t('store_updates.not_set_up_hint')}
                    </Notice>
                )}
                {health.scheduler_quiet && (
                    <Notice
                        tone="danger"
                        title={t('store_updates.health.scheduler_title')}
                    >
                        {t('store_updates.health.scheduler_hint')}{' '}
                        {health.scheduler_seen
                            ? t('store_updates.health.last_seen', {
                                  when: ago(health.scheduler_seen, locale),
                              })
                            : t('store_updates.health.never_seen')}
                    </Notice>
                )}
                {health.worker_quiet && (
                    <Notice
                        tone="danger"
                        title={t('store_updates.health.worker_title')}
                    >
                        {t('store_updates.health.worker_hint')}{' '}
                        {health.worker_seen
                            ? t('store_updates.health.last_seen', {
                                  when: ago(health.worker_seen, locale),
                              })
                            : t('store_updates.health.never_seen')}
                    </Notice>
                )}

                <StatCardGrid className="lg:grid-cols-5">
                    <StatCard
                        size="compact"
                        icon={Store}
                        label={t('store_updates.stats.stores')}
                        value={counts.stores}
                    />
                    <StatCard
                        size="compact"
                        icon={CheckCircle2}
                        tone="success"
                        label={t('store_updates.stats.current')}
                        value={counts.current}
                    />
                    <StatCard
                        size="compact"
                        icon={ArrowUpCircle}
                        tone={counts.behind > 0 ? 'warning' : 'neutral'}
                        label={t('store_updates.stats.behind')}
                        value={counts.behind}
                    />
                    <StatCard
                        size="compact"
                        icon={Wrench}
                        tone={counts.without_updater > 0 ? 'danger' : 'neutral'}
                        label={t('store_updates.stats.without_updater')}
                        value={counts.without_updater}
                    />
                    <StatCard
                        size="compact"
                        icon={PowerOff}
                        label={t('store_updates.stats.auto_off')}
                        value={counts.auto_off}
                    />
                </StatCardGrid>

                <NewestVersion
                    newest={newest}
                    released={props.released}
                    canManage={can.manage}
                />

                <Sendings rollouts={rollouts} canManage={can.manage} />

                <Stores {...props} />

                {props.releases.length > 0 && (
                    <Versions
                        releases={props.releases}
                        busy={rollouts.open.map((rollout) => rollout.version)}
                        canManage={can.manage}
                    />
                )}
            </PageContainer>
        </>
    );
}

StoreUpdates.layout = {
    breadcrumbs: [{ title: 'nav.store_updates', href: index() }],
};

function NewestVersion({
    newest,
    released,
    canManage,
}: {
    newest: Newest | null;
    released: string | null;
    canManage: boolean;
}) {
    const { t, locale } = useTranslation();

    if (!newest) {
        return (
            <SectionCard title={t('store_updates.newest')}>
                <p className="text-muted-foreground text-sm">
                    {t('store_updates.no_release')}
                </p>
            </SectionCard>
        );
    }

    const isReleased = newest.status === 'released';
    const pushBehind = canManage && newest.behind > 0 && (
        <CodeButton
            variant="outline"
            url={push.url(newest.id)}
            body={{ scope: 'behind' }}
            what={t('store_updates.confirm_push_behind', {
                version: newest.version,
            })}
            data-test="push-behind"
        >
            {t('store_updates.push_behind_button')}
        </CodeButton>
    );

    return (
        <SectionCard
            title={`${t('store_updates.newest')}: ${newest.version}`}
            description={newest.notes ?? undefined}
            actions={
                <StatusPill
                    tone={isReleased ? 'success' : 'info'}
                    label={newest.status_label}
                />
            }
        >
            <div className="space-y-4">
                <p className="text-muted-foreground text-xs">
                    {[
                        newest.ready_at &&
                            `${t('store_updates.arrived')} ${ago(newest.ready_at, locale)}`,
                        `${newest.size_mb} MB`,
                        `${t('store_updates.on_stores')}: ${newest.stores}`,
                        t('store_updates.behind_line', {
                            count: newest.behind,
                        }),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>

                {isReleased ? (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm">
                            {newest.released_at &&
                                t('store_updates.released_line', {
                                    when: ago(newest.released_at, locale),
                                    name: newest.released_by ?? '—',
                                })}
                        </p>
                        {pushBehind}
                    </div>
                ) : (
                    <ol className="grid gap-3 md:grid-cols-2">
                        <li className="bg-muted/40 space-y-2 rounded-lg border p-4">
                            <h3 className="text-sm font-semibold">
                                {t('store_updates.step_test')}
                            </h3>
                            <p className="text-muted-foreground text-sm">
                                {t('store_updates.step_test_hint')}
                            </p>
                            {pushBehind}
                        </li>
                        <li className="bg-muted/40 space-y-2 rounded-lg border p-4">
                            <h3 className="text-sm font-semibold">
                                {t('store_updates.step_release')}
                            </h3>
                            <p className="text-muted-foreground text-sm">
                                {released && !newest.can_release && newest.tried
                                    ? t('store_updates.released_newer', {
                                          version: released,
                                      })
                                    : t('store_updates.release_hint', {
                                          count: newest.auto,
                                      })}
                            </p>
                            {!newest.tried && (
                                <p className="text-warning text-sm">
                                    {t('store_updates.release_needs_test')}
                                </p>
                            )}
                            {canManage && (
                                <CodeButton
                                    url={releaseRoute.url(newest.id)}
                                    what={t('store_updates.confirm_release', {
                                        version: newest.version,
                                    })}
                                    disabled={!newest.can_release}
                                    data-test="release"
                                >
                                    {t('store_updates.release_button')}
                                </CodeButton>
                            )}
                        </li>
                    </ol>
                )}
            </div>
        </SectionCard>
    );
}

function Sendings({
    rollouts,
    canManage,
}: {
    rollouts: Props['rollouts'];
    canManage: boolean;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard title={t('store_updates.sendings')}>
            <div className="space-y-4">
                {rollouts.open.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('store_updates.no_sendings')}
                    </p>
                ) : (
                    <ul className="space-y-3">
                        {rollouts.open.map((rollout) => (
                            <li key={rollout.id}>
                                <Sending
                                    rollout={rollout}
                                    canManage={canManage}
                                />
                            </li>
                        ))}
                    </ul>
                )}

                {rollouts.recent.length > 0 && (
                    <div className="space-y-2">
                        <h3 className="text-muted-foreground text-xs font-semibold tracking-wide uppercase">
                            {t('store_updates.recent')}
                        </h3>
                        <ul className="divide-y rounded-lg border">
                            {rollouts.recent.map((rollout) => (
                                <li key={rollout.id} className="px-4 py-3">
                                    <Sending
                                        rollout={rollout}
                                        canManage={canManage}
                                        compact
                                    />
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </SectionCard>
    );
}

function Sending({
    rollout,
    canManage,
    compact = false,
}: {
    rollout: Rollout;
    canManage: boolean;
    compact?: boolean;
}) {
    const { t, locale } = useTranslation();
    const changeUrl = change.url(rollout.id);
    const { tally } = rollout;
    const done = tally.total - tally.waiting - tally.at_work;
    const parts = (['waiting', 'at_work', 'trouble', 'other'] as const)
        .filter((part) => tally[part] > 0)
        .map((part) => t(`store_updates.tally.${part}`, { n: tally[part] }));

    return (
        <div
            className={
                compact ? 'space-y-2' : 'space-y-3 rounded-lg border p-4'
            }
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2 text-sm">
                    <StatusPill tone="neutral" label={rollout.kind_label} />
                    <span className="font-medium tabular-nums">
                        {rollout.version}
                    </span>
                    <span className="text-muted-foreground tabular-nums">
                        {t('store_updates.tally_line', {
                            updated: tally.updated,
                            total: tally.total,
                        })}
                        {parts.length > 0 && ` · ${parts.join(' · ')}`}
                    </span>
                </div>
                <StatusPill tone={rollout.tone} label={rollout.status_label} />
            </div>

            <div
                role="progressbar"
                aria-label={`${rollout.kind_label} ${rollout.version}`}
                aria-valuemin={0}
                aria-valuemax={tally.total}
                aria-valuenow={done}
                className="bg-muted flex h-2 overflow-hidden rounded-full"
            >
                {(
                    [
                        ['updated', 'bg-success'],
                        ['trouble', 'bg-danger'],
                        ['other', 'bg-warning'],
                        ['at_work', 'bg-info animate-pulse'],
                    ] as const
                ).map(([part, colour]) => (
                    <span
                        key={part}
                        className={`${colour} h-full`}
                        style={{
                            width: `${tally.total === 0 ? 0 : (tally[part] / tally.total) * 100}%`,
                        }}
                    />
                ))}
            </div>

            {!compact && rollout.status === 'stopped' && (
                <Notice tone="danger" inset>
                    {t('store_updates.stopped_hint')}
                </Notice>
            )}

            {!compact && rollout.working.length > 0 && (
                <ul className="space-y-1 text-sm">
                    {rollout.working.map((now) => (
                        <li key={now.store} className="flex gap-2">
                            <span className="text-muted-foreground">
                                {t('store_updates.working_now')}:
                            </span>
                            <span className="font-medium">{now.store}</span>
                            <span className="text-muted-foreground">
                                — {now.what}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-muted-foreground text-xs">
                    {[
                        rollout.started_by &&
                            t('store_updates.started_by', {
                                name: rollout.started_by,
                            }),
                        t('store_updates.started_at', {
                            when: ago(rollout.started_at, locale),
                        }),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>

                {canManage &&
                    rollout.kind !== 'partner' &&
                    rollout.status !== 'going_back' && (
                        <div className="flex flex-wrap gap-2">
                            {['paused', 'stopped'].includes(rollout.status) && (
                                <CodeButton
                                    size="sm"
                                    url={changeUrl}
                                    body={{ action: 'resume' }}
                                    what={t('store_updates.confirm_resume')}
                                >
                                    {t('store_updates.resume')}
                                </CodeButton>
                            )}
                            {['running', 'testing'].includes(
                                rollout.status,
                            ) && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            changeUrl,
                                            { action: 'pause' },
                                            {
                                                preserveScroll: true,
                                                onError: sayRefusal,
                                            },
                                        )
                                    }
                                >
                                    {t('store_updates.pause')}
                                </Button>
                            )}
                            {rollout.is_open && (
                                <ConfirmButton
                                    size="sm"
                                    variant="outline"
                                    confirm={{
                                        description: t(
                                            rollout.kind === 'release'
                                                ? 'store_updates.confirm_end_release'
                                                : 'store_updates.confirm_end',
                                        ),
                                    }}
                                    onClick={() =>
                                        router.post(
                                            changeUrl,
                                            { action: 'end' },
                                            {
                                                preserveScroll: true,
                                                onError: sayRefusal,
                                            },
                                        )
                                    }
                                >
                                    {t('store_updates.end')}
                                </ConfirmButton>
                            )}
                            {(rollout.is_open || rollout.status === 'done') &&
                                tally.updated > 0 && (
                                    <CodeButton
                                        size="sm"
                                        variant="outline"
                                        url={changeUrl}
                                        body={{ action: 'go_back' }}
                                        what={t(
                                            'store_updates.confirm_go_back',
                                        )}
                                    >
                                        {t('store_updates.go_back_all')}
                                    </CodeButton>
                                )}
                        </div>
                    )}
            </div>
        </div>
    );
}

function Stores({ stores, filters, newest, can }: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['stores', 'filters'] });
    const [selected, setSelected] = useState<Set<string | number>>(
        () => new Set(),
    );
    const clear = () => setSelected(new Set());

    const name = (row: StoreRow) => (
        <div className="text-sm">
            <div className="font-medium">{row.name}</div>
            <div className="text-muted-foreground text-xs">
                {[row.partner, row.address].filter(Boolean).join(' · ')}
            </div>
        </div>
    );
    const version = (row: StoreRow) =>
        row.version ? (
            <div className="space-y-1 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium tabular-nums">
                        {row.version}
                    </span>
                    {newest &&
                        (row.behind ? (
                            <StatusPill
                                tone="warning"
                                label={t('store_updates.behind_badge')}
                            />
                        ) : (
                            <StatusPill
                                tone="success"
                                label={t('store_updates.current_badge')}
                            />
                        ))}
                </div>
                {row.seen_at && (
                    <div className="text-muted-foreground text-xs">
                        {t('store_updates.seen', {
                            when: ago(row.seen_at, locale),
                        })}
                        {row.php && ` · PHP ${row.php}`}
                    </div>
                )}
                {row.needs && (
                    <div className="text-warning text-xs font-medium">
                        {t('store_updates.needs_title', { what: row.needs })}
                    </div>
                )}
            </div>
        ) : (
            <StatusPill tone="danger" label={t('store_updates.no_version')} />
        );
    const auto = (row: StoreRow) => (
        <StatusPill
            tone={row.auto_update ? 'success' : 'neutral'}
            label={t(
                row.auto_update
                    ? 'store_updates.auto_on'
                    : 'store_updates.auto_off',
            )}
        />
    );
    const result = (row: StoreRow) =>
        row.update ? (
            <StoreUpdateProgress update={row.update} withKind />
        ) : (
            <span className="text-muted-foreground text-sm">—</span>
        );
    const actions = (row: StoreRow) =>
        can.manage && (
            <div className="flex justify-end gap-1">
                {newest &&
                    row.behind &&
                    !row.update?.is_open &&
                    !row.update?.can_try_again && (
                        <CodeButton
                            size="sm"
                            variant="ghost"
                            url={push.url(newest.id)}
                            body={{ scope: 'chosen', websites: [row.id] }}
                            what={t('store_updates.confirm_update_store', {
                                store: row.name,
                                version: newest.version,
                            })}
                        >
                            {t('store_updates.update_store')}
                        </CodeButton>
                    )}
                {row.update?.can_try_again && (
                    <CodeButton
                        size="sm"
                        variant="ghost"
                        url={store.url(row.update.id)}
                        body={{ action: 'try_again' }}
                        what={t('store_updates.confirm_store', {
                            store: row.name,
                        })}
                    >
                        {t('store_updates.try_again')}
                    </CodeButton>
                )}
                {row.update?.can_go_back && (
                    <CodeButton
                        size="sm"
                        variant="ghost"
                        url={store.url(row.update.id)}
                        body={{ action: 'go_back' }}
                        what={t('store_updates.confirm_store', {
                            store: row.name,
                        })}
                    >
                        {t('store_updates.go_back')}
                    </CodeButton>
                )}
            </div>
        );

    const columns: Column<StoreRow>[] = [
        { key: 'store', header: t('store_updates.columns.store'), cell: name },
        {
            key: 'version',
            header: t('store_updates.columns.version'),
            cell: version,
        },
        { key: 'auto', header: t('store_updates.columns.auto'), cell: auto },
        {
            key: 'last_update',
            header: t('store_updates.columns.last_update'),
            cell: result,
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: actions,
        },
    ];

    const chosen = () => [...selected].map(String);

    return (
        <DataTable
            columns={columns}
            paginator={stores}
            rowKey={(row) => row.id}
            caption={t('store_updates.stores')}
            searchPlaceholder={t('store_updates.search')}
            onlyReload={['stores', 'filters']}
            selection={
                can.manage ? { selected, onChange: setSelected } : undefined
            }
            bulkActions={() => (
                <>
                    {newest && (
                        <CodeButton
                            size="sm"
                            url={push.url(newest.id)}
                            body={{ scope: 'chosen', websites: chosen() }}
                            what={t('store_updates.confirm_push_selected', {
                                count: selected.size,
                                version: newest.version,
                            })}
                            onDone={clear}
                            data-test="push-selected"
                        >
                            {t('store_updates.push_selected', {
                                version: newest.version,
                            })}
                        </CodeButton>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            router.post(
                                autoUpdate.url(),
                                { enabled: true, websites: chosen() },
                                {
                                    preserveScroll: true,
                                    onSuccess: clear,
                                    onError: sayRefusal,
                                },
                            )
                        }
                    >
                        {t('store_updates.auto_turn_on')}
                    </Button>
                    <ConfirmButton
                        size="sm"
                        variant="outline"
                        confirm={{
                            description: t('store_updates.confirm_auto_off'),
                        }}
                        onClick={() =>
                            router.post(
                                autoUpdate.url(),
                                { enabled: false, websites: chosen() },
                                {
                                    preserveScroll: true,
                                    onSuccess: clear,
                                    onError: sayRefusal,
                                },
                            )
                        }
                    >
                        {t('store_updates.auto_turn_off')}
                    </ConfirmButton>
                </>
            )}
            filters={
                <NativeSelect
                    size="sm"
                    aria-label={t('store_updates.columns.last_update')}
                    value={filters.show ?? ''}
                    onChange={(event) =>
                        setFilter('show', event.target.value || undefined)
                    }
                    className="w-52"
                >
                    <option value="">{t('store_updates.shows.all')}</option>
                    {(
                        [
                            'behind',
                            'current',
                            'manual',
                            'working',
                            'trouble',
                            'auto_off',
                        ] as const
                    ).map((show) => (
                        <option key={show} value={show}>
                            {t(`store_updates.shows.${show}`)}
                        </option>
                    ))}
                </NativeSelect>
            }
            renderCard={(row) => (
                <div className="space-y-2">
                    <div className="flex items-start justify-between gap-3">
                        {name(row)}
                        {auto(row)}
                    </div>
                    {version(row)}
                    <div className="flex flex-wrap items-end justify-between gap-2">
                        {result(row)}
                        {actions(row)}
                    </div>
                </div>
            )}
            emptyState={
                <EmptyState
                    icon={MonitorSmartphone}
                    title={t('store_updates.empty')}
                />
            }
        />
    );
}

function Versions({
    releases,
    busy,
    canManage,
}: {
    releases: Release[];
    busy: string[];
    canManage: boolean;
}) {
    const { t, locale } = useTranslation();
    const tone = (status: Release['status']): StatusTone =>
        status === 'released'
            ? 'success'
            : status === 'ready' || status === 'receiving'
              ? 'info'
              : 'neutral';

    return (
        <SectionCard title={t('store_updates.releases')} contentClassName="p-0">
            <ul className="divide-y">
                {releases.map((release) => (
                    <li
                        key={release.id}
                        className="flex flex-wrap items-center justify-between gap-3 px-5 py-3"
                    >
                        <div className="min-w-0 text-sm">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-medium tabular-nums">
                                    {release.version}
                                </span>
                                <StatusPill
                                    tone={tone(release.status)}
                                    label={release.status_label}
                                />
                            </div>
                            {release.notes && (
                                <p className="mt-0.5 break-words">
                                    {release.notes}
                                </p>
                            )}
                            <p className="text-muted-foreground text-xs">
                                {[
                                    release.ready_at &&
                                        `${t('store_updates.arrived')} ${ago(release.ready_at, locale)}`,
                                    `${release.size_mb} MB`,
                                    `${t('store_updates.on_stores')}: ${release.stores}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                        </div>
                        {canManage &&
                            ['ready', 'released'].includes(release.status) &&
                            !busy.includes(release.version) && (
                                <ConfirmButton
                                    size="sm"
                                    variant="ghost"
                                    confirm={{
                                        description: t(
                                            'store_updates.withdraw_confirm',
                                        ),
                                    }}
                                    onClick={() =>
                                        router.post(
                                            withdraw.url(release.id),
                                            {},
                                            {
                                                preserveScroll: true,
                                                onError: sayRefusal,
                                            },
                                        )
                                    }
                                >
                                    {t('store_updates.withdraw')}
                                </ConfirmButton>
                            )}
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}
