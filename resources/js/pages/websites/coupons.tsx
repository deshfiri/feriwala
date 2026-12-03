import { Head, router } from '@inertiajs/react';
import { ArrowLeft, Pencil, Plus, TicketPercent, Trash2 } from 'lucide-react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import WebsiteCouponForm from '@/components/website-coupon-form';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import WebsiteCouponController from '@/actions/App/Http/Controllers/Erp/WebsiteCouponController';
import { index as websitesIndex } from '@/routes/websites';
import type {
    WebsiteCouponChoices,
    WebsiteCouponRow,
    WebsiteSummary,
} from '@/types/website';

type Props = {
    website: WebsiteSummary;
    coupons: WebsiteCouponRow[];
    choices: WebsiteCouponChoices;
};

const TONES: Record<WebsiteCouponRow['state'], StatusTone> = {
    on: 'success',
    off: 'neutral',
    scheduled: 'info',
    expired: 'neutral',
    used_up: 'warning',
};

const COLUMNS = [
    'code',
    'scope',
    'type',
    'value',
    'used',
    'given',
    'expires',
    'status',
] as const;

/**
 * The coupons a partner makes for their own website (D44): a table as in DF
 * Commerce, a switch for each, and one form to make or change one.
 */
export default function WebsiteCoupons({ website, coupons, choices }: Props) {
    const { t } = useTranslation();
    /** The coupon in the form: null closed, 'new' for a new one. */
    const [editing, setEditing] = useState<WebsiteCouponRow | 'new' | null>(
        null,
    );
    const [busy, setBusy] = useState<string | null>(null);

    const toggle = (coupon: WebsiteCouponRow) => {
        setBusy(coupon.id);
        router.patch(
            WebsiteCouponController.toggle.url({
                website: website.id,
                coupon: coupon.id,
            }),
            { is_active: !coupon.is_active },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    if (editing !== null) {
        return (
            <>
                <Head title={t('website.coupons.title')} />

                <WebsiteWorkspace website={website} current="coupons">
                    <PageHeader
                        title={t(
                            editing === 'new'
                                ? 'website.coupons.add'
                                : 'website.coupons.edit',
                        )}
                        description={t('website.coupons.form_help')}
                        actions={
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setEditing(null)}
                            >
                                <ArrowLeft aria-hidden="true" />
                                {t('website.coupons.title')}
                            </Button>
                        }
                    />
                    <WebsiteCouponForm
                        key={editing === 'new' ? 'new' : editing.id}
                        websiteId={website.id}
                        coupon={editing === 'new' ? null : editing}
                        choices={choices}
                        onDone={() => setEditing(null)}
                    />
                </WebsiteWorkspace>
            </>
        );
    }

    return (
        <>
            <Head title={t('website.coupons.title')} />

            <WebsiteWorkspace website={website} current="coupons">
                <PageHeader
                    title={t('website.coupons.title')}
                    description={t('website.coupons.subtitle')}
                    actions={
                        <div className="flex flex-wrap items-center gap-2">
                            <Button size="sm" onClick={() => setEditing('new')}>
                                <Plus aria-hidden="true" />
                                {t('website.coupons.add')}
                            </Button>
                        </div>
                    }
                />

                <Notice tone="info">{t('website.coupons.profit_note')}</Notice>

                {coupons.length === 0 ? (
                    <EmptyState
                        icon={TicketPercent}
                        title={t('website.coupons.empty')}
                        description={t('website.coupons.empty_help')}
                    />
                ) : (
                    <SectionCard
                        title={`${t('website.coupons.title')} (${coupons.length})`}
                        description={t('website.coupons.list_help')}
                        contentClassName="overflow-x-auto p-0"
                    >
                        <table className="w-full min-w-[56rem] text-sm">
                            <thead>
                                <tr className="bg-muted/50 text-muted-foreground border-b text-left text-xs">
                                    {COLUMNS.map((column) => (
                                        <th
                                            key={column}
                                            scope="col"
                                            className="px-4 py-2.5 font-medium whitespace-nowrap"
                                        >
                                            {t(
                                                `website.coupons.column.${column}`,
                                            )}
                                        </th>
                                    ))}
                                    <th scope="col">
                                        <span className="sr-only">
                                            {t('website.coupons.edit')}
                                        </span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {coupons.map((coupon) => {
                                    const limits = extras(coupon, t);

                                    return (
                                        <tr
                                            key={coupon.id}
                                            className="border-b align-top last:border-b-0"
                                        >
                                            <td className="px-4 py-3">
                                                <strong className="font-mono">
                                                    {coupon.code}
                                                </strong>
                                                {coupon.description && (
                                                    <div className="text-muted-foreground max-w-48 truncate text-xs">
                                                        {coupon.description}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                <span className="bg-muted inline-block rounded-full px-2.5 py-0.5 text-xs whitespace-nowrap">
                                                    {t(
                                                        `website.coupons.scope.${coupon.applies_to}`,
                                                    )}
                                                </span>
                                                <div className="text-muted-foreground mt-1 max-w-48 truncate text-xs">
                                                    {scopeNames(coupon)}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                {t(
                                                    `website.coupons.type.${coupon.type}`,
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                {coupon.type === 'percent'
                                                    ? `${coupon.percent_off}%`
                                                    : coupon.amount_off
                                                          ?.formatted}
                                                {limits.length > 0 && (
                                                    <div className="text-muted-foreground text-xs">
                                                        {limits.join(' · ')}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                {coupon.usage_limit === null
                                                    ? coupon.uses
                                                    : `${coupon.uses} / ${coupon.usage_limit}`}
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                {
                                                    coupon.discount_given
                                                        .formatted
                                                }
                                            </td>
                                            <td className="text-muted-foreground px-4 py-3 whitespace-nowrap">
                                                {coupon.expires_at
                                                    ? day(coupon.expires_at)
                                                    : '—'}
                                            </td>
                                            <td className="px-4 py-3">
                                                <div className="flex items-center gap-2">
                                                    <ToggleSwitch
                                                        checked={
                                                            coupon.is_active
                                                        }
                                                        busy={
                                                            busy === coupon.id
                                                        }
                                                        label={t(
                                                            'website.coupons.switch',
                                                            {
                                                                code: coupon.code,
                                                            },
                                                        )}
                                                        onCheckedChange={() =>
                                                            toggle(coupon)
                                                        }
                                                    />
                                                    <StatusPill
                                                        tone={
                                                            TONES[coupon.state]
                                                        }
                                                        label={t(
                                                            `website.coupons.state.${coupon.state}`,
                                                        )}
                                                    />
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                <div className="flex justify-end gap-2">
                                                    <Button
                                                        size="icon"
                                                        variant="outline"
                                                        aria-label={t(
                                                            'website.coupons.edit',
                                                        )}
                                                        title={t(
                                                            'website.coupons.edit',
                                                        )}
                                                        onClick={() =>
                                                            setEditing(coupon)
                                                        }
                                                    >
                                                        <Pencil aria-hidden="true" />
                                                    </Button>
                                                    <ConfirmButton
                                                        size="icon"
                                                        variant="outline"
                                                        className="text-danger"
                                                        aria-label={t(
                                                            'website.coupons.remove',
                                                        )}
                                                        title={t(
                                                            'website.coupons.remove',
                                                        )}
                                                        onClick={() =>
                                                            router.delete(
                                                                WebsiteCouponController.destroy.url(
                                                                    {
                                                                        website:
                                                                            website.id,
                                                                        coupon: coupon.id,
                                                                    },
                                                                ),
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <Trash2 aria-hidden="true" />
                                                    </ConfirmButton>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </SectionCard>
                )}
            </WebsiteWorkspace>
        </>
    );
}

type Translate = (key: string, replace?: Record<string, string>) => string;

function day(value: string): string {
    return new Date(value).toLocaleDateString(undefined, {
        dateStyle: 'medium',
    });
}

/** The coupon's limits besides its value, in short parts. */
function extras(coupon: WebsiteCouponRow, t: Translate): string[] {
    return [
        coupon.max_discount_amount &&
            t('website.coupons.summary.up_to', {
                amount: coupon.max_discount_amount.formatted,
            }),
        coupon.min_order_amount &&
            t('website.coupons.summary.min', {
                amount: coupon.min_order_amount.formatted,
            }),
        coupon.eligible_quantity !== null &&
            t('website.coupons.summary.pieces', {
                count: String(coupon.eligible_quantity),
            }),
        coupon.usage_limit_per_customer !== null &&
            t('website.coupons.summary.per_customer', {
                count: String(coupon.usage_limit_per_customer),
            }),
        coupon.starts_at &&
            t('website.coupons.summary.starts', {
                date: day(coupon.starts_at),
            }),
    ].filter((part): part is string => typeof part === 'string');
}

/** The names behind a coupon's scope: its products, categories or brands. */
function scopeNames(coupon: WebsiteCouponRow): string {
    return {
        all: [],
        products: coupon.products,
        brands: coupon.brands,
        categories: coupon.categories,
    }[coupon.applies_to]
        .map((item) => item.name)
        .join(', ');
}

WebsiteCoupons.layout = {
    breadcrumbs: [
        {
            title: 'nav.websites',
            href: websitesIndex(),
        },
    ],
};
