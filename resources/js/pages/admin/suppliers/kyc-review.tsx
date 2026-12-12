import { Form, Head, Link } from '@inertiajs/react';
import { Eye, FileText, Upload } from 'lucide-react';
import type { KycStanding } from '@/components/admin/kyc-standing-card';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import TextArea from '@/components/forms/text-area';
import BatchReview from '@/components/kyc/batch-review';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { index, show } from '@/routes/admin/suppliers';
import { store as approval } from '@/routes/admin/suppliers/approval';
import {
    evidenceReview,
    evidenceValue,
    manage as manageKyc,
} from '@/routes/admin/suppliers/kyc';
import { store as correction } from '@/routes/admin/suppliers/kyc/correction';
import { show as documentShow } from '@/routes/admin/suppliers/kyc/documents';
import { store as rejection } from '@/routes/admin/suppliers/rejection';
import type { KycBatchForReview } from '@/types';
import {
    DocumentStatusSection,
    type DocumentStatusRow,
} from './onboarding-sections';

type Props = {
    supplier: {
        id: string;
        reference: string;
        business_name: string;
        status: string;
        status_label: string;
        status_tone: StatusTone;
        can_decide: boolean;
        can_upload_kyc_document: boolean;
    };
    kyc: KycStanding;
    round: {
        id: string;
        status_label: string;
        awaits_review: boolean;
        can_request_correction: boolean;
        documents: {
            id: string;
            type: string;
            label: string;
            original_name: string;
            size_bytes: number;
            mime_type: string;
        }[];
        fields: { label: string; value: string }[];
        missing_required: string[];
    } | null;
    /** A round on a batch version (D30), reviewed group by group; null for the flat list. */
    batch?: KycBatchForReview | null;
    /** Each document's standing after review: verdict, valid-until date, staff note. */
    documents?: DocumentStatusRow[];
};

const RAW_ROOT =
    'border-input focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm';

/**
 * A vendor's KYC review, on its own page: what they sent, group by group or as
 * a list, each document's standing, and the decisions. Uploading for them is
 * on Manage KYC, linked from here.
 */
