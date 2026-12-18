import { router } from '@inertiajs/react';
import { CalendarRange, RotateCcw, X } from 'lucide-react';
import { useState } from 'react';
import NativeSelect from '@/components/forms/native-select';
import SearchSelect from '@/components/forms/search-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { dashboard } from '@/routes/admin';
import type {
    DashboardFilterState,
    DashboardOption,
} from '@/types/admin-dashboard';

/** The periods offered, most used first; a custom range comes last. */
const PERIODS = [
    'today',
    'last_7_days',
    'last_30_days',
    'this_month',
    'last_month',
    'this_year',
    'all_time',
    'custom',
] as const;

const DEFAULT_PERIOD = 'all_time';

/**
 * The one set of filters every widget on the dashboard obeys: a period (in
 * Dhaka time), and optionally one partner and one of their websites.
 *
 * Made of the controls the rest of Banij filters with (2026-12-18: "banij
 * consistent UI"): the period is the dropdown Learning analytics chooses its
 * period with, the partner and website are the searchable pickers of the
 * forms, and a custom range asks for its two dates as the order lists do. One
 * row: what the figures cover on the left, the controls on the right; on a
 * phone they stack, each the full width.
 */
export default function DashboardFilterBar({
    filters,
    partners,
    websites,
    url = dashboard().url,
}: {
    filters: DashboardFilterState;
    partners: DashboardOption[];
    websites: DashboardOption[];
    /** Where the filters reload: Banij's dashboard, or a partner's own. */
    url?: string;
}) {
    const { t, locale } = useTranslation();
    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    // Whether the two dates are being asked for. Closed again by Apply and by
    // Cancel; a custom range already in force reopens them with "Change dates".
    const [editing, setEditing] = useState(false);
    const chosen = editing ? 'custom' : filters.period;

    /** Back to the dates in force, with the fields closed. */
    const closeDates = () => {
        setEditing(false);
        setFrom(filters.from ?? '');
        setTo(filters.to ?? '');
    };

    const visit = (changes: Record<string, string | undefined>) => {
        const next: Record<string, string | undefined> = {
            period: filters.period,
            // A partner's own dashboard is always their own business: nothing to say.
            partner: partners.length > 0 ? filters.partner?.value : undefined,
            website: filters.website?.value,
            ...(filters.period === 'custom'
                ? {
                      from: filters.from ?? undefined,
                      to: filters.to ?? undefined,
                  }
                : {}),
            ...changes,
        };

        const query: Record<string, string> = {};

        Object.entries(next).forEach(([key, value]) => {
            // The default period needs no parameter: a clean address is the overall view.
            if (value && !(key === 'period' && value === DEFAULT_PERIOD)) {
                query[key] = value;
            }
        });

        router.get(url, query, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    const pick = (period: string) => {
        if (period === 'custom') {
            // Starting from the dates being shown, to be changed from there.
            setFrom(filters.from ?? '');
            setTo(filters.to ?? '');
            setEditing(true);

            return;
        }

        setEditing(false);
        visit({ period, from: undefined, to: undefined });
    };

    const date = (value: string | null) =>
        value
            ? new Date(`${value}T00:00:00`).toLocaleDateString(locale, {
                  day: 'numeric',
                  month: 'short',
                  year: 'numeric',
              })
            : '';
    // One day reads as one date; a longer period as its first and last day.
    const span = (start: string | null, end: string | null) =>
        start === end || end === null
            ? date(start)
            : `${date(start)} – ${date(end)}`;

    // A partner's own dashboard always carries its own business: not a choice.
    const changed =
        filters.period !== DEFAULT_PERIOD ||
        (partners.length > 0 && filters.partner !== null) ||
        filters.website !== null;

    const period = filters.from
        ? [
              filters.period !== 'custom' &&
                  t(`dashboard.admin.filters.presets.${filters.period}`),
              span(filters.from, filters.to),
          ]
              .filter(Boolean)
              .join(' · ')
        : t('dashboard.admin.filters.all_time_until', {
              to: date(filters.to),
          });

    return (
        <section
            aria-label={t('dashboard.admin.filters.title')}
            className="grid min-w-0 grid-cols-1 gap-3"
            data-test="dashboard-toolbar"
        >
            <div className="flex min-w-0 flex-col gap-3 lg:flex-row lg:flex-wrap lg:items-center lg:justify-between">
                {/* What the figures cover, in plain words; what they are
                    compared with on a quiet line of its own. */}
                <div
                    className="min-w-0 space-y-0.5 text-sm lg:whitespace-nowrap"
                    data-test="dashboard-period"
                >
                    <p className="font-medium">{period}</p>
                    {filters.previous_from && (
                        <p className="text-muted-foreground">
                            {t('dashboard.admin.filters.compared', {
                                range: span(
                                    filters.previous_from,
                                    filters.previous_to,
                                ),
                            })}
                        </p>
                    )}
                </div>

                <div className="grid min-w-0 grid-cols-1 gap-2 sm:flex sm:flex-wrap sm:items-center lg:ms-auto lg:justify-end">
                    <NativeSelect
                        aria-label={t('dashboard.admin.filters.period')}
                        value={chosen}
                        onChange={(event) => pick(event.target.value)}
                        className="sm:w-44"
                    >
                        {PERIODS.map((preset) => (
                            <option key={preset} value={preset}>
                                {t(`dashboard.admin.filters.presets.${preset}`)}
                            </option>
                        ))}
                    </NativeSelect>

                    {filters.period === 'custom' && !editing && (
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="justify-self-start"
                            aria-label={t(
                                'dashboard.admin.filters.change_dates',
                            )}
                            title={t('dashboard.admin.filters.change_dates')}
                            onClick={() => setEditing(true)}
                        >
                            <CalendarRange className="size-4" aria-hidden />
                        </Button>
                    )}

                    {partners.length > 0 && (
                        <ScopePicker
                            id="dashboard-partner"
                            label={t('dashboard.admin.filters.partner')}
                            placeholder={t(
                                'dashboard.admin.filters.all_partners',
                            )}
                            options={partners}
                            value={filters.partner?.value ?? ''}
                            clearLabel={t(
                                'dashboard.admin.filters.clear_partner',
                            )}
                            onSelect={(value) =>
                                visit({ partner: value, website: undefined })
                            }
                            onClear={() =>
                                visit({
                                    partner: undefined,
                                    website: undefined,
                                })
                            }
                        />
                    )}

                    {websites.length > 0 && (
                        <ScopePicker
                            id="dashboard-website"
                            label={t('dashboard.admin.filters.website')}
                            placeholder={
                                // A partner's own dashboard: simply theirs, all of them.
                                partners.length > 0 && filters.partner
                                    ? t(
                                          'dashboard.admin.filters.all_partner_websites',
                                      )
                                    : t('dashboard.admin.filters.all_websites')
                            }
                            options={websites}
                            value={filters.website?.value ?? ''}
                            clearLabel={t(
                                'dashboard.admin.filters.clear_website',
                            )}
                            onSelect={(value) => visit({ website: value })}
                            onClear={() => visit({ website: undefined })}
                        />
                    )}

                    {changed && (
                        <Button
                            type="button"
                            variant="ghost"
                            className="text-muted-foreground justify-self-start"
                            onClick={() => {
                                setEditing(false);
                                router.get(url, {}, { preserveScroll: true });
                            }}
                        >
                            <RotateCcw className="size-4" aria-hidden />
                            {t('dashboard.admin.filters.reset')}
                        </Button>
                    )}
                </div>
            </div>

            {editing && (
                <form
                    className="grid grid-cols-2 items-end gap-2 sm:flex sm:flex-wrap lg:justify-end"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setEditing(false);
                        visit({ period: 'custom', from, to: to || undefined });
                    }}
                >
                    <div className="grid min-w-0 gap-1">
                        <Label htmlFor="dashboard-from" className="text-xs">
                            {t('dashboard.admin.filters.from')}
                        </Label>
                        <Input
                            id="dashboard-from"
                            type="date"
                            value={from}
                            max={to || undefined}
                            onChange={(event) => setFrom(event.target.value)}
                            required
                            className="w-full min-w-0 sm:w-44"
                        />
                    </div>
                    <div className="grid min-w-0 gap-1">
                        <Label htmlFor="dashboard-to" className="text-xs">
                            {t('dashboard.admin.filters.to')}
                        </Label>
                        <Input
                            id="dashboard-to"
                            type="date"
                            value={to}
                            min={from || undefined}
                            onChange={(event) => setTo(event.target.value)}
                            className="w-full min-w-0 sm:w-44"
                        />
                    </div>
                    <Button type="submit" disabled={from === ''}>
                        {t('dashboard.admin.filters.apply')}
                    </Button>
                    <Button type="button" variant="ghost" onClick={closeDates}>
                        {t('common.actions.cancel')}
                    </Button>
                </form>
            )}
        </section>
    );
}

/**
 * A searchable picker for one partner or website, with a clear button once
 * something is chosen.
 */
function ScopePicker({
    id,
    label,
    placeholder,
    options,
    value,
    clearLabel,
    onSelect,
    onClear,
}: {
    id: string;
    label: string;
    placeholder: string;
    options: DashboardOption[];
    value: string;
    clearLabel: string;
    onSelect: (value: string) => void;
    onClear: () => void;
}) {
    return (
        <div className="flex min-w-0 items-center gap-1 sm:w-60">
            <Label htmlFor={id} className="sr-only">
                {label}
            </Label>
            <div className="min-w-0 flex-1">
                <SearchSelect
                    id={id}
                    value={value}
                    options={options.map((option) => ({
                        id: option.value,
                        label: option.label,
                    }))}
                    onSelect={(option) => onSelect(option.id)}
                    placeholder={placeholder}
                />
            </div>
            {value !== '' && (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={onClear}
                    aria-label={clearLabel}
                    title={clearLabel}
                >
                    <X className="size-4" aria-hidden />
                </Button>
            )}
        </div>
    );
}
