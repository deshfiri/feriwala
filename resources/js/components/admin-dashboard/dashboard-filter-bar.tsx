import { router } from '@inertiajs/react';
import { CalendarDays, CalendarRange, RotateCcw, X } from 'lucide-react';
import { useRef, useState } from 'react';
import SearchSelect from '@/components/forms/search-select';
import { useKeepInView } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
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
 * Built for speed: a period is one click, a custom range opens inline, each
 * chosen partner or website clears with its own ×, and Reset goes back to
 * the overall view.
 *
 * Below `lg` the periods are one row that scrolls sideways to the card's
 * edges, with the chosen one kept in view, and the bar never pushes the page
 * wider than the screen (mobile redesign, 2026-12-15): a chip that runs past
 * the edge reads as "there is more", not as one cut short by the padding.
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
    const periodsRef = useRef<HTMLDivElement>(null);
    const chosen = custom ? 'custom' : filters.period;

    useKeepInView(periodsRef, `[data-period="${chosen}"]`);

    const visit = (changes: Record<string, string | undefined>) => {
        const next: Record<string, string | undefined> = {
            period: filters.period,
            partner: filters.partner?.value,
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

    return (
        <section
            aria-label={t('dashboard.admin.filters.title')}
            className="bg-card text-card-foreground grid min-w-0 grid-cols-1 gap-4 rounded-xl border p-4 shadow-sm"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div
                    ref={periodsRef}
                    className="max-lg:edge-fade-x -mx-4 min-w-0 snap-x scroll-px-4 overflow-x-auto px-4 py-0.5 max-lg:scrollbar-none lg:-mx-1 lg:scroll-px-1 lg:px-1 lg:pt-0"
                >
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        size="sm"
                        className="w-max"
                        value={chosen}
                        onValueChange={(value) => {
                            if (!value) {
                                return;
                            }

                            if (value === 'custom') {
                                setCustom(true);

                                return;
                            }

                            setCustom(false);
                            visit({
                                period: value,
                                from: undefined,
                                to: undefined,
                            });
                        }}
                        aria-label={t('dashboard.admin.filters.period')}
                    >
                        {QUICK.map((preset) => (
                            <ToggleGroupItem
                                key={preset}
                                value={preset}
                                data-period={preset}
                                className="h-9 snap-start px-3 whitespace-nowrap sm:h-8"
                            >
                                {t(`dashboard.admin.filters.presets.${preset}`)}
                            </ToggleGroupItem>
                        ))}
                        <ToggleGroupItem
                            value="custom"
                            data-period="custom"
                            className="h-9 snap-start gap-1.5 px-3 whitespace-nowrap sm:h-8"
                        >
                            <CalendarRange className="size-3.5" aria-hidden />
                            {t('dashboard.admin.filters.presets.custom')}
                        </ToggleGroupItem>
                    </ToggleGroup>
                </div>

                {/* What the figures cover, in plain words: the period by name and its dates. */}
                <div
                    className="space-y-1 text-sm sm:text-right"
                    data-test="dashboard-period"
                >
                    <p className="text-foreground inline-flex items-center gap-1.5 text-sm font-medium">
                        <CalendarDays
                            className="text-muted-foreground size-3.5"
                            aria-hidden
                        />
                        {filters.from ? (
                            <>
                                {filters.period !== 'custom' &&
                                    `${t(`dashboard.admin.filters.presets.${filters.period}`)} · `}
                                {span(filters.from, filters.to)}
                            </>
                        ) : (
                            t('dashboard.admin.filters.all_time_until', {
                                to: date(filters.to),
                            })
                        )}
                    </p>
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
            </div>

            {custom && (
                <form
                    className="grid grid-cols-2 items-end gap-2 sm:flex sm:flex-wrap"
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
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => setCustom(filters.period === 'custom')}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                </form>
            )}

            {(partners.length > 0 || websites.length > 0) && (
                <div className="flex flex-wrap items-end gap-3 border-t pt-4">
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
                                filters.partner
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
                            className="text-muted-foreground ms-auto"
                            onClick={() => {
                                setCustom(false);
                                router.get(
                                    dashboard().url,
                                    {},
                                    { preserveScroll: true },
                                );
                            }}
                        >
                            <RotateCcw className="size-4" aria-hidden />
                            {t('dashboard.admin.filters.reset')}
                        </Button>
                    )}
                </div>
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
        <div className="grid w-full gap-1 sm:w-64">
            <Label htmlFor={id} className="text-xs">
                {label}
            </Label>
            <div className="flex items-center gap-1">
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
        </div>
    );
}
