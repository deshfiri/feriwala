import { useId, useState } from 'react';
import { X } from '@/components/icons';
import SearchSelect from '@/components/forms/search-select';
import { useTranslation } from '@/hooks/use-translation';
import type { SupportOption } from '@/types/support';

/**
 * Choosing a department's members: the chosen people as chips you can take
 * off, and a search box to add someone by name, email or role. Submits as
 * `members[]`, one hidden input per person, so the form posts exactly what is
 * shown.
 */
export default function MemberPicker({
    people,
    initial,
    name = 'members[]',
}: {
    people: SupportOption[];
    initial: string[];
    name?: string;
}) {
    const { t } = useTranslation();
    const id = useId();
    const byId = new Map(people.map((person) => [person.value, person]));
    // Someone who can no longer work tickets drops off on the next save.
    const [chosen, setChosen] = useState<string[]>(() =>
        initial.filter((value) => byId.has(value)),
    );
    const available = people
        .filter((person) => !chosen.includes(person.value))
        .map((person) => ({
            id: person.value,
            label: person.label,
            note: person.note ?? undefined,
            words: [person.email ?? '', person.note ?? ''],
        }));

    if (people.length === 0) {
        return (
            <p className="text-muted-foreground text-xs">
                {t('support.settings.no_agents')}
            </p>
        );
    }

    return (
        <div className="grid gap-2">
            {chosen.length === 0 ? (
                <p className="text-muted-foreground text-xs">
                    {t('support.settings.no_members')}
                </p>
            ) : (
                <ul
                    className="flex flex-wrap gap-2"
                    aria-label={t('support.settings.members')}
                >
                    {chosen.map((value) => {
                        const person = byId.get(value);

                        return (
                            <li
                                key={value}
                                className="bg-surface-subtle inline-flex items-center gap-1.5 rounded-full border py-1 ps-3 pe-1 text-sm"
                            >
                                <input
                                    type="hidden"
                                    name={name}
                                    value={value}
                                />
                                <span>{person?.label ?? value}</span>
                                {person?.note && (
                                    <span className="text-muted-foreground text-xs">
                                        {person.note}
                                    </span>
                                )}
                                <button
                                    type="button"
                                    onClick={() =>
                                        setChosen((current) =>
                                            current.filter(
                                                (item) => item !== value,
                                            ),
                                        )
                                    }
                                    className="hover:bg-muted text-muted-foreground hover:text-foreground rounded-full p-1"
                                    aria-label={t(
                                        'support.settings.remove_member',
                                        {
                                            name: person?.label ?? value,
                                        },
                                    )}
                                >
                                    <X className="size-3.5" aria-hidden />
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}

            {available.length > 0 && (
                <SearchSelect
                    id={id}
                    value=""
                    options={available}
                    onSelect={(option) =>
                        setChosen((current) =>
                            current.includes(option.id)
                                ? current
                                : [...current, option.id],
                        )
                    }
                    placeholder={t('support.settings.add_member')}
                />
            )}
        </div>
    );
}
