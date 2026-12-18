import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Erp/WebsiteController';
import { websiteStatusTone } from '@/lib/website';
import { OVERVIEW_SECTIONS, useSection } from '@/lib/website-sections';
import { go as manageWebsiteGo } from '@/routes/websites';
import type { WebsiteDetail } from '@/types/website';

type Props = {
    website: WebsiteDetail;
    can: { pay: boolean; manage: boolean };
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * One of the account's storefronts: its status (owner, 2026-12-19). Putting
 * it into maintenance and back, and every move it has made. Its link to Banij,
 * with the storefront version, is the Banij Link page. What Banij wrote about
 * it internally, and who decided, never arrive in the props.
 */
export default function WebsiteShow({ website, can }: Props) {
    const { t, locale } = useTranslation();
    const section = useSection(OVERVIEW_SECTIONS);
    const [maintenanceMessage, setMaintenanceMessage] = useState(
        website.lifecycle.maintenance_message ?? '',
    );

    const date = (value: string | null) =>
        value ? new Date(value).toLocaleDateString(locale) : '—';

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
                    description={t(`website.pages.${section}`)}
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

                {section === 'status' && (
                    <>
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
