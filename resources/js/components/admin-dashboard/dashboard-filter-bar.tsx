import { router } from '@inertiajs/react';
import { CalendarRange, RotateCcw, X } from 'lucide-react';
import { useState } from 'react';
import Segmented from '@/components/dashboard/segmented';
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

/** The periods offered as one-click buttons, most used first. */
const QUICK = [
    'today',
    'last_7_days',
    'last_30_days',
    'this_month',
    'last_month',
    'this_year',
    'all_time',
] as const;

const DEFAULT_PERIOD = 'all_time';

/**
 * The one set of filters every widget on the dashboard obeys: a period (in
 * Dhaka time), and optionally one partner and one of their websites.
 *
 * Part of the page, not a box of its own (2026-12-18: "blend it with the UI"):
 * one line of controls and one quiet line saying what they cover. The periods
 * are the same segmented strip the orders list uses; a custom range opens
 * beneath it, a chosen partner or website clears with its own ×, and Reset
 * goes back to the overall view.
 *
 * What does not fit beside the periods goes under them; on a phone the periods
 * scroll sideways with the chosen one in view, and the bar never pushes the page
 * wider than the screen (mobile redesign, 2026-12-15).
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
    const [custom, setCustom] = useState(filters.period === 'custom');
    const chosen = custom ? 'custom' : filters.period;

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

    const pick = (preset: string) => {
        if (preset === 'custom') {
            setCustom(true);

            return;
        }

        setCustom(false);
        visit({ period: preset, from: undefined, to: undefined });
    };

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
    const before =
        filters.previous_from &&
        span(filters.previous_from, filters.previous_to);

    const scoped = partners.length > 0 || websites.length > 0;

    /** What the figures cover, in plain words. */
    const covers = (
        <p
            className="text-muted-foreground text-xs"
            data-test="dashboard-period"
        >
            <span className="text-foreground font-medium">{period}</span>
            {before && (
                <>
                    {' · '}
                    {t('dashboard.admin.filters.compared', {
                        range: before,
                    })}
                </>
            )}
        </p>
    );

    return (
        <section
            aria-label={t('dashboard.admin.filters.title')}
            className="grid min-w-0 grid-cols-1 gap-2.5"
            data-test="dashboard-toolbar"
        >
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-2.5">
                <div className="flex max-w-full min-w-0 items-center gap-1">
                    <Segmented
                        label={t('dashboard.admin.filters.period')}
                        value={chosen}
                        onChange={pick}
                        items={[...QUICK, 'custom'].map((preset) => ({
                            key: preset,
                            label: (
                                <>
                                    {preset === 'custom' && (
                                        <CalendarRange
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                    )}
                                    {t(
                                        `dashboard.admin.filters.presets.${preset}`,
                                    )}
                                </>
                            ),
                        }))}
                    />
                    {changed && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="text-muted-foreground size-8 shrink-0"
                            aria-label={t('dashboard.admin.filters.reset')}
                            title={t('dashboard.admin.filters.reset')}
                            onClick={() => {
                                setCustom(false);
                                router.get(url, {}, { preserveScroll: true });
                            }}
                        >
                            <RotateCcw aria-hidden />
                        </Button>
                    )}
                </div>

                {scoped ? (
                    <div className="flex min-w-0 flex-1 basis-88 items-center gap-2 max-sm:flex-wrap sm:max-w-108">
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
                                    visit({
                                        partner: value,
                                        website: undefined,
                                    })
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
                                    filters.partner
                                        ? t(
                                              'dashboard.admin.filters.all_partner_websites',
                                          )
                                        : t(
                                              'dashboard.admin.filters.all_websites',
                                          )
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
                    </div>
                ) : (
                    covers
                )}
            </div>

            {custom && (
                <form
                    className="bg-surface-subtle grid w-fit max-w-full grid-cols-2 items-end gap-2 rounded-lg border p-3 sm:flex"
                    onSubmit={(event) => {
                        event.preventDefault();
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
                            className="w-full min-w-0 sm:w-40"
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
                            className="w-full min-w-0 sm:w-40"
                        />
                    </div>
                    <Button type="submit" disabled={from === ''}>
                        {t('dashboard.admin.filters.apply')}
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => setCustom(filters.period === 'custom')}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                </form>
            )}

            {scoped && covers}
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
        <div className="flex min-w-0 items-center gap-1 max-sm:w-full sm:flex-1">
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
