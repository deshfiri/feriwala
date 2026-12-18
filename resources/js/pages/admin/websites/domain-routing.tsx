import { Form } from '@inertiajs/react';
import ConfirmButton from '@/components/confirm/confirm-button';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Admin/WebsiteController';
import type { StatusTone } from '@/lib/status';
import type { WebsiteDomainRow } from '@/types/website';

const routingTones: Record<string, StatusTone> = {
    unverified: 'neutral',
    verified: 'info',
    active: 'success',
    suspended: 'warning',
};

/**
 * Whether the shared storefront may answer on a domain, and the controls that
 * move it (D30 §3): the DNS record to publish, a check that looks for it, and
 * activation or suspension. Only the moves legal from where it stands are
 * offered; the server refuses the rest regardless.
 */
export default function DomainRouting({
    websiteId,
    domain,
    canAdminister,
}: {
    websiteId: string;
    domain: WebsiteDomainRow;
    canAdminister: boolean;
}) {
    const { t, locale } = useTranslation();
    const status = domain.routing_status ?? 'unverified';
    const params = { website: websiteId, domain: domain.id };
    const when = (value: string | null | undefined) =>
        value ? new Date(value).toLocaleString(locale) : '—';

    return (
        <div
            className="bg-surface-subtle mt-2 space-y-2 rounded-lg border p-3 text-xs"
            data-test={`domain-routing-${domain.id}`}
        >
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">
                    {t('website.admin.routing_title')}
                </span>
                <StatusPill
                    tone={routingTones[status] ?? 'neutral'}
                    label={domain.routing_status_label ?? status}
                />
            </div>

            {domain.verification && status === 'unverified' && (
                <div className="space-y-1">
                    <p className="text-muted-foreground">
                        {t('website.admin.routing_record_hint')}
                    </p>
                    <div className="font-mono break-all">
                        TXT {domain.verification.record_name}
                    </div>
                    <div className="font-mono break-all">
                        {domain.verification.record_value}
                    </div>
                    {domain.verification.checked_at && (
                        <p className="text-muted-foreground">
                            {t('website.admin.routing_checked', {
                                date: when(domain.verification.checked_at),
                            })}
                            {domain.verification.error
                                ? ` · ${domain.verification.error}`
                                : ''}
                        </p>
                    )}
                </div>
            )}

            {domain.verified_at && (
                <p className="text-muted-foreground">
                    {t('website.admin.routing_verified', {
                        date: when(domain.verified_at),
                    })}
                </p>
            )}

            {canAdminister && (
                <div className="flex flex-wrap items-start gap-2">
                    <Form
                        {...WebsiteController.issueDomainVerification.form(
                            params,
                        )}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={processing}
                            >
                                {domain.verification
                                    ? t('website.admin.routing_reissue')
                                    : t('website.admin.routing_issue')}
                            </Button>
                        )}
                    </Form>

                    {status === 'unverified' && domain.verification && (
                        <Form
                            {...WebsiteController.checkDomainVerification.form(
                                params,
                            )}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {t('website.admin.routing_check')}
                                </Button>
                            )}
                        </Form>
                    )}

                    {(status === 'verified' || status === 'suspended') && (
                        <Form
                            {...WebsiteController.activateDomain.form(params)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {t('website.admin.routing_activate')}
                                    </Button>
                                    <InputError message={errors.domain} />
                                </>
                            )}
                        </Form>
                    )}

                    {status === 'active' && (
                        <Form
                            {...WebsiteController.suspendDomain.form(params)}
                            options={{ preserveScroll: true }}
                            className="flex w-full flex-col gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <ReasonTextarea
                                        context="website_domain_suspend"
                                        name="reason"
                                        required
                                        minLength={10}
                                        maxLength={500}
                                        rows={2}
                                        aria-label={t(
                                            'website.admin.routing_suspend_reason',
                                        )}
                                    />
                                    <InputError message={errors.reason} />
                                    <ConfirmButton
                                        type="submit"
                                        size="sm"
                                        variant="destructive"
                                        disabled={processing}
                                        className="self-start"
                                        confirm={{
                                            description: (
                                                <>
                                                    {t(
                                                        'common.confirm.description',
                                                    )}{' '}
                                                    <span className="text-foreground font-medium break-all">
                                                        {domain.domain}
                                                    </span>
                                                </>
                                            ),
                                        }}
                                    >
                                        {t('website.admin.routing_suspend')}
                                    </ConfirmButton>
                                </>
                            )}
                        </Form>
                    )}
                </div>
            )}
        </div>
    );
}
