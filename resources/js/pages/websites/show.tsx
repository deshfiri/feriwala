import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import StoreVersionCard, {
    type StoreVersion,
} from '@/components/store-version-card';
import WebsiteDaysLeft from '@/components/website-days-left';
import WebsiteHome from '@/components/website-home';
import type { WebsiteFigures } from '@/components/website-home';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Erp/WebsiteController';
import { websiteChargeTone, websiteStatusTone } from '@/lib/website';
import {
    OVERVIEW_SECTIONS,
    overviewUrl,
    useSection,
} from '@/lib/website-sections';
import { go as manageWebsiteGo } from '@/routes/websites';
import type {
    WebsiteDetail,
    WebsiteTimeLeft,
    WebsiteWallet,
} from '@/types/website';

type Props = {
    website: WebsiteDetail;
    wallet: WebsiteWallet;
    can: { pay: boolean; manage: boolean };
    /** How the shop is doing, in a few numbers. */
    figures?: WebsiteFigures | null;
    /** How long the domain and hosting still run. */
    time_left?: WebsiteTimeLeft;
    /** The storefront version it runs, and the newest it may take (D51). */
    store_version?: StoreVersion;
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * One of the account's storefronts (§16.2, §16.4, P5-8–P5-11, P5-15).
 *
 * Three parts, one shown at a time: how the shop is doing and what to do next,
 * how long its domain
 * and hosting run (and any bill), and opening or closing it. What Banij wrote about it
 * internally, who decided, and which registrar or host it sits on are not here
 * and never arrive in the props.
 */
export default function WebsiteShow({
    website,
    wallet,
    can,
    figures,
    time_left: timeLeft,
    store_version: storeVersion,
}: Props) {
    const { t, locale } = useTranslation();
    const section = useSection(OVERVIEW_SECTIONS);
    const [maintenanceMessage, setMaintenanceMessage] = useState(
        website.lifecycle.maintenance_message ?? '',
    );

    const date = (value: string | null) =>
        value ? new Date(value).toLocaleDateString(locale) : '—';

    const outstanding = website.charges.filter(
        (charge) => charge.status === 'due',
    );

    const inMaintenance = website.status === 'maintenance';

    return (
        <>
            <Head title={website.name} />

            <WebsiteWorkspace
                website={website}
                current={section}
                canManage={can.manage}
            >
                <PageHeader
                    title={t(`website.menu.${section}`)}
                    description={
                        section === 'overview'
                            ? undefined
                            : t(`website.pages.${section}`)
                    }
                />

                {website.lifecycle.suspension_reason && (
                    <Notice tone="danger" role="status">
                        {website.lifecycle.suspension_reason}
                    </Notice>
                )}

                {website.lifecycle.grace_ends_at && (
                    <Notice tone="warning" role="status">
                        {t('website.notes.grace_period')}{' '}
                        {t('website.show.expires', {
                            date: date(website.lifecycle.grace_ends_at),
                        })}
                    </Notice>
                )}

                {section === 'overview' &&
                    storeVersion?.update_available &&
                    storeVersion.newest &&
                    !storeVersion.update?.is_open && (
                        <Notice
                            tone="info"
                            title={t('store_updates.partner.available', {
                                version: storeVersion.newest.version,
                            })}
                        >
                            <Link
                                href={overviewUrl(website.id, 'status')}
                                className="font-medium underline underline-offset-4"
                            >
                                {t('store_updates.partner.title')}
                            </Link>
                        </Notice>
                    )}

                {section === 'overview' && (
                    <WebsiteHome
                        website={website}
                        figures={figures ?? undefined}
                        unpaid={outstanding.length}
                        canManage={can.manage}
                    />
                )}

                {section === 'billing' && (
                    <>
                        {timeLeft && (
                            <SectionCard
                                title={t('website.menu.billing')}
                                description={t('website.allocation.renew_hint')}
                            >
                                <WebsiteDaysLeft left={timeLeft} />
                            </SectionCard>
                        )}

                        {website.charges.length > 0 && (
                            <SectionCard
                                title={t('website.show.charges')}
                                description={
                                    wallet.available
                                        ? t('website.show.wallet_available', {
                                              amount: wallet.available
                                                  .formatted,
                                          })
                                        : undefined
                                }
                            >
                                <ul className="divide-border divide-y">
                                    {website.charges.map((charge) => (
                                        <li
                                            key={charge.id}
                                            className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                        >
                                            <div className="min-w-0 space-y-1">
                                                <div className="text-sm font-medium">
                                                    {charge.type_label}
                                                </div>
                                                <StatusPill
                                                    tone={websiteChargeTone(
                                                        charge.status,
                                                    )}
                                                    label={charge.status_label}
                                                />
                                            </div>

                                            <div className="flex items-center gap-3">
                                                <MoneyAmount
                                                    amount={charge.amount}
                                                    direction="debit"
                                                />

                                                {can.pay &&
                                                    charge.status === 'due' && (
                                                        <Form
                                                            {...WebsiteController.payCharge.form(
                                                                {
                                                                    website:
                                                                        website.id,
                                                                    charge: charge.id,
                                                                },
                                                            )}
                                                            options={{
                                                                preserveScroll: true,
                                                            }}
                                                        >
                                                            {({
                                                                processing,
                                                                errors,
                                                            }) => (
                                                                <div className="space-y-1">
                                                                    <Button
                                                                        type="submit"
                                                                        size="sm"
                                                                        disabled={
                                                                            processing
                                                                        }
                                                                    >
                                                                        {processing && (
                                                                            <Spinner />
                                                                        )}
                                                                        {t(
                                                                            'website.show.pay',
                                                                        )}
                                                                    </Button>
                                                                    <InputError
                                                                        message={
                                                                            errors.wallet ??
                                                                            errors.charge
                                                                        }
                                                                    />
                                                                </div>
                                                            )}
                                                        </Form>
                                                    )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>

                                {outstanding.length > 0 && (
                                    <p className="text-muted-foreground mt-4 text-xs">
                                        {t('website.index.outstanding', {
                                            count: String(outstanding.length),
                                        })}
                                    </p>
                                )}
                            </SectionCard>
                        )}
                    </>
                )}

                {section === 'status' && (
                    <>
                        {storeVersion && (
                            <StoreVersionCard
                                website={website.id}
                                store={storeVersion}
                                canManage={can.manage}
                            />
                        )}

                        {can.manage && (
                            <SectionCard
                                title={t('website.show.maintenance_title')}
                                description={t('website.show.maintenance_hint')}
                            >
                                <Form
                                    {...WebsiteController.updateMaintenance.form(
                                        website.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    transform={(data) => ({
                                        ...data,
                                        enabled: inMaintenance ? 0 : 1,
                                    })}
                                    className="space-y-4"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            {!inMaintenance && (
                                                <div className="grid gap-2">
                                                    <Label htmlFor="maintenance-message">
                                                        {t(
                                                            'website.show.maintenance_message',
                                                        )}
                                                    </Label>
                                                    <textarea
                                                        id="maintenance-message"
                                                        name="message"
                                                        rows={3}
                                                        maxLength={500}
                                                        value={
                                                            maintenanceMessage
                                                        }
                                                        onChange={(event) =>
                                                            setMaintenanceMessage(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        className={controlClass}
                                                    />
                                                    <InputError
                                                        message={errors.message}
                                                    />
                                                </div>
                                            )}

                                            <Button
                                                type="submit"
                                                variant={
                                                    inMaintenance
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                disabled={processing}
                                                className="w-full sm:w-auto"
                                            >
                                                {processing && <Spinner />}
                                                {inMaintenance
                                                    ? t(
                                                          'website.show.maintenance_off',
                                                      )
                                                    : t(
                                                          'website.show.maintenance_on',
                                                      )}
                                            </Button>

                                            <InputError
                                                message={errors.status}
                                            />
                                        </>
                                    )}
                                </Form>
                            </SectionCard>
                        )}

                        <SectionCard title={t('website.show.history')}>
                            {website.history.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.show.no_history')}
                                </p>
                            ) : (
                                <PagedList
                                    items={[...website.history].reverse()}
                                    pageKey="history_page"
                                    bleed
                                >
                                    {(rows) => (
                                        <ol className="space-y-3">
                                            {rows.map((entry) => (
                                                <li
                                                    key={entry.id}
                                                    className="space-y-1"
                                                >
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <StatusPill
                                                            tone={websiteStatusTone(
                                                                entry.new_status,
                                                            )}
                                                            label={
                                                                entry.new_status_label
                                                            }
                                                        />
                                                        <span className="text-muted-foreground text-xs">
                                                            {new Date(
                                                                entry.changed_at,
                                                            ).toLocaleString(
                                                                locale,
                                                            )}
                                                        </span>
                                                    </div>
                                                    {entry.note && (
                                                        <p className="text-sm">
                                                            {entry.note}
                                                        </p>
                                                    )}
                                                </li>
                                            ))}
                                        </ol>
                                    )}
                                </PagedList>
                            )}
                        </SectionCard>
                    </>
                )}
            </WebsiteWorkspace>
        </>
    );
}

WebsiteShow.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