export default function SupplierKycReview({
    supplier,
    kyc,
    round,
    batch = null,
    documents = [],
}: Props) {
    const { t, locale } = useTranslation();
    const decisionsOpen = Boolean(round?.awaits_review && supplier.can_decide);
    // Documents nobody has sent yet say nothing a reviewer needs here.
    const reviewed = documents.filter((doc) => doc.status !== 'not_submitted');

    const formatSize = (bytes: number) =>
        bytes < 1024
            ? `${bytes} B`
            : `${Math.round(bytes / 1024).toLocaleString(locale)} KB`;

    const decisionForm = (
        route: { form: (id: string) => object },
        label: string,
        fields: { name: string; label: string; required?: boolean }[],
        variant: 'default' | 'destructive' | 'outline' = 'default',
    ) => (
        <Form
            {...(route.form(supplier.id) as object)}
            options={{ preserveScroll: true }}
            className="space-y-3"
        >
            {({
                processing,
                errors,
            }: {
                processing: boolean;
                errors: Record<string, string>;
            }) => (
                <>
                    {fields.map((field) => (
                        <FormField
                            key={field.name}
                            label={field.label}
                            error={errors[field.name]}
                            required={field.required}
                        >
                            {(control) =>
                                field.name === 'reason' ? (
                                    <Input
                                        {...control}
                                        name={field.name}
                                        maxLength={1000}
                                        required={field.required}
                                    />
                                ) : (
                                    <TextArea
                                        {...control}
                                        name={field.name}
                                        rows={2}
                                        maxLength={1000}
                                        className={RAW_ROOT}
                                        required={field.required}
                                    />
                                )
                            }
                        </FormField>
                    ))}
                    {/* Rejecting and suspending ask "Are you sure?" first. */}
                    {variant === 'destructive' ? (
                        <ConfirmButton
                            type="submit"
                            variant={variant}
                            className="w-full gap-2"
                            disabled={processing}
                            aria-busy={processing || undefined}
                            confirm={{ confirmLabel: label }}
                        >
                            {processing && <Spinner className="size-3.5" />}
                            {label}
                        </ConfirmButton>
                    ) : (
                        <SubmitButton
                            processing={processing}
                            variant={variant}
                            className="w-full"
                        >
                            {label}
                        </SubmitButton>
                    )}
                </>
            )}
        </Form>
    );

    return (
        <>
            <Head
                title={t('kyc.review_page.title', {
                    name: supplier.business_name,
                })}
            />

            <PageContainer>
                <PageHeader
                    title={t('kyc.review_page.title', {
                        name: supplier.business_name,
                    })}
                    back={{
                        href: show(supplier.id, { query: { tab: 'kyc' } }),
                        label: t('kyc.review_page.back'),
                    }}
                    meta={
                        <>
                            <span className="text-muted-foreground font-mono text-xs">
                                {supplier.reference}
                            </span>
                            <StatusPill
                                tone={kyc.status_tone}
                                label={kyc.status_label}
                            />
                            {kyc.batch && (
                                <span className="text-muted-foreground text-xs">
                                    {kyc.batch}
                                </span>
                            )}
                        </>
                    }
                    actions={
                        supplier.can_upload_kyc_document && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={manageKyc(supplier.id)}>
                                    <Upload aria-hidden="true" />
                                    {t('kyc.manage.action')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {round !== null && round.missing_required.length > 0 && (
                    <Notice tone="warning">
                        {t('supplier.admin.suppliers.missing_required', {
                            items: round.missing_required.join(', '),
                        })}
                    </Notice>
                )}

                {batch && (
                    <BatchReview
                        batch={batch}
                        withExpiry
                        verdictUrl={evidenceReview.url(supplier.id)}
                        documentUrl={(id) =>
                            documentShow.url([supplier.id, id])
                        }
                        revealUrl={(requirement, slot) =>
                            evidenceValue.url(supplier.id, {
                                query: { requirement, slot },
                            })
                        }
                    />
                )}

                {!batch && (
                    <SectionCard title={t('supplier.admin.suppliers.evidence')}>
                        {round !== null && round.fields.length > 0 && (
                            <dl className="border-border mb-4 grid gap-3 border-b pb-4 text-sm sm:grid-cols-2">
                                {round.fields.map((field) => (
                                    <div key={field.label}>
                                        <dt className="text-muted-foreground text-xs">
                                            {field.label}
                                        </dt>
                                        <dd className="font-medium break-words">
                                            {field.value}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}

                        {round !== null &&
                            round.missing_required.length > 0 && (
                                <p
                                    role="alert"
                                    className="text-danger mb-4 text-sm font-medium"
                                >
                                    {t(
                                        'supplier.admin.suppliers.missing_required',
                                        {
                                            items: round.missing_required.join(
                                                ', ',
                                            ),
                                        },
                                    )}
                                </p>
                            )}

                        {round === null ||
                        (round.documents.length === 0 &&
                            round.fields.length === 0) ? (
                            <p className="text-muted-foreground text-sm">
                                {t('supplier.admin.suppliers.no_evidence')}
                            </p>
                        ) : (
                            <ul className="divide-border divide-y">
                                {round.documents.map((document) => (
                                    <li
                                        key={document.id}
                                        className="flex flex-wrap items-center gap-3 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        <FileText
                                            className="text-muted-foreground size-4 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">
                                                {document.label}
                                            </p>
                                            <p className="text-muted-foreground truncate text-xs">
                                                {document.original_name} ·{' '}
                                                {formatSize(
                                                    document.size_bytes,
                                                )}
                                            </p>
                                        </div>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            asChild
                                        >
                                            <a
                                                href={documentShow.url([
                                                    supplier.id,
                                                    document.id,
                                                ])}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <Eye
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                                {t(
                                                    'supplier.admin.suppliers.view_document',
                                                )}
                                            </a>
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                )}

                <DocumentStatusSection documents={reviewed} />

                {decisionsOpen && round && (
                    <SectionCard
                        title={t('supplier.admin.suppliers.decision')}
                        description={t(
                            'supplier.admin.suppliers.decision_help',
                        )}
                    >
                        <div className="grid gap-6 md:grid-cols-3">
                            {decisionForm(
                                approval,
                                t('supplier.admin.suppliers.approve'),
                                [
                                    {
                                        name: 'note',
                                        label: t(
                                            'supplier.admin.suppliers.note',
                                        ),
                                    },
                                ],
                            )}
                            {round.can_request_correction &&
                                decisionForm(
                                    correction,
                                    t(
                                        'supplier.admin.suppliers.request_correction',
                                    ),
                                    [
                                        {
                                            name: 'feedback',
                                            label: t(
                                                'supplier.admin.suppliers.feedback',
                                            ),
                                            // On a batch the rejected slots and
                                            // their notes are added, so it may be empty.
                                            required: !batch,
                                        },
                                    ],
                                    'outline',
                                )}
                            {decisionForm(
                                rejection,
                                t('supplier.admin.suppliers.reject'),
                                [
                                    {
                                        name: 'reason',
                                        label: t(
                                            'supplier.admin.suppliers.reason',
                                        ),
                                        required: true,
                                    },
                                    {
                                        name: 'note',
                                        label: t(
                                            'supplier.admin.suppliers.note',
                                        ),
                                    },
                                ],
                                'destructive',
                            )}
                        </div>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}

SupplierKycReview.layout = {
    breadcrumbs: [{ title: 'nav.suppliers', href: index() }],
};
