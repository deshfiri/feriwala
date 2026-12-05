import { router } from '@inertiajs/react';
import { Check, Pencil, Plus, Search } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import DeliveryZoneController from '@/actions/App/Http/Controllers/Admin/DeliveryZoneController';
import NativeSelect from '@/components/forms/native-select';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import AreaDialog from './area-dialog';
import ZoneMoveBar from './zone-move-bar';
import {
    ZONE_DOTS,
    ZonePill,
    type Names,
    type ZoneCode,
    type Zones,
} from './zones';

export type AreaRow = {
    id: number;
    key: string;
    name: Names;
    name_bn: string | null;
    district: { id: number; name: Names };
    zone: ZoneCode;
    /** Its own zone; null follows the district. */
    own_zone: ZoneCode | null;
    is_active: boolean;
    issues: string[];
    similar_to: string[];
    suggested_district: { id: number; name: string } | null;
};

type Page = {
    data: AreaRow[];
    total: number;
    page: number;
    pages: number;
    issue_counts: Record<string, number>;
};

const NO_FILTER = {
    search: '',
    district: '',
    zone: '',
    issue: '',
    status: '',
};

/**
 * Every area and its zone: found by name, district, zone or what the check
 * asks about, and moved one at a time, many at once, or everything found.
 */
export default function AreaList({
    zones,
    canEdit,
}: {
    zones: Zones;
    canEdit: boolean;
}) {
    const { t, locale } = useTranslation();
    const [filter, setFilter] = useState(NO_FILTER);
    const [pageNumber, setPageNumber] = useState(1);
    const [page, setPage] = useState<Page | null>(null);
    const [failed, setFailed] = useState(false);
    const [picked, setPicked] = useState<number[]>([]);
    const [everything, setEverything] = useState(false);
    const [moving, setMoving] = useState(false);
    const [editing, setEditing] = useState<AreaRow | 'new' | null>(null);
    const asked = useRef(0);

    const named = (names: Names) => (locale === 'bn' ? names.bn : names.en);

    const load = useCallback(async () => {
        const number = ++asked.current;
        const query = Object.fromEntries(
            Object.entries(filter).filter(([, value]) => value !== ''),
        );

        try {
            const response = await fetch(
                DeliveryZoneController.areas.url({
                    query: { ...query, page: pageNumber },
                }),
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                },
            );

            if (!response.ok) {
                throw new Error();
            }

            const found = (await response.json()) as Page;

            // A slow earlier answer never replaces a later one.
            if (number === asked.current) {
                setPage(found);
                setFailed(false);
            }
        } catch {
            if (number === asked.current) {
                setFailed(true);
            }
        }
    }, [filter, pageNumber]);

    useEffect(() => {
        const timer = window.setTimeout(() => void load(), 200);

        return () => window.clearTimeout(timer);
    }, [load]);

    const clear = () => {
        setPicked([]);
        setEverything(false);
    };

    const narrow = (change: Partial<typeof NO_FILTER>) => {
        setFilter((before) => ({ ...before, ...change }));
        setPageNumber(1);
        clear();
    };

    const send = (url: string, data: Record<string, unknown>) =>
        router.post(url, data as never, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setMoving(true),
            onFinish: () => setMoving(false),
            onSuccess: () => {
                clear();
                void load();
            },
        });

    const move = (zone: string) =>
        send(
            DeliveryZoneController.zoneAreas.url(),
            everything
                ? {
                      zone,
                      all: true,
                      filter: Object.fromEntries(
                          Object.entries(filter).filter(
                              ([, value]) => value !== '',
                          ),
                      ),
                  }
                : { zone, areas: picked },
        );

    const rows = page?.data ?? [];
    const onPage =
        rows.length > 0 && rows.every((row) => picked.includes(row.id));
    const counts = page?.issue_counts ?? zones.issues;
    const total = page?.total ?? 0;

    const select = (
        name: 'district' | 'zone' | 'issue' | 'status',
        label: string,
        options: [string, string][],
    ) => (
        <NativeSelect
            value={filter[name]}
            onChange={(event) => narrow({ [name]: event.target.value })}
            aria-label={label}
        >
            <option value="">{label}</option>
            {options.map(([value, text]) => (
                <option key={value} value={value}>
                    {text}
                </option>
            ))}
        </NativeSelect>
    );

    return (
        <SectionCard
            title={t('delivery_zones.areas.title')}
            description={t('delivery_zones.areas.description')}
            actions={
                canEdit ? (
                    <Button
                        type="button"
                        size="sm"
                        onClick={() => setEditing('new')}
                    >
                        <Plus aria-hidden="true" />
                        {t('delivery_zones.areas.add')}
                    </Button>
                ) : undefined
            }
            contentClassName="p-0"
        >
            <div
                className="flex flex-wrap gap-2 border-b px-5 pt-5 pb-4"
                role="group"
                aria-label={t('delivery_zones.zone')}
            >
                {(['', ...zones.codes] as const).map((code) => {
                    const count =
                        code === ''
                            ? zones.codes.reduce(
                                  (sum, each) => sum + zones.areas[each],
                                  0,
                              )
                            : zones.areas[code];

                    return (
                        <Button
                            key={code || 'all'}
                            type="button"
                            size="sm"
                            variant={
                                filter.zone === code ? 'secondary' : 'ghost'
                            }
                            aria-pressed={filter.zone === code}
                            data-test={`zone-${code || 'all'}`}
                            onClick={() => narrow({ zone: code })}
                        >
                            {code !== '' && (
                                <span
                                    className={cn(
                                        'size-2 rounded-full',
                                        ZONE_DOTS[code],
                                    )}
                                    aria-hidden="true"
                                />
                            )}
                            {code === ''
                                ? t('delivery_zones.all_zones')
                                : t(`status.delivery_area.${code}`)}
                            <span className="text-muted-foreground tabular-nums">
                                {count.toLocaleString(locale)}
                            </span>
                        </Button>
                    );
                })}
            </div>

            <div className="grid gap-3 p-5 sm:grid-cols-2 lg:grid-cols-[minmax(0,1.6fr)_repeat(3,minmax(0,1fr))]">
                <div className="relative">
                    <Search
                        className="text-muted-foreground pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        className="ps-9"
                        value={filter.search}
                        maxLength={120}
                        onChange={(event) =>
                            narrow({ search: event.target.value })
                        }
                        placeholder={t('delivery_zones.areas.search')}
                        aria-label={t('delivery_zones.areas.search')}
                    />
                </div>
                {select(
                    'district',
                    t('delivery_zones.all_districts'),
                    zones.districts.map((district) => [
                        String(district.id),
                        named(district.name),
                    ]),
                )}
                {select(
                    'issue',
                    t('delivery_zones.checks.all'),
                    Object.entries(counts)
                        .filter(([, count]) => count > 0)
                        .map(([issue, count]) => [
                            issue,
                            `${t(`delivery_zones.checks.${issue}`)} (${count})`,
                        ]),
                )}
                {select('status', t('delivery_zones.any_status'), [
                    ['on', t('common.saved.on')],
                    ['off', t('common.saved.off')],
                ])}
            </div>

            {picked.length > 0 && (
                <ZoneMoveBar
                    label={t('delivery_zones.chosen', {
                        count: String(everything ? total : picked.length),
                    })}
                    codes={zones.codes}
                    withDistrict
                    processing={moving}
                    onMove={move}
                    onClear={clear}
                >
                    {onPage && !everything && total > rows.length && (
                        <button
                            type="button"
                            className="text-primary font-medium hover:underline"
                            onClick={() => setEverything(true)}
                        >
                            {t('delivery_zones.choose_found', {
                                count: String(total),
                            })}
                        </button>
                    )}
                    {!everything &&
                        rows.some(
                            (row) =>
                                picked.includes(row.id) &&
                                row.issues.length > 0,
                        ) && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={moving}
                                onClick={() =>
                                    send(DeliveryZoneController.accept.url(), {
                                        areas: picked,
                                    })
                                }
                            >
                                <Check aria-hidden="true" />
                                {t('delivery_zones.checks.accept')}
                            </Button>
                        )}
                </ZoneMoveBar>
            )}

            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead className="text-muted-foreground border-y text-xs">
                        <tr>
                            {canEdit && (
                                <th className="w-10 py-2.5 ps-5 text-start">
                                    <Checkbox
                                        checked={onPage}
                                        onCheckedChange={() => {
                                            setEverything(false);
                                            setPicked(
                                                onPage
                                                    ? []
                                                    : rows.map((row) => row.id),
                                            );
                                        }}
                                        aria-label={t(
                                            'delivery_zones.choose_all',
                                        )}
                                    />
                                </th>
                            )}
                            <th className="px-5 py-2.5 text-start font-medium">
                                {t('address.fields.area')}
                            </th>
                            <th className="px-5 py-2.5 text-start font-medium">
                                {t('address.fields.district')}
                            </th>
                            <th className="px-5 py-2.5 text-start font-medium">
                                {t('delivery_zones.zone')}
                            </th>
                            {canEdit && (
                                <th className="w-12 px-5 py-2.5">
                                    <span className="sr-only">
                                        {t('common.actions.edit')}
                                    </span>
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-border divide-y">
                        {rows.map((row) => (
                            <tr key={row.id}>
                                {canEdit && (
                                    <td className="py-2.5 ps-5 align-top">
                                        <Checkbox
                                            checked={picked.includes(row.id)}
                                            onCheckedChange={(checked) => {
                                                setEverything(false);
                                                setPicked((before) =>
                                                    checked
                                                        ? [...before, row.id]
                                                        : before.filter(
                                                              (id) =>
                                                                  id !== row.id,
                                                          ),
                                                );
                                            }}
                                            aria-label={row.name.en}
                                        />
                                    </td>
                                )}
                                <td className="px-5 py-2.5 align-top">
                                    <span className="flex flex-wrap items-center gap-2 font-medium">
                                        {named(row.name)}
                                        {!row.is_active && (
                                            <StatusPill
                                                tone="neutral"
                                                label={t('common.saved.off')}
                                            />
                                        )}
                                    </span>
                                    {row.issues.map((issue) => (
                                        <span
                                            key={issue}
                                            className="text-muted-foreground block text-xs"
                                        >
                                            {t(
                                                `delivery_zones.checks.why.${issue}`,
                                                {
                                                    district:
                                                        row.suggested_district
                                                            ?.name ?? '',
                                                    names: row.similar_to.join(
                                                        ', ',
                                                    ),
                                                },
                                            )}
                                        </span>
                                    ))}
                                </td>
                                <td className="px-5 py-2.5 align-top">
                                    {named(row.district.name)}
                                </td>
                                <td className="px-5 py-2.5 align-top">
                                    <ZonePill zone={row.zone} />
                                </td>
                                {canEdit && (
                                    <td className="px-5 py-1.5 text-end align-top">
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="ghost"
                                            onClick={() => setEditing(row)}
                                            aria-label={`${t('common.actions.edit')}: ${row.name.en}`}
                                        >
                                            <Pencil aria-hidden="true" />
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
                {page !== null && rows.length === 0 && (
                    <p className="text-muted-foreground p-5 text-sm">
                        {t('address.select.nothing')}
                    </p>
                )}
                {failed && (
                    <p className="text-danger p-5 text-sm" role="alert">
                        {t('delivery_zones.areas.failed')}
                    </p>
                )}
            </div>

            {page !== null && page.pages > 1 && (
                <div className="flex items-center justify-between gap-3 border-t px-5 py-3 text-sm">
                    <span className="text-muted-foreground">
                        {t('delivery_zones.areas.page', {
                            page: String(page.page),
                            pages: String(page.pages),
                            total: String(page.total),
                        })}
                    </span>
                    <span className="flex gap-2">
                        {(
                            [
                                [-1, 'previous', page.page <= 1],
                                [1, 'next', page.page >= page.pages],
                            ] as const
                        ).map(([step, key, off]) => (
                            <Button
                                key={key}
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={off}
                                onClick={() => {
                                    setPageNumber(page.page + step);
                                    clear();
                                }}
                            >
                                {t(`delivery_zones.areas.${key}`)}
                            </Button>
                        ))}
                    </span>
                </div>
            )}

            {editing !== null && (
                <AreaDialog
                    key={editing === 'new' ? 'new' : editing.id}
                    area={editing === 'new' ? null : editing}
                    zones={zones}
                    onClose={() => setEditing(null)}
                    onSaved={() => {
                        setEditing(null);
                        void load();
                    }}
                />
            )}
        </SectionCard>
    );
}
