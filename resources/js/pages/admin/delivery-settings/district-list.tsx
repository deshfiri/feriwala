import { router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import DeliveryZoneController from '@/actions/App/Http/Controllers/Admin/DeliveryZoneController';
import NativeSelect from '@/components/forms/native-select';
import { plainText } from '@/components/forms/search-select';
import SectionCard from '@/components/section-card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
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
            <div className="grid gap-3 p-5 sm:grid-cols-[1fr_14rem]">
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
                <table className="w-full text-sm">
                    <thead className="text-muted-foreground border-y text-xs">
                        <tr>
                            {canEdit && (
                                <th className="w-10 py-2.5 ps-5 text-start">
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
                            <th className="px-5 py-2.5 text-start font-medium">
                                {t('address.fields.district')}
                            </th>
                            <th className="px-5 py-2.5 text-start font-medium">
                                {t('delivery_zones.zone')}
                            </th>
                            <th className="px-5 py-2.5 text-end font-medium">
                                {t('delivery_zones.areas.title')}
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-border divide-y">
                        {found.map((district) => (
                            <tr key={district.id}>
                                {canEdit && (
                                    <td className="py-2.5 ps-5">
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
                                <td className="px-5 py-2.5 font-medium">
                                    {locale === 'bn'
                                        ? district.name.bn
                                        : district.name.en}
                                </td>
                                <td className="px-5 py-2.5">
                                    <ZonePill zone={district.zone} />
                                </td>
                                <td className="px-5 py-2.5 text-end tabular-nums">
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
                    <p className="text-muted-foreground p-5 text-sm">
                        {t('address.select.nothing')}
                    </p>
                )}
            </div>
        </SectionCard>
    );
}
