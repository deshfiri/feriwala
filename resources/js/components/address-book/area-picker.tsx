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
    /** The postcode it suggests, and every postcode it may have. */
    postal_code?: string | null;
    postal_codes?: string[];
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
 * Choosing a district opens its areas at once, and pressing Area before there
 * is a district opens the districts.
 *
 * An address saved with the older list opens on its district, and on the area
 * that stands for its upazila when there is one. The lookup URLs are passed in,
 * so it works the same in the partner's and the supplier's panel.
 *
 * The postcode comes from the area and is never shown: a form that keeps one
 * (`onPostcodeChange` or `postcodeName`) is told the area's own, or the one
 * saved with the address until another area is chosen. Division and country
 * are the server's to fill in.
 */
export default function AreaPicker({
    initial,
    error,
    districtsUrl,
    areasUrl,
    onChange,
    onPick,
    idPrefix = 'address',
    name = 'area_id',
    postcode,
    onPostcodeChange,
    postcodeName,
    postcodeError,
    compact = false,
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
    /** The hidden field the area's id is posted as. */
    name?: string;
    /** The postcode saved with the address, if any. */
    postcode?: string | null;
    /** Told the postcode to keep: the area's own, or the one typed instead. */
    onPostcodeChange?: (postcode: string) => void;
    /** Sent as a hidden field of this name, for a form that posts its fields. */
    postcodeName?: string;
    postcodeError?: string;
    /** Half-width fields: "Select…", which is never cut off, as the prompt. */
    compact?: boolean;
}) {
    const { t, locale } = useTranslation();
    const named = (names: Names) => (locale === 'bn' ? names.bn : names.en);

    const [districts, setDistricts] = useState<District[] | null>(null);
    const [areas, setAreas] = useState<Area[] | null>(null);
    const [district, setDistrict] = useState('');
    const [area, setArea] = useState(initial?.area?.id ?? '');
    // Counted up to open a list: one tap leads from the district to its areas.
    const [openDistrict, setOpenDistrict] = useState(0);
    const [openArea, setOpenArea] = useState(0);

    const start = useRef(initial);
    const notify = useRef(onChange);
    const notifyPostcode = useRef(onPostcodeChange);
    const keepsPostcode =
        onPostcodeChange !== undefined || postcodeName !== undefined;
    // A postcode typed instead of the area's own; null keeps the area's.
    const [ownPostcode, setOwnPostcode] = useState<string | null>(
        postcode && postcode.trim() !== '' ? postcode.trim() : null,
    );
    const chosen = (areas ?? []).find((one) => one.id === area);
    const suggested = chosen?.postal_code ?? '';
    const currentPostcode = ownPostcode ?? suggested;

    useEffect(() => {
        notify.current = onChange;
        notifyPostcode.current = onPostcodeChange;
    });

    useEffect(() => {
        notify.current?.(area);
    }, [area]);

    useEffect(() => {
        if (area !== '' && chosen) {
            notifyPostcode.current?.(currentPostcode);
        }
    }, [area, chosen, currentPostcode]);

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

    // Side by side only when the picker itself has room (a narrow form column
    // or a dialog on a phone stacks them), not merely when the screen does.
    return (
        <div className="@container">
            <div className="grid gap-4 @lg:grid-cols-2">
                <div className="grid min-w-0 content-start gap-2">
                    <Label htmlFor={`${idPrefix}-district`}>
                        {t('address.fields.district')}
                    </Label>
                    <SearchSelect
                        id={`${idPrefix}-district`}
                        value={district}
                        openSignal={openDistrict}
                        loading={districts === null}
                        placeholder={
                            compact
                                ? t('placeholder.pick')
                                : t('address.select.district')
                        }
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
                                setOpenArea((count) => count + 1);
                            }
                        }}
                    />
                </div>

                <div
                    className="grid min-w-0 content-start gap-2"
                    onClick={() => {
                        if (district === '') {
                            setOpenDistrict((count) => count + 1);
                        }
                    }}
                >
                    <Label htmlFor={`${idPrefix}-area`}>
                        {t('address.fields.area')}
                    </Label>
                    <SearchSelect
                        id={`${idPrefix}-area`}
                        value={area}
                        openSignal={openArea}
                        disabled={district === ''}
                        loading={areas === null}
                        invalid={error !== undefined}
                        placeholder={
                            compact
                                ? t('placeholder.pick')
                                : t(
                                      district === ''
                                          ? 'address.select.district_first'
                                          : 'address.select.area',
                                  )
                        }
                        options={(areas ?? []).map((one) => ({
                            id: one.id,
                            label: named(one.name),
                            words: [one.name.en, one.name.bn, ...one.aliases],
                        }))}
                        onSelect={(option) => {
                            if (option.id !== area) {
                                // Another area: its own postcode, not one saved for the last.
                                setOwnPostcode(null);
                            }

                            setArea(option.id);
                            onPick?.(option.id);
                        }}
                    />
                    <input type="hidden" name={name} value={area} />
                    <InputError message={error} />
                    {keepsPostcode && postcodeError && (
                        <InputError message={postcodeError} />
                    )}
                    {postcodeName !== undefined && (
                        <input
                            type="hidden"
                            name={postcodeName}
                            value={area !== '' && chosen ? currentPostcode : ''}
                        />
                    )}
                </div>
            </div>
        </div>
    );
}
