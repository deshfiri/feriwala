import { router } from '@inertiajs/react';
import { RefreshCw, RotateCcw, X } from 'lucide-react';
import { useState } from 'react';
import PeriodPicker from '@/components/admin-dashboard/period-picker';
import SearchSelect from '@/components/forms/search-select';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/admin';
import type {
    DashboardFilterState,
    DashboardOption,
} from '@/types/admin-dashboard';

const DEFAULT_PERIOD = 'all_time';

/**
 * The one set of filters every widget on the dashboard obeys: a period (in
 * Dhaka time), and optionally one partner and one of their websites.
 *
 * One row: what the figures cover on the left; on the right the period picker
 * (the owner's reference, 2026-12-18: quick periods beside a two-month
 * calendar), Refresh, and the searchable partner and website pickers of the
 * forms. On a phone they stack, each the full width.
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
    const [refreshing, setRefreshing] = useState(false);

    const visit = (
        changes: Record<string, string | undefined>,
        onFinish?: () => void,
    ) => {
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
            onFinish,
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
            // The picker's panel opens under the whole row, at its right.
            className="relative grid min-w-0 grid-cols-1 gap-3"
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
                    <PeriodPicker
                        filters={filters}
                        onApply={(choice) =>
                            visit({
                                period: choice.period,
                                from: choice.from,
                                to: choice.to,
                            })
                        }
                    />

                    <Button
                        type="button"
                        variant="outline"
                        className="justify-self-start"
                        disabled={refreshing}
                        onClick={() => {
                            setRefreshing(true);
                            visit({}, () => setRefreshing(false));
                        }}
                        data-test="dashboard-refresh"
                    >
                        <RefreshCw
                            className={cn(
                                'size-4',
                                refreshing && 'animate-spin',
                            )}
                            aria-hidden
                        />
                        {t('dashboard.admin.filters.refresh')}
                    </Button>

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
                                router.get(url, {}, { preserveScroll: true });
                            }}
                        >
                            <RotateCcw className="size-4" aria-hidden />
                            {t('dashboard.admin.filters.reset')}
                        </Button>
                    )}
                </div>
            </div>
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
