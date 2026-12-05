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
 * An address saved with the older list opens on its district, and on the area
 * that stands for its upazila when there is one. The lookup URLs are passed in,
 * so it works the same in the partner's and the supplier's panel.
 *
 * The postcode comes from the area. It is not a field to fill in: one quiet
 * line says the postcode the area suggests, and "Change" opens a small box
 * (with the area's other postcodes offered) for the rare address that needs a
 * different one. Choosing another area goes back to that area's postcode.
 * Shown only when the form keeps a postcode (`onPostcodeChange` or
 * `postcodeName`); division and country are the server's to fill in.
 */
export default function AreaPicker({
    initial,
    error,
    districtsUrl,
    areasUrl,
    onChange,
    onPick,
    idPrefix = 'address',
    postcode,
    onPostcodeChange,
    postcodeName,
    postcodeError,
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
    /** The postcode saved with the address, if any. */
    postcode?: string | null;
    /** Told the postcode to keep: the area's own, or the one typed instead. */
    onPostcodeChange?: (postcode: string) => void;
    /** Sent as a hidden field of this name, for a form that posts its fields. */
    postcodeName?: string;
    postcodeError?: string;
}) {
    const { t, locale } = useTranslation();
    const named = (names: Names) => (locale === 'bn' ? names.bn : names.en);

    const [districts, setDistricts] = useState<District[] | null>(null);
    const [areas, setAreas] = useState<Area[] | null>(null);
    const [district, setDistrict] = useState('');
    const [area, setArea] = useState(initial?.area?.id ?? '');

    const start = useRef(initial);
    const notify = useRef(onChange);
    const notifyPostcode = useRef(onPostcodeChange);
    const keepsPostcode =
        onPostcodeChange !== undefined || postcodeName !== undefined;
    // A postcode typed instead of the area's own; null keeps the area's.
    const [ownPostcode, setOwnPostcode] = useState<string | null>(
        postcode && postcode.trim() !== '' ? postcode.trim() : null,
    );
    const [editingPostcode, setEditingPostcode] = useState(false);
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
                        if (option.id !== area) {
                            // Another area: its own postcode, not one typed for the last.
                            setOwnPostcode(null);
                            setEditingPostcode(false);
                        }

                        setArea(option.id);
                        onPick?.(option.id);
                    }}
                />
                <input type="hidden" name="area_id" value={area} />
                <InputError message={error} />
                {keepsPostcode && area !== '' && chosen && (
                    <PostcodeLine
                        id={`${idPrefix}-postcode`}
                        value={currentPostcode}
                        suggested={suggested}
                        options={chosen.postal_codes ?? []}
                        editing={editingPostcode}
                        error={postcodeError}
                        onEdit={() => setEditingPostcode(true)}
                        onChange={(value) =>
                            setOwnPostcode(
                                value === suggested || value === ''
                                    ? null
                                    : value,
                            )
                        }
                        onReset={() => {
                            setOwnPostcode(null);
                            setEditingPostcode(false);
                        }}
                    />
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
    );
}

/**
 * The postcode of the chosen area, in one line; "Change" opens a four-digit
 * box with the area's other postcodes offered.
 */
function PostcodeLine({
    id,
    value,
    suggested,
    options,
    editing,
    error,
    onEdit,
    onChange,
    onReset,
}: {
    id: string;
    value: string;
    suggested: string;
    options: string[];
    editing: boolean;
    error?: string;
    onEdit: () => void;
    onChange: (value: string) => void;
    onReset: () => void;
}) {
    const { t } = useTranslation();
    // What is typed; it is used once it is four digits.
    const [draft, setDraft] = useState(value);

    if (!editing) {
        return (
            <p
                className="text-muted-foreground flex flex-wrap items-center gap-1.5 text-xs"
                data-test="postcode-line"
            >
                <span>
                    {t('address.postcode.line', {
                        postcode: value || t('address.postcode.none'),
                    })}
                </span>
                <button
                    type="button"
                    onClick={onEdit}
                    className="text-primary font-medium underline-offset-4 hover:underline"
                    data-test="postcode-change"
                >
                    {t('address.postcode.change')}
                </button>
                {error && <InputError message={error} />}
            </p>
        );
    }

    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id} className="text-xs">
                {t('address.fields.postcode')}
            </Label>
            <div className="flex items-center gap-2">
                <input
                    id={id}
                    inputMode="numeric"
                    autoComplete="postal-code"
                    maxLength={4}
                    pattern="[0-9]{4}"
                    list={`${id}-options`}
                    value={draft}
                    onChange={(event) => {
                        const typed = event.target.value
                            .replace(/\D/g, '')
                            .slice(0, 4);

                        setDraft(typed);

                        if (typed.length === 4) {
                            onChange(typed);
                        }
                    }}
                    className="border-input bg-background focus-visible:ring-ring h-8 w-24 rounded-md border px-2 text-sm tabular-nums focus-visible:ring-2 focus-visible:outline-none"
                    aria-invalid={error ? true : undefined}
                    data-test="postcode-input"
                />
                <datalist id={`${id}-options`}>
                    {options.map((option) => (
                        <option key={option} value={option} />
                    ))}
                </datalist>
                {suggested !== '' && value !== suggested && (
                    <button
                        type="button"
                        onClick={() => {
                            setDraft(suggested);
                            onReset();
                        }}
                        className="text-primary text-xs font-medium underline-offset-4 hover:underline"
                    >
                        {t('address.postcode.use_suggested', {
                            postcode: suggested,
                        })}
                    </button>
                )}
            </div>
            <InputError message={error} />
        </div>
    );
}
