import { Head, router } from '@inertiajs/react';
import { MonitorSmartphone } from 'lucide-react';
import { useEffect, useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import {
    change,
    index,
    send,
    store,
    test,
    withdraw,
} from '@/routes/admin/store-updates';
import type { Column, Paginator } from '@/types';
import CodeButton from './code-button';

type Release = {
    id: string;
    version: string;
    notes: string | null;
    status: 'receiving' | 'ready' | 'withdrawn';
    status_label: string;
    size_mb: number;
    ready_at: string | null;
    stores: number;
};

type Rollout = {
    id: string;
    version: string;
    status: string;
    status_label: string;
    tone: StatusTone;
    is_open: boolean;
    current_group: number;
    test_store: string | null;
    test_passed: boolean;
    sent_by: string | null;
    groups: {
        number: number;
        total: number;
        updated: number;
        trouble: number;
        open: number;
    }[];
};

type StoreRow = {
    id: string;
    name: string;
    partner: string;
    version: string | null;
    seen_at: string | null;
    update: {
        id: number;
        status_label: string;
        tone: StatusTone;
        reason: string | null;
        detail: string | null;
        group: number;
        can_try_again: boolean;
        can_go_back: boolean;
    } | null;
};

type Props = {
    /** Whether Banij holds the key that proves versions genuine. */
    set_up: boolean;
    release: Release | null;
    releases: Release[];
    rollout: Rollout | null;
    counts: { stores: number; ready: number; without_updater: number };
    stores: Paginator<StoreRow>;
    filters: { search: string | null; status: string | null };
    statuses: { value: string; label: string }[];
    test_stores: { value: string; label: string }[];
    can: { manage: boolean };
};

/**
 * Admin → Websites → Store updates (D49): the newest storefront version, sending
 * it to the test store and then to every store, and how it went at each.
 */
export default function StoreUpdates(props: Props) {
    const { t } = useTranslation();
    const { rollout, release, can, counts } = props;

    // Watched while stores are at work, and only then: also when sending begins
    // on a page that is already open.
    const watching = rollout?.is_open ?? false;

    useEffect(() => {
        if (!watching) {
            return;
        }

        const timer = window.setInterval(
            () => router.reload({ only: ['rollout', 'stores', 'counts'] }),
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

                <dl className="grid gap-3 sm:grid-cols-3">
                    {(
                        [
                            ['stores_count', counts.stores],
                            ['ready_count', counts.ready],
                            ['manual_count', counts.without_updater],
                        ] as const
                    ).map(([name, value]) => (
                        <div
                            key={name}
                            className="bg-card rounded-xl border px-4 py-3"
                        >
                            <dt className="text-muted-foreground text-xs">
                                {t(`store_updates.${name}`)}
                            </dt>
                            <dd className="text-xl font-semibold tabular-nums">
                                {value}
                            </dd>
                        </div>
                    ))}
                </dl>

                {rollout && <Sending rollout={rollout} can={can} />}

                {!rollout?.is_open && (
                    <NextVersion
                        release={release}
                        stores={props.test_stores}
                        canManage={can.manage}
                        alreadySent={rollout?.version === release?.version}
                    />
                )}

                <Stores {...props} />

                {props.releases.length > 0 && (
                    <Versions
                        releases={props.releases}
                        open={rollout?.is_open ? rollout.version : null}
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

function Sending({ rollout, can }: { rollout: Rollout; can: Props['can'] }) {
    const { t } = useTranslation();
    const changeUrl = change.url(rollout.id);
    const name = (group: number) =>
        group === 0
            ? t('store_updates.group_test')
            : t('store_updates.group', { number: group });

    return (
        <SectionCard
            title={t('store_updates.progress', { version: rollout.version })}
            actions={
                <StatusPill tone={rollout.tone} label={rollout.status_label} />
            }
        >
            <div className="space-y-4">
                {rollout.status === 'stopped' && (
                    <Notice tone="danger" inset>
                        {t('store_updates.stopped_hint')}
                    </Notice>
                )}
                {rollout.status === 'testing' && rollout.test_passed && (
                    <Notice tone="success" inset>
                        {t('store_updates.send_hint')}
                    </Notice>
                )}

                <ul className="space-y-3">
                    {rollout.groups.map((group) => (
                        <li key={group.number}>
                            <div className="flex flex-wrap justify-between gap-2 text-sm">
                                <span className="font-medium">
                                    {name(group.number)}
                                    {group.number === 0 && rollout.test_store
                                        ? `: ${rollout.test_store}`
                                        : ''}
                                </span>
                                <span className="text-muted-foreground tabular-nums">
                                    {t('store_updates.group_line', {
                                        updated: group.updated,
                                        total: group.total,
                                    })}
                                    {group.trouble > 0 &&
                                        ` · ${t('store_updates.group_trouble', { n: group.trouble })}`}
                                </span>
                            </div>
                            <div
                                role="progressbar"
                                aria-label={name(group.number)}
                                aria-valuemin={0}
                                aria-valuemax={group.total}
                                aria-valuenow={group.total - group.open}
                                className="bg-muted mt-1.5 flex h-2 overflow-hidden rounded-full"
                            >
                                <span
                                    className="bg-success h-full"
                                    style={{
                                        width: `${(group.updated / group.total) * 100}%`,
                                    }}
                                />
                                <span
                                    className="bg-warning h-full"
                                    style={{
                                        width: `${((group.total - group.open - group.updated) / group.total) * 100}%`,
                                    }}
                                />
                            </div>
                        </li>
                    ))}
                </ul>

                {rollout.sent_by && (
                    <p className="text-muted-foreground text-xs">
                        {t('store_updates.sent_by', { name: rollout.sent_by })}
                    </p>
                )}

                {can.manage && rollout.status !== 'going_back' && (
                    <div className="flex flex-wrap gap-2">
                        {rollout.status === 'testing' &&
                            rollout.test_passed && (
                                <CodeButton
                                    url={send.url(rollout.id)}
                                    what={t('store_updates.confirm_send')}
                                    data-test="send-to-all"
                                >
                                    {t('store_updates.send_button')}
                                </CodeButton>
                            )}
                        {['paused', 'stopped'].includes(rollout.status) && (
                            <CodeButton
                                url={changeUrl}
                                body={{ action: 'resume' }}
                                what={t('store_updates.confirm_resume')}
                            >
                                {t('store_updates.resume')}
                            </CodeButton>
                        )}
                        {rollout.status === 'running' && (
                            <ConfirmButton
                                variant="outline"
                                confirm={{ destructive: false }}
                                onClick={() =>
                                    router.post(
                                        changeUrl,
                                        { action: 'pause' },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {t('store_updates.pause')}
                            </ConfirmButton>
                        )}
                        {rollout.is_open && (
                            <ConfirmButton
                                variant="outline"
                                confirm={{
                                    description: t('store_updates.confirm_end'),
                                }}
                                onClick={() =>
                                    router.post(
                                        changeUrl,
                                        { action: 'end' },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {t('store_updates.end')}
                            </ConfirmButton>
                        )}
                        {(rollout.is_open || rollout.status === 'done') &&
                            rollout.groups.some(
                                (group) => group.updated > 0,
                            ) && (
                                <CodeButton
                                    variant="outline"
                                    url={changeUrl}
                                    body={{ action: 'go_back' }}
                                    what={t('store_updates.confirm_go_back')}
                                >
                                    {t('store_updates.go_back_all')}
                                </CodeButton>
                            )}
                    </div>
                )}
            </div>
        </SectionCard>
    );
}

function NextVersion({
    release,
    stores,
    canManage,
    alreadySent,
}: {
    release: Release | null;
    stores: Props['test_stores'];
    canManage: boolean;
    alreadySent: boolean;
}) {
    const { t } = useTranslation();
    const [website, setWebsite] = useState(stores[0]?.value ?? '');

    if (!release) {
        return (
            <SectionCard title={t('store_updates.newest')}>
                <p className="text-muted-foreground text-sm">
                    {t('store_updates.no_release')}
                </p>
            </SectionCard>
        );
    }

    if (alreadySent && stores.length === 0) {
        return null;
    }

    return (
        <SectionCard
            title={`${t('store_updates.newest')}: ${release.version}`}
            description={release.notes ?? undefined}
        >
            {stores.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('store_updates.no_test_stores')}
                </p>
            ) : (
                canManage && (
                    <div className="space-y-3">
                        <h3 className="text-sm font-semibold">
                            {t('store_updates.test_title')}
                        </h3>
                        <div className="flex flex-wrap items-end gap-3">
                            <FormField
                                label={t('store_updates.test_store')}
                                className="w-full sm:w-80"
                            >
                                {(field) => (
                                    <NativeSelect
                                        {...field}
                                        value={website}
                                        onChange={(event) =>
                                            setWebsite(event.target.value)
                                        }
                                    >
                                        {stores.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                )}
                            </FormField>
                            <CodeButton
                                url={test.url(release.id)}
                                body={{ website }}
                                what={t('store_updates.confirm_test', {
                                    store:
                                        stores.find(
                                            (option) =>
                                                option.value === website,
                                        )?.label ?? '',
                                })}
                                data-test="update-test-store"
                            >
                                {t('store_updates.test_button')}
                            </CodeButton>
                        </div>
                    </div>
                )
            )}
        </SectionCard>
    );
}

function Stores({ stores, filters, statuses, can }: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['stores', 'filters'] });

    const name = (row: StoreRow) => (
        <div className="text-sm">
            <div className="font-medium">{row.name}</div>
            <div className="text-muted-foreground text-xs">{row.partner}</div>
        </div>
    );
    const version = (row: StoreRow) =>
        row.version ? (
            <div className="text-sm">
                <div className="tabular-nums">{row.version}</div>
                {row.seen_at && (
                    <div className="text-muted-foreground text-xs">
                        {t('store_updates.seen', {
                            when: new Date(row.seen_at).toLocaleString(locale),
                        })}
                    </div>
                )}
            </div>
        ) : (
            <span className="text-muted-foreground text-sm">
                {t('store_updates.no_version')}
            </span>
        );
    const result = (row: StoreRow) =>
        row.update ? (
            <div className="space-y-1">
                <StatusPill
                    tone={row.update.tone}
                    label={row.update.status_label}
                />
                {row.update.reason && (
                    <div className="text-muted-foreground max-w-72 text-xs break-words whitespace-normal">
                        {[row.update.reason, row.update.detail]
                            .filter(Boolean)
                            .join(': ')}
                    </div>
                )}
            </div>
        ) : (
            <span className="text-muted-foreground text-sm">—</span>
        );
    const actions = (row: StoreRow) =>
        can.manage &&
        row.update && (
            <div className="flex justify-end gap-1">
                {row.update.can_try_again && (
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
                {row.update.can_go_back && (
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
        {
            key: 'store',
            header: t('store_updates.columns.store'),
            cell: name,
        },
        {
            key: 'version',
            header: t('store_updates.columns.version'),
            cell: version,
        },
        {
            key: 'result',
            header: t('store_updates.columns.result'),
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

    return (
        <DataTable
            columns={columns}
            paginator={stores}
            rowKey={(row) => row.id}
            caption={t('store_updates.stores')}
            searchPlaceholder={t('store_updates.search')}
            onlyReload={['stores', 'filters']}
            filters={
                <NativeSelect
                    size="sm"
                    aria-label={t('store_updates.columns.result')}
                    value={filters.status ?? ''}
                    onChange={(event) =>
                        setFilter('status', event.target.value || undefined)
                    }
                    className="w-48"
                >
                    <option value="">{t('store_updates.all_statuses')}</option>
                    {statuses.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </NativeSelect>
            }
            renderCard={(row) => (
                <div className="space-y-2">
                    <div className="flex items-start justify-between gap-3">
                        {name(row)}
                        {version(row)}
                    </div>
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
    open,
    canManage,
}: {
    releases: Release[];
    open: string | null;
    canManage: boolean;
}) {
    const { t, locale } = useTranslation();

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
                                    tone={
                                        release.status === 'ready'
                                            ? 'success'
                                            : release.status === 'receiving'
                                              ? 'info'
                                              : 'neutral'
                                    }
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
                                        `${t('store_updates.arrived')} ${new Date(release.ready_at).toLocaleString(locale)}`,
                                    `${release.size_mb} MB`,
                                    `${t('store_updates.on_stores')}: ${release.stores}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                        </div>
                        {canManage &&
                            release.status === 'ready' &&
                            release.version !== open && (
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
                                            { preserveScroll: true },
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
