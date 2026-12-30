import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Search } from '@/components/icons';
import DeliveryZoneController from '@/actions/App/Http/Controllers/Admin/DeliveryZoneController';
import NativeSelect from '@/components/forms/native-select';
import { plainText } from '@/components/forms/search-select';
import SectionCard from '@/components/section-card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import ZoneMoveBar from './zone-move-bar';
import { ZonePill, type Zones } from './zones';

/**
 * Every district and its zone. Its areas follow it, unless they were put in a
 * zone of their own.
 */
export default function DistrictList({
    zones,
    canEdit,
}: {
    zones: Zones;
    canEdit: boolean;
}) {
    const { t, locale } = useTranslation();
    const [search, setSearch] = useState('');
    const [zone, setZone] = useState('');
    const [picked, setPicked] = useState<number[]>([]);
    const [moving, setMoving] = useState(false);

    const found = useMemo(() => {
        const wanted = plainText(search);

        return zones.districts.filter(
            (district) =>
                (zone === '' || district.zone === zone) &&
                [district.name.en, district.name.bn, ...district.aliases].some(
                    (name) => plainText(name).includes(wanted),
                ),
        );
    }, [zones.districts, search, zone]);

    const all =
        found.length > 0 &&
        found.every((district) => picked.includes(district.id));
    /*
     * Below md each district is a row of its own rather than a table to
     * scroll: its name and zone across the top, how many areas it has under
     * them, the tick on the left.
     */
    const phone = canEdit
        ? {
              row: 'max-md:grid max-md:grid-cols-[auto_minmax(0,1fr)_auto] max-md:items-center max-md:gap-x-3 max-md:gap-y-1 max-md:px-4 max-md:py-2.5',
              tick: 'max-md:row-span-2 max-md:self-start max-md:p-0 max-md:pt-0.5',
              name: 'max-md:col-start-2 max-md:row-start-1 max-md:p-0',
              zone: 'max-md:col-start-3 max-md:row-start-1 max-md:p-0',
              areas: 'max-md:col-span-2 max-md:col-start-2 max-md:row-start-2',
          }
        : {
              row: 'max-md:grid max-md:grid-cols-[minmax(0,1fr)_auto] max-md:items-center max-md:gap-x-3 max-md:gap-y-1 max-md:px-4 max-md:py-2.5',
              tick: '',
              name: 'max-md:p-0',
              zone: 'max-md:p-0',
              areas: 'max-md:col-span-2',
          };

    const move = (to: string) =>
        router.post(
            DeliveryZoneController.zoneDistricts.url(),
            { districts: picked, zone: to },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setMoving(true),
                onFinish: () => setMoving(false),
                onSuccess: () => setPicked([]),
            },
        );

    return (
        <SectionCard
            title={t('delivery_zones.districts.title')}
            description={t('delivery_zones.districts.description')}
            contentClassName="p-0"
        >
            <div className="grid grid-cols-1 gap-3 p-4 sm:grid-cols-[1fr_14rem] sm:p-5">
                <div className="relative">
                    <Search
                        className="text-muted-foreground pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        className="ps-9"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('delivery_zones.districts.search')}
                        aria-label={t('delivery_zones.districts.search')}
                    />
                </div>
                <NativeSelect
                    value={zone}
                    onChange={(event) => setZone(event.target.value)}
                    aria-label={t('delivery_zones.zone')}
                >
                    <option value="">{t('delivery_zones.all_zones')}</option>
                    {zones.codes.map((code) => (
                        <option key={code} value={code}>
                            {t(`status.delivery_area.${code}`)}
                        </option>
                    ))}
                </NativeSelect>
            </div>

            {picked.length > 0 && (
                <ZoneMoveBar
                    label={t('delivery_zones.chosen', {
                        count: String(picked.length),
                    })}
                    codes={zones.codes}
                    processing={moving}
                    onMove={move}
                    onClear={() => setPicked([])}
                />
            )}

            <div className="overflow-x-auto">
                <table className="w-full text-sm max-md:block">
                    <thead className="text-muted-foreground border-y text-xs max-md:block">
                        <tr className="max-md:flex max-md:items-center max-md:gap-3 max-md:px-4">
                            {canEdit && (
                                <th className="w-10 py-2.5 ps-5 text-start max-md:w-auto max-md:ps-0">
                                    <Checkbox
                                        checked={all}
                                        onCheckedChange={() =>
                                            setPicked(
                                                all
                                                    ? []
                                                    : found.map(
                                                          (district) =>
                                                              district.id,
                                                      ),
                                            )
                                        }
                                        aria-label={t(
                                            'delivery_zones.choose_all',
                                        )}
                                    />
                                </th>
                            )}
                            <th className="px-5 py-2.5 text-start font-medium max-md:px-0">
                                {t('address.fields.district')}
                            </th>
                            <th className="px-5 py-2.5 text-start font-medium max-md:hidden">
                                {t('delivery_zones.zone')}
                            </th>
                            <th className="px-5 py-2.5 text-end font-medium max-md:hidden">
                                {t('delivery_zones.areas.title')}
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-border divide-y max-md:block">
                        {found.map((district) => (
                            <tr key={district.id} className={phone.row}>
                                {canEdit && (
                                    <td
                                        className={cn(
                                            'py-2.5 ps-5',
                                            phone.tick,
                                        )}
                                    >
                                        <Checkbox
                                            checked={picked.includes(
                                                district.id,
                                            )}
                                            onCheckedChange={(checked) =>
                                                setPicked((before) =>
                                                    checked
                                                        ? [
                                                              ...before,
                                                              district.id,
                                                          ]
                                                        : before.filter(
                                                              (id) =>
                                                                  id !==
                                                                  district.id,
                                                          ),
                                                )
                                            }
                                            aria-label={district.name.en}
                                        />
                                    </td>
                                )}
                                <td
                                    className={cn(
                                        'px-5 py-2.5 font-medium',
                                        phone.name,
                                    )}
                                >
                                    {locale === 'bn'
                                        ? district.name.bn
                                        : district.name.en}
                                </td>
                                <td className={cn('px-5 py-2.5', phone.zone)}>
                                    <ZonePill zone={district.zone} />
                                </td>
                                <td
                                    data-label={t('delivery_zones.areas.title')}
                                    className={cn(
                                        'px-5 py-2.5 text-end tabular-nums',
                                        // A phone names the figure, as the heading row is not shown.
                                        'max-md:text-muted-foreground max-md:p-0 max-md:text-start max-md:text-xs max-md:before:me-1 max-md:before:content-[attr(data-label)]',
                                        phone.areas,
                                    )}
                                >
                                    {district.areas.toLocaleString(locale)}
                                    {district.apart > 0 && (
                                        <span className="text-muted-foreground block text-xs">
                                            {t(
                                                'delivery_zones.districts.apart',
                                                {
                                                    count: String(
                                                        district.apart,
                                                    ),
                                                },
                                            )}
                                        </span>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {found.length === 0 && (
                    <p className="text-muted-foreground p-4 text-sm sm:p-5">
                        {t('address.select.nothing')}
                    </p>
                )}
            </div>
        </SectionCard>
    );
}
