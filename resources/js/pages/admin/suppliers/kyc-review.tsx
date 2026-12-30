import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Eye, FileText, Upload } from '@/components/icons';
import type { KycStanding } from '@/components/admin/kyc-standing-card';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import TextArea from '@/components/forms/text-area';
import BatchReview from '@/components/kyc/batch-review';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { index, show } from '@/routes/admin/suppliers';
import { store as approval } from '@/routes/admin/suppliers/approval';
import {
    evidenceReview,
    evidenceValue,
    manage as manageKyc,
    section as sectionDecision,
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
        /** Asked to verify again while active (D114): sent back, never rejected. */
        is_reverification?: boolean;
        can_reject?: boolean;
        request_instructions?: string | null;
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

/**
 * One field of a decision. None is required: a blank reason is filled in by
 * the server, and a blank message to the Vendor sends `fallback`, shown in the
 * box (Project Owner, 2026-12-18).
 */
type DecisionField = { name: string; label: string; fallback?: string };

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

    type Decision = {
        key: 'approve' | 'correct' | 'reject';
        label: string;
        route: { form: (id: string) => object };
        fields: DecisionField[];
        variant: 'default' | 'destructive' | 'outline';
    };
    const decisions: Decision[] = [
        {
            key: 'approve',
            label: t('supplier.admin.suppliers.approve'),
            route: approval,
            fields: [
                { name: 'note', label: t('supplier.admin.suppliers.note') },
            ],
            variant: 'default',
        },
        ...(round?.can_request_correction
            ? [
                  {
                      key: 'correct' as const,
                      label: t('supplier.admin.suppliers.request_correction'),
                      route: correction,
                      fields: [
                          {
                              name: 'feedback',
                              label: t('supplier.admin.suppliers.feedback'),
                              // Left empty: on a batch, the items rejected and
                              // their notes; otherwise a default message.
                              fallback:
                                  batch && batch.review.corrections.length > 0
                                      ? batch.review.corrections.join('\n')
                                      : t('reasons.sent_back.kyc_resubmit'),
                          },
                      ],
                      variant: 'default' as const,
                  },
              ]
            : []),
        ...(round?.can_reject === false
            ? []
            : [
                  {
                      key: 'reject' as const,
                      label: t('supplier.admin.suppliers.reject'),
                      route: rejection,
                      fields: [
                          {
                              name: 'reason',
                              label: t('supplier.admin.suppliers.reason'),
                          },
                          {
                              name: 'note',
                              label: t('supplier.admin.suppliers.note'),
                          },
                      ],
                      variant: 'destructive' as const,
                  },
              ]),
    ];
    const [choice, setChoice] = useState<Decision['key']>('approve');

    const decisionForm = (
        route: { form: (id: string) => object },
        label: string,
        fields: DecisionField[],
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
                            description={
                                field.fallback
                                    ? t('reasons.left_empty')
                                    : undefined
                            }
                            error={errors[field.name]}
                        >
                            {(control) =>
                                field.name === 'reason' ? (
                                    <ReasonTextarea
                                        context="kyc"
                                        {...control}
                                        name={field.name}
                                        maxLength={1000}
                                    />
                                ) : (
                                    <TextArea
                                        {...control}
                                        name={field.name}
                                        rows={2}
                                        maxLength={1000}
                                        className={RAW_ROOT}
                                        placeholder={field.fallback}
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

                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] xl:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="min-w-0 space-y-4 sm:space-y-6">
                        {round !== null &&
                            round.missing_required.length > 0 && (
                                <Notice tone="warning">
                                    {t(
                                        'supplier.admin.suppliers.missing_required',
                                        {
                                            items: round.missing_required.join(
                                                ', ',
                                            ),
                                        },
                                    )}
                                </Notice>
                            )}

                        {batch && (
                            <BatchReview
                                batch={batch}
                                withExpiry
                                verdictUrl={evidenceReview.url(supplier.id)}
                                sectionUrl={sectionDecision.url(supplier.id)}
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
                            <SectionCard
                                title={t('supplier.admin.suppliers.evidence')}
                            >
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
                                        {t(
                                            'supplier.admin.suppliers.no_evidence',
                                        )}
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
                                                        {document.original_name}{' '}
                                                        ·{' '}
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
                    </div>

                    <aside className="space-y-4 sm:space-y-6 lg:sticky lg:top-[calc(var(--header-height)+1.5rem)] lg:self-start">
                        {decisionsOpen && round && (
                            <SectionCard
                                title={t('supplier.admin.suppliers.decision')}
                                description={t(
                                    'supplier.admin.suppliers.decision_help',
                                )}
                            >
                                <div
                                    className="space-y-4"
                                    data-test="vendor-decision"
                                >
                                    {round.is_reverification && (
                                        <Notice
                                            tone="info"
                                            title={t(
                                                'supplier.reverification.asked_title',
                                            )}
                                            data-test="vendor-reverification"
                                        >
                                            {round.request_instructions && (
                                                <p className="whitespace-pre-line">
                                                    {round.request_instructions}
                                                </p>
                                            )}
                                        </Notice>
                                    )}
                                    {/* Choose first, as on a Partner's review: the
                                choice decides which fields it needs. */}
                                    <fieldset className="grid gap-1.5">
                                        <legend className="mb-1.5 text-sm font-medium">
                                            {t(
                                                'supplier.admin.suppliers.decision',
                                            )}
                                        </legend>
                                        {decisions.map((decision) => (
                                            <label
                                                key={decision.key}
                                                className="border-border hover:bg-muted/50 has-checked:border-brand-border has-checked:bg-brand-subtle flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm"
                                            >
                                                <input
                                                    type="radio"
                                                    name="vendor-decision"
                                                    value={decision.key}
                                                    className="accent-brand"
                                                    checked={
                                                        choice === decision.key
                                                    }
                                                    onChange={() =>
                                                        setChoice(decision.key)
                                                    }
                                                />
                                                {decision.label}
                                            </label>
                                        ))}
                                    </fieldset>

                                    {decisions
                                        .filter(
                                            (decision) =>
                                                decision.key === choice,
                                        )
                                        .map((decision) => (
                                            <div key={decision.key}>
                                                {decisionForm(
                                                    decision.route,
                                                    decision.label,
                                                    decision.fields,
                                                    decision.variant,
                                                )}
                                            </div>
                                        ))}
                                </div>
                            </SectionCard>
                        )}
                    </aside>
                </div>
            </PageContainer>
        </>
    );
}

SupplierKycReview.layout = {
    breadcrumbs: [{ title: 'nav.suppliers', href: index() }],
};
