import { useEffect, useRef, useState } from 'react';
import SearchSelect from '@/components/forms/search-select';
import InputError from '@/components/input-error';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type Names = { en: string; bn: string };

/** A place of the older division → district → upazila → union list. */
export type OlderPlace = {
    id: number;
    source_id: string;
    name_en: string;
    name_bn: string;
};

/** Where a saved address is: an area, or the older chain it was saved with. */
export type AddressPlace = {
    division?: OlderPlace | null;
    district: OlderPlace | null;
    upazila: OlderPlace | null;
    union?: OlderPlace | null;
    area?: { id: string; name: Names } | null;
};

type District = { id: string; name: Names; aliases: string[] };
type Area = {
    id: string;
    name: Names;
    aliases: string[];
    /** The older list's id of the same place. */
    replaces: string | null;
};

async function read<T>(url: string): Promise<T[]> {
    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        return response.ok
            ? ((await response.json()) as { data: T[] }).data
            : [];
    } catch {
        return [];
    }
}

const ends = (id: string | null, place: OlderPlace | null | undefined) =>
    place != null && id !== null && id.endsWith(`:${place.source_id}`);

/**
 * District, then Area: the one way an address is chosen everywhere (D46), both
 * lists searchable by name in either language or an older spelling.
 *
 * An address saved with the older list opens on its district, and on the area
 * that stands for its upazila when there is one. The lookup URLs are passed in,
 * so it works the same in the partner's and the supplier's panel.
 */
export default function AreaPicker({
    initial,
    error,
    districtsUrl,
    areasUrl,
    onChange,
    onPick,
    idPrefix = 'address',
}: {
    initial?: AddressPlace | null;
    error?: string;
    districtsUrl: string;
    areasUrl: (district: string) => string;
    /** Told the area's id, or an empty string while none is chosen. */
    onChange?: (area: string) => void;
    /**
     * Told only when the person picks: a district (an empty string, as its
     * area is still to choose) or an area. Never for what was saved.
     */
    onPick?: (area: string) => void;
    idPrefix?: string;
}) {
    const { t, locale } = useTranslation();
    const named = (names: Names) => (locale === 'bn' ? names.bn : names.en);

    const [districts, setDistricts] = useState<District[] | null>(null);
    const [areas, setAreas] = useState<Area[] | null>(null);
    const [district, setDistrict] = useState('');
    const [area, setArea] = useState(initial?.area?.id ?? '');

    const start = useRef(initial);
    const notify = useRef(onChange);

    useEffect(() => {
        notify.current = onChange;
    });

    useEffect(() => {
        notify.current?.(area);
    }, [area]);

    useEffect(() => {
        void read<District>(districtsUrl).then((found) => {
            setDistricts(found);

            const saved = found.find((one) =>
                ends(one.id, start.current?.district),
            );

            if (saved) {
                setDistrict(saved.id);
            }
        });
    }, [districtsUrl]);

    useEffect(() => {
        if (district === '') {
            return;
        }

        let current = true;

        void read<Area>(areasUrl(district)).then((found) => {
            if (!current) {
                return;
            }

            setAreas(found);

            // What was saved is offered once; after that the choice is theirs.
            const saved = start.current;
            start.current = null;

            if (saved && !saved.area) {
                const same = found.find((one) =>
                    ends(one.replaces, saved.upazila),
                );

                if (same) {
                    setArea(same.id);
                }
            } else if (
                saved?.area &&
                !found.some((one) => one.id === saved.area?.id)
            ) {
                // Switched off since, or moved to another district.
                setArea('');
            }
        });

        return () => {
            current = false;
        };
    }, [district, areasUrl]);

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <div className="grid content-start gap-2">
                <Label htmlFor={`${idPrefix}-district`}>
                    {t('address.fields.district')}
                </Label>
                <SearchSelect
                    id={`${idPrefix}-district`}
                    value={district}
                    loading={districts === null}
                    options={(districts ?? []).map((one) => ({
                        id: one.id,
                        label: named(one.name),
                        words: [one.name.en, one.name.bn, ...one.aliases],
                    }))}
                    onSelect={(option) => {
                        if (option.id !== district) {
                            start.current = null;
                            setDistrict(option.id);
                            setAreas(null);
                            setArea('');
                            onPick?.('');
                        }
                    }}
                />
            </div>

            <div className="grid content-start gap-2">
                <Label htmlFor={`${idPrefix}-area`}>
                    {t('address.fields.area')}
                </Label>
                <SearchSelect
                    id={`${idPrefix}-area`}
                    value={area}
                    disabled={district === ''}
                    loading={areas === null}
                    invalid={error !== undefined}
                    placeholder={
                        district === ''
                            ? t('address.select.district_first')
                            : undefined
                    }
                    options={(areas ?? []).map((one) => ({
                        id: one.id,
                        label: named(one.name),
                        words: [one.name.en, one.name.bn, ...one.aliases],
                    }))}
                    onSelect={(option) => {
                        setArea(option.id);
                        onPick?.(option.id);
                    }}
                />
                <input type="hidden" name="area_id" value={area} />
                <InputError message={error} />
            </div>
        </div>
    );
}
