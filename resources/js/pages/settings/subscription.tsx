import { Form, Head, Link } from '@inertiajs/react';
import {
    Check,
    Globe,
    GraduationCap,
    Headset,
    PackageOpen,
    ShoppingCart,
    Sparkles,
    TrendingUp,
    Truck,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { index as choosePackage } from '@/routes/packages';
import { cancel as cancelSubscription } from '@/routes/subscription';
import { index as changePackage } from '@/routes/subscription/change';
import { show as renewSubscription } from '@/routes/subscription/renew';
import type { AccountSubscriptionRow } from '@/types';
import ReasonTextarea from '@/components/forms/reason-textarea';

/** Each of the comparison's groups, drawn as on its row (D136). */
const GROUP_ICONS: Record<string, LucideIcon> = {
    buying: ShoppingCart,
    selling: Truck,
    website: Globe,
    content: GraduationCap,
    support: Headset,
    growth: TrendingUp,
};

type Props = {
    current: AccountSubscriptionRow | null;
    history: AccountSubscriptionRow[];
    /** Answered server-side; the route checks again before anything happens. */
    can: { renew: boolean; cancel: boolean };
    /** Why renewal is unavailable, when it is. */
    renewal_blocker: string | null;
};

/**
 * The account's own subscription (§8.2, §8.4).
 *
 * Everything here comes from the terms **captured at purchase**, not from the
 * package as it stands today. This is the one screen where the difference is
 * visible to the person it affects: a limit shown here is the limit they are
 * held to, and showing the current package's would be telling them about
 * somebody else's plan.
 */
export default function Subscription({
    current,
    history,
    can,
    renewal_blocker: renewalBlocker,
}: Props) {
    const { t } = useTranslation();

    /*
     * Terms other than the one on show. Filtered before it is counted, because
     * an account whose only term was cancelled has no current term at all — and
     * a length check on the unfiltered list would hide the very row that
     * explains why the page is otherwise empty.
     */
    const previous = history.filter((row) => row.id !== current?.id);

    return (
        <>
            <Head title={t('package.subscription.title')} />

            <h1 className="sr-only">{t('package.subscription.title')}</h1>

            <div className="space-y-4 sm:space-y-6">
                <Heading
                    variant="small"
                    title={t('package.subscription.title')}
                    description={t('package.subscription.description')}
                />

                {current === null ? (
                    <EmptyState
                        icon={PackageOpen}
                        title={t('package.subscription.none_title')}
                        description={t('package.subscription.none_description')}
                        action={
                            <Button asChild size="sm">
                                <Link href={choosePackage()}>
                                    {t('package.subscription.choose')}
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <CurrentTerm
                        subscription={current}
                        canRenew={can.renew}
                        canCancel={can.cancel}
                        renewalBlocker={renewalBlocker}
                    />
                )}

                {previous.length > 0 && (
                    <section className="space-y-3">
                        <Heading
                            variant="small"
                            title={t('package.subscription.history')}
                        />

                        <div className="bg-card overflow-hidden rounded-xl border">
                            <PagedList items={previous} pageKey="history_page">
                                {(rows) => (
                                    <ul className="divide-border divide-y text-sm">
                                        {rows.map((row) => (
                                            <li
                                                key={row.id}
                                                className="flex flex-wrap items-center justify-between gap-2 p-3"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate">
                                                        {row.package}
                                                    </p>
                                                    <p className="text-muted-foreground text-xs">
                                                        <Dates
                                                            subscription={row}
                                                        />
                                                    </p>
                                                </div>

                                                <StatusPill
                                                    tone={row.status_tone}
                                                    label={row.status_label}
                                                />
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </PagedList>
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

function CurrentTerm({
    subscription,
    canRenew,
    canCancel,
    renewalBlocker,
}: {
    subscription: AccountSubscriptionRow;
    canRenew: boolean;
    canCancel: boolean;
    renewalBlocker: string | null;
}) {
    const { t, locale } = useTranslation();
    const date = (value: string) =>
        new Date(value).toLocaleDateString(locale, {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        });
    const includes = subscription.includes ?? [];
    // The rows under their group, in the comparison's order.
    const groups = includes.reduce<
        { key: string; label: string; rows: typeof includes }[]
    >((all, row) => {
        const last = all[all.length - 1];

        if (last?.key === row.group) {
            last.rows.push(row);
        } else {
            all.push({ key: row.group, label: row.group_label, rows: [row] });
        }

        return all;
    }, []);
    const weight = (group: (typeof groups)[number]) => group.rows.length + 1;
    const half = groups.reduce((sum, group) => sum + weight(group), 0) / 2;
    const columns: (typeof groups)[] = [[], []];
    let filled = 0;

    for (const group of groups) {
        const left =
            columns[1].length === 0 &&
            (columns[0].length === 0 || filled + weight(group) / 2 <= half);
        columns[left ? 0 : 1].push(group);
        filled += left ? weight(group) : 0;
    }

    return (
        <SectionCard
            title={subscription.package ?? ''}
            badge={
                <span className="inline-flex flex-wrap gap-1.5">
                    {/* Never colour alone (§33.9): the pill carries its label. */}
                    <StatusPill
                        tone={subscription.status_tone}
                        label={subscription.status_label}
                    />
                    {subscription.card?.badge && (
                        <StatusPill
                            tone="info"
                            icon={Sparkles}
                            label={subscription.card.badge}
                            className="border-brand/25 bg-brand-subtle text-brand"
                        />
                    )}
                </span>
            }
            actions={
                <>
                    {canRenew && (
                        <Button asChild size="sm">
                            <Link href={renewSubscription()}>
                                {t('package.renewal.action')}
                            </Link>
                        </Button>
                    )}

                    {/* A paid package moves only up (D136). */}
                    {subscription.entitles && subscription.can_upgrade && (
                        <Button
                            asChild
                            variant="secondary"
                            size="sm"
                            data-test="upgrade-package"
                        >
                            <Link href={changePackage()}>
                                {t('package.subscription.upgrade')}
                            </Link>
                        </Button>
                    )}
                </>
            }
            data-test="current-package"
        >
            <div className="space-y-5">
                {subscription.in_grace_period && (
                    <p className="text-sm font-medium" role="status">
                        {t('package.subscription.in_grace')}
                    </p>
                )}

                {!canRenew &&
                    renewalBlocker !== null &&
                    subscription.expires_at !== null && (
                        <p className="text-muted-foreground text-sm">
                            {renewalBlocker}
                        </p>
                    )}

                <dl className="grid grid-cols-2 gap-x-6 gap-y-3 text-sm md:grid-cols-4">
                    {subscription.started_at && (
                        <Detail label={t('package.subscription.started')}>
                            {date(subscription.started_at)}
                        </Detail>
                    )}

                    <Detail label={t('package.subscription.valid')}>
                        {subscription.expires_at
                            ? `${t('package.subscription.expires')} ${date(subscription.expires_at)}`
                            : t('package.subscription.lifetime')}
                    </Detail>

                    {subscription.paid && (
                        <Detail label={t('package.subscription.paid')}>
                            {/* Formatted server-side, never computed here (§36.1). */}
                            <MoneyAmount amount={subscription.paid} />
                        </Detail>
                    )}

                    <Detail label={t('package.subscription.source')}>
                        {subscription.source_label}
                    </Detail>
                </dl>

                {includes.length > 0 && (
                    <div className="border-border space-y-3 border-t pt-5">
                        <h3 className="text-sm font-semibold">
                            {t('package.subscription.what_you_get')}
                        </h3>

                        {/* The comparison's groups and rows, for this
                            package alone: what it has, never what it has not.
                            The groups side by side, so the list stays short. */}
                        {/* Whole groups in two columns of about the same
                            length, so both start and end together. */}
                        <div
                            className="grid gap-x-10 gap-y-5 text-sm md:grid-cols-2"
                            data-test="package-includes"
                        >
                            {columns.map((column, index) => (
                                <div key={index} className="space-y-5">
                                    {column.map((group) => {
                                        const Icon =
                                            GROUP_ICONS[group.key] ?? Check;

                                        return (
                                            <section key={group.key}>
                                                <h4 className="border-border flex items-center gap-2.5 border-b pb-2.5">
                                                    <span
                                                        aria-hidden="true"
                                                        className="bg-brand-subtle text-brand flex size-7 shrink-0 items-center justify-center rounded-md"
                                                    >
                                                        <Icon className="size-4" />
                                                    </span>
                                                    <span className="font-semibold">
                                                        {group.label}
                                                    </span>
                                                </h4>
                                                <ul>
                                                    {group.rows.map((row) => (
                                                        <li
                                                            key={row.key}
                                                            className="border-border flex items-start justify-between gap-3 border-b py-2"
                                                        >
                                                            <span className="flex min-w-0 items-start gap-2.5">
                                                                <Check
                                                                    className="text-brand mt-0.5 size-4 shrink-0"
                                                                    strokeWidth={
                                                                        3
                                                                    }
                                                                    aria-hidden="true"
                                                                />
                                                                <span>
                                                                    {row.label}
                                                                </span>
                                                            </span>
                                                            {row.kind !==
                                                                'yes' && (
                                                                <span className="shrink-0 font-medium tabular-nums">
                                                                    {row.text}
                                                                </span>
                                                            )}
                                                        </li>
                                                    ))}
                                                </ul>
                                            </section>
                                        );
                                    })}
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {subscription.entitles && canCancel && <CancelTerm />}
            </div>
        </SectionCard>
    );
}

/**
 * Ending a term early (§8.2).
 *
 * The consequence is stated before the button and restated in the dialog:
 * cancelling stops the package **now**, and money already paid is not refunded
 * by this. Refunds have their own eligibility and approval (§27), and a
 * cancellation screen that implied otherwise would be making a promise
 * somebody else has to keep.
 */
function CancelTerm() {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <div className="border-border border-t pt-4">
            {!open ? (
                <Button
                    variant="ghost"
                    size="sm"
                    className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                    onClick={() => setOpen(true)}
                >
                    {t('package.cancel.action')}
                </Button>
            ) : (
                <Form
                    {...cancelSubscription.form()}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                    className="space-y-3"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="space-y-1">
                                <p className="text-sm font-medium">
                                    {t('package.cancel.title')}
                                </p>
                                <p className="text-muted-foreground text-sm">
                                    {t('package.cancel.description')}
                                </p>
                                <p className="text-muted-foreground text-sm">
                                    {t('package.cancel.refunds')}
                                </p>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="cancel-reason">
                                    {t('package.cancel.reason')}
                                </Label>

                                <ReasonTextarea
                                    context="package_cancel"
                                    id="cancel-reason"
                                    name="reason"
                                    rows={2}
                                    required
                                />

                                <p className="text-muted-foreground text-xs">
                                    {t('package.cancel.reason_help')}
                                </p>

                                <InputError message={errors.reason} />
                            </div>

                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => setOpen(false)}
                                >
                                    {t('common.actions.cancel')}
                                </Button>

                                <Button
                                    type="submit"
                                    variant="destructive"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {t('package.cancel.confirm')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            )}
        </div>
    );
}

function Detail({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div>
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}

function Dates({ subscription }: { subscription: AccountSubscriptionRow }) {
    const { t, locale } = useTranslation();

    const format = (value: string) =>
        new Date(value).toLocaleDateString(locale, {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        });

    const parts = [
        subscription.started_at &&
            `${t('package.subscription.started')} ${format(subscription.started_at)}`,
        subscription.expires_at
            ? `${t('package.subscription.expires')} ${format(subscription.expires_at)}`
            : subscription.started_at && t('package.subscription.no_expiry'),
        subscription.days_remaining !== null &&
            subscription.days_remaining > 0 &&
            t('package.subscription.days_left', {
                count: subscription.days_remaining,
            }),
    ].filter(Boolean);

    return <>{parts.join(' · ')}</>;
}
