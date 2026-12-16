import { useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import SupplierKycPreviewController from '@/actions/App/Http/Controllers/Admin/SupplierKycPreviewController';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import vendorKycPreviewShape from '@/skeletons/vendor-kyc-preview.json';

export type SupplierKycTargeting = {
    business_type: string;
    country_code: string;
};

type Preview = {
    batch: { name: string; description: string | null } | null;
    source: 'rule' | 'default' | null;
    groups: {
        name: string;
        rule: 'all' | 'any' | 'min';
        minimum: number | null;
        required: boolean;
        requirements: { name: string; required: boolean }[];
    }[];
};

/**
 * What KYC the Supplier being added will be asked for, kept up to date as the
 * business type and country change. The server picks the batch by the same
 * rules a real round uses, so this is what the Supplier will actually meet.
 */
export default function SupplierKycPreview({
    targeting,
}: {
    targeting: SupplierKycTargeting;
}) {
    const { t } = useTranslation();
    const [preview, setPreview] = useState<Preview | null>(null);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const sequence = useRef(0);
    const http = useHttp<SupplierKycTargeting, Preview>({
        business_type: '',
        country_code: '',
    });

    useEffect(() => {
        const ticket = ++sequence.current;
        const timer = window.setTimeout(() => {
            setLoading(true);
            http.transform(() => targeting);
            http.submit(SupplierKycPreviewController())
                .then((answer) => {
                    if (ticket === sequence.current) {
                        setPreview(answer);
                        setFailed(false);
                    }
                })
                .catch(() => {
                    if (ticket === sequence.current) {
                        setFailed(true);
                    }
                })
                .finally(() => {
                    if (ticket === sequence.current) {
                        setLoading(false);
                    }
                });
        }, 250);

        return () => window.clearTimeout(timer);
        // The form object is stable; only what picks the batch matters.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [targeting.business_type, targeting.country_code]);

    return (
        <SectionCard
            title={t('supplier.kyc_preview.title')}
            description={t('supplier.kyc_preview.description')}
            actions={loading && preview ? <Spinner /> : undefined}
        >
            <div aria-live="polite" data-test="supplier-kyc-preview">
                {failed && (
                    <p className="text-muted-foreground text-sm">
                        {t('supplier.kyc_preview.failed')}
                    </p>
                )}

                {!failed && preview && preview.batch === null && (
                    <p className="text-muted-foreground text-sm">
                        {t('supplier.kyc_preview.none')}
                    </p>
                )}

                {!failed && (preview === null || preview.batch !== null) && (
                    <FetchedSection
                        name="vendor-kyc-preview"
                        shape={vendorKycPreviewShape as Shape}
                        content={preview}
                        className="space-y-4"
                    >
                        {preview?.batch && (
                            <>
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="text-sm font-medium">
                                        {preview.batch.name}
                                    </p>
                                    <StatusPill
                                        tone="neutral"
                                        label={t(
                                            preview.source === 'rule'
                                                ? 'supplier.kyc_preview.by_rule'
                                                : 'supplier.kyc_preview.by_default',
                                        )}
                                    />
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    {preview.groups.map((group) => (
                                        <div
                                            key={group.name}
                                            className="bg-surface-subtle space-y-2 rounded-lg border p-3"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <p className="text-sm font-medium">
                                                    {group.name}
                                                </p>
                                                <StatusPill
                                                    tone={
                                                        group.required
                                                            ? 'info'
                                                            : 'neutral'
                                                    }
                                                    label={t(
                                                        group.required
                                                            ? 'kyc.batch_form.required'
                                                            : 'kyc.batch_form.optional',
                                                    )}
                                                />
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                {group.rule === 'any'
                                                    ? t(
                                                          'supplier.kyc_preview.any',
                                                      )
                                                    : group.rule === 'min'
                                                      ? t(
                                                            'supplier.kyc_preview.min',
                                                            {
                                                                count:
                                                                    group.minimum ??
                                                                    1,
                                                            },
                                                        )
                                                      : t(
                                                            'supplier.kyc_preview.all',
                                                        )}
                                            </p>
                                            <ul className="space-y-1 text-sm">
                                                {group.requirements.map(
                                                    (requirement) => (
                                                        <li
                                                            key={
                                                                requirement.name
                                                            }
                                                            className="flex items-center justify-between gap-2"
                                                        >
                                                            <span>
                                                                {
                                                                    requirement.name
                                                                }
                                                            </span>
                                                            {group.rule ===
                                                                'all' && (
                                                                <span className="text-muted-foreground text-xs">
                                                                    {t(
                                                                        requirement.required
                                                                            ? 'kyc.batch_form.required'
                                                                            : 'kyc.batch_form.optional',
                                                                    )}
                                                                </span>
                                                            )}
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </div>
                                    ))}
                                </div>

                                <p className="text-muted-foreground text-xs">
                                    {t('supplier.kyc_preview.next_steps')}
                                </p>
                            </>
                        )}
                    </FetchedSection>
                )}
            </div>
        </SectionCard>
    );
}
