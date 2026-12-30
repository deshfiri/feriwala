import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Check, Pencil, Plus, Search } from '@/components/icons';
import DeliveryZoneController from '@/actions/App/Http/Controllers/Admin/DeliveryZoneController';
import Bar from '@/components/skeleton/bar';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import NativeSelect from '@/components/forms/native-select';
import SectionCard from '@/components/section-card';
import { useKeepInView } from '@/components/section-tabs';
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
import deliveryAreasShape from '@/skeletons/delivery-areas.json';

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
    const zonesRef = useRef<HTMLDivElement>(null);

    useKeepInView(zonesRef, `[data-zone-key="${filter.zone || 'all'}"]`);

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

    /*
     * Below md each area is a row of its own rather than a table to scroll:
     * its name across the top, its district and zone under it, the tick on
     * the left and the edit button on the right.
     */
    const phone = canEdit
        ? {
              row: 'max-md:grid max-md:grid-cols-[auto_minmax(0,1fr)_auto_auto] max-md:items-center max-md:gap-x-3 max-md:gap-y-1 max-md:px-4 max-md:py-2.5',
              tick: 'max-md:row-span-2 max-md:self-start max-md:p-0 max-md:pt-0.5',
              area: 'max-md:col-span-2 max-md:col-start-2 max-md:row-start-1 max-md:p-0',
              district:
                  'max-md:col-start-2 max-md:row-start-2 max-md:p-0 max-md:text-xs max-md:text-muted-foreground',
              zone: 'max-md:col-start-3 max-md:row-start-2 max-md:p-0',
              edit: 'max-md:col-start-4 max-md:row-span-2 max-md:row-start-1 max-md:p-0',
          }
        : {
              row: 'max-md:grid max-md:grid-cols-[minmax(0,1fr)_auto] max-md:items-center max-md:gap-x-3 max-md:gap-y-1 max-md:px-4 max-md:py-2.5',
              tick: '',
              area: 'max-md:col-span-2 max-md:p-0',
              district:
                  'max-md:p-0 max-md:text-xs max-md:text-muted-foreground',
              zone: 'max-md:p-0',
              edit: '',
          };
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
            {/* One row on a phone, scrolling sideways rather than wrapping into a ragged pile. */}
            <div
                ref={zonesRef}
                className="max-sm:edge-fade-x flex snap-x scroll-px-4 gap-2 overflow-x-auto border-b px-4 pt-4 pb-4 max-lg:scrollbar-none sm:flex-wrap sm:overflow-visible sm:px-5 sm:pt-5"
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
                            data-zone-key={code || 'all'}
                            className="shrink-0 snap-start"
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

            <div className="grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 sm:p-5 lg:grid-cols-[minmax(0,1.6fr)_repeat(3,minmax(0,1fr))]">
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
                <table className="w-full text-sm max-md:block">
                    <thead className="text-muted-foreground border-y text-xs max-md:block">
                        <tr className="max-md:flex max-md:items-center max-md:gap-3 max-md:px-4">
                            {canEdit && (
                                <th className="w-10 py-2.5 ps-5 text-start max-md:w-auto max-md:ps-0">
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
                            <th className="px-5 py-2.5 text-start font-medium max-md:px-0">
                                {t('address.fields.area')}
                            </th>
                            <th className="px-5 py-2.5 text-start font-medium max-md:hidden">
                                {t('address.fields.district')}
                            </th>
                            <th className="px-5 py-2.5 text-start font-medium max-md:hidden">
                                {t('delivery_zones.zone')}
                            </th>
                            {canEdit && (
                                <th className="w-12 px-5 py-2.5 max-md:hidden">
                                    <span className="sr-only">
                                        {t('common.actions.edit')}
                                    </span>
                                </th>
                            )}
                        </tr>
                    </thead>
                    <FetchedSection
                        as="tbody"
                        name="delivery-areas"
                        shape={deliveryAreasShape as Shape}
                        content={page}
                        className="divide-border divide-y max-md:block"
                    >
                        {rows.map((row) => (
                            <tr key={row.id} className={phone.row}>
                                {canEdit && (
                                    <td
                                        className={cn(
                                            'py-2.5 ps-5 align-top',
                                            phone.tick,
                                        )}
                                    >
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
                                <td
                                    className={cn(
                                        'px-5 py-2.5 align-top',
                                        phone.area,
                                    )}
                                >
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
                                <td
                                    className={cn(
                                        'px-5 py-2.5 align-top',
                                        phone.district,
                                    )}
                                >
                                    {named(row.district.name)}
                                </td>
                                <td
                                    className={cn(
                                        'px-5 py-2.5 align-top',
                                        phone.zone,
                                    )}
                                >
                                    <ZonePill zone={row.zone} />
                                </td>
                                {canEdit && (
                                    <td
                                        className={cn(
                                            'px-5 py-1.5 text-end align-top',
                                            phone.edit,
                                        )}
                                    >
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
                    </FetchedSection>
                </table>
                {page !== null && rows.length === 0 && (
                    <p className="text-muted-foreground p-4 text-sm sm:p-5">
                        {t('address.select.nothing')}
                    </p>
                )}
                {failed && (
                    <p className="text-danger p-4 text-sm sm:p-5" role="alert">
                        {t('delivery_zones.areas.failed')}
                    </p>
                )}
            </div>

            {/* Its place is kept while the first page is on its way. */}
            {(page === null ? !failed : page.pages > 1) && (
                <div className="flex items-center justify-between gap-3 border-t px-4 py-3 text-sm sm:px-5">
                    <span className="text-muted-foreground">
                        {page === null ? (
                            <Bar words={[2.4, 1, 1, 2]} />
                        ) : (
                            t('delivery_zones.areas.page', {
                                page: String(page.page),
                                pages: String(page.pages),
                                total: String(page.total),
                            })
                        )}
                    </span>
                    <span className="flex gap-2">
                        {(
                            [
                                [
                                    -1,
                                    'previous',
                                    page === null || page.page <= 1,
                                ],
                                [
                                    1,
                                    'next',
                                    page === null || page.page >= page.pages,
                                ],
                            ] as const
                        ).map(([step, key, off]) => (
                            <Button
                                key={key}
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={off}
                                onClick={() => {
                                    setPageNumber((page?.page ?? 1) + step);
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
