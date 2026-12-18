import { Form, Head } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import CountryText from '@/components/country-text';
import PhoneText from '@/components/phone-text';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import {
    approve,
    hold,
    index,
    requestResubmission,
    suspend,
} from '@/routes/admin/activations';
import type {
    AccountHistoryEntry,
    ActivationAccount,
    ActivationCondition,
    ActivationOutcome,
} from '@/types';
import ReasonTextarea from '@/components/forms/reason-textarea';
import PagedList from '@/components/paged-list';
import ApplicationReview, {
    type SubmittedApplication,
} from '@/pages/admin/activations/application-review';

const textareaClasses =
    'border-input focus-visible:border-ring focus-visible:ring-ring/50 aria-invalid:border-destructive w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

/**
 * One account at the activation gate (§5.1, §44).
 *
 * The conditions are shown with their evidence rather than as three ticks: an
 * administrator taking responsibility for letting someone onto the platform
 * should see what they are relying on.
 *
 * There is no "reject" here because §5.3 does not have one. From approval
 * pending an account can only be activated, sent back for corrections, or
 * suspended — and the last two mean genuinely different things, so they are
 * offered as different decisions rather than one button called Reject.
 */
export default function AdminActivationsShow({
    account,
    conditions,
    history,
    application,
    correction_sections = [],
    can_request_correction = false,
}: {
    account: ActivationAccount;
    conditions: ActivationCondition[];
    history: AccountHistoryEntry[];
    /** What the partner submitted (D39). */
    application?: SubmittedApplication;
    correction_sections?: string[];
    can_request_correction?: boolean;
}) {
    const { t, locale } = useTranslation();

    // Only the decisions this reviewer actually holds. Offering a control that
    // will be refused wastes their time and tells them nothing about why.
    const available: ActivationOutcome[] = [
        ...(account.can_approve ? (['approve'] as const) : []),
        ...(account.can_request_resubmission ? (['corrections'] as const) : []),
        ...(account.can_suspend ? (['suspend'] as const) : []),
    ];

    const [outcome, setOutcome] = useState<ActivationOutcome>(
        available[0] ?? 'approve',
    );

    const formatDateTime = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleString(locale);

    return (
        <>
            <Head title={t('activation.detail.title')} />

            <PageContainer>
                <PageHeader
                    back={{
                        href: index(),
                        label: t('activation.detail.back_to_queue'),
                    }}
                    title={t('activation.detail.title')}
                    description={account.name}
                    meta={
                        <StatusPill
                            tone={account.status_tone}
                            label={account.status_label}
                        />
                    }
                />

                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-3">
                    <div className="space-y-4 sm:space-y-6 lg:col-span-2">
                        <SectionCard title={t('activation.detail.account')}>
                            <dl className="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                                {(
                                    [
                                        ['Business', account.name],
                                        ['Owner', account.owner],
                                        ['Email', account.email],
                                        [
                                            'Mobile',
                                            <PhoneText
                                                key="mobile"
                                                number={account.mobile}
                                            />,
                                        ],
                                        [
                                            'Country',
                                            <CountryText
                                                key="country"
                                                country={account.country}
                                            />,
                                        ],
                                        [
                                            t(
                                                'activation.detail.registered_at',
                                            ),
                                            formatDateTime(
                                                account.registered_at,
                                            ),
                                        ],
                                    ] as [string, ReactNode][]
                                ).map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-muted-foreground text-xs">
                                            {label}
                                        </dt>
                                        <dd className="font-medium break-words">
                                            {value ?? '—'}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </SectionCard>

                        <SectionCard
                            title={t('activation.detail.conditions')}
                            description={t('activation.detail.conditions_help')}
                        >
                            <ul className="divide-border divide-y">
                                {conditions.map((condition) => (
                                    <li
                                        key={condition.key}
                                        className="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0"
                                    >
                                        {/* Icon and wording both carry the
                                            state — never colour alone (§33.9). */}
                                        {condition.met ? (
                                            <Check
                                                className="text-success size-4 shrink-0"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <X
                                                className="text-danger size-4 shrink-0"
                                                aria-hidden="true"
                                            />
                                        )}

                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-medium">
                                                {condition.label}
                                            </p>
                                            {condition.detail && (
                                                <p className="text-muted-foreground truncate text-xs">
                                                    {condition.detail}
                                                </p>
                                            )}
                                        </div>

                                        <span className="text-muted-foreground text-xs">
                                            {condition.met
                                                ? t('activation.detail.met')
                                                : t('activation.detail.unmet')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        {application && (
                            <ApplicationReview
                                accountId={account.id}
                                application={application}
                                sections={correction_sections}
                                canRequestCorrection={can_request_correction}
                            />
                        )}

                        {/*
                            Why this account is still here (D27). A ready
                            account is normally activated by the platform
                            itself, so a reviewer seeing one at the gate needs
                            to know whether it is held — and by whom, and why.
                        */}
                        {account.can_hold && (
                            <SectionCard
                                title={t('activation.hold.title')}
                                description={t(
                                    account.is_held
                                        ? 'activation.hold.held_help'
                                        : 'activation.hold.open_help',
                                )}
                            >
                                {account.is_held && (
                                    <Notice
                                        tone="warning"
                                        inset
                                        className="mb-4"
                                        title={t('activation.hold.held_by', {
                                            name: account.held_by ?? '—',
                                            at: formatDateTime(account.held_at),
                                        })}
                                    >
                                        <p className="break-words">
                                            {account.hold_reason}
                                        </p>
                                    </Notice>
                                )}

                                <Form
                                    {...hold.form(account.id)}
                                    className="space-y-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="release"
                                                value={
                                                    account.is_held ? '1' : '0'
                                                }
                                            />
                                            <FormField
                                                label={t(
                                                    'activation.hold.reason',
                                                )}
                                                error={errors.reason}
                                                required
                                            >
                                                {(field) => (
                                                    <ReasonTextarea
                                                        context="activation_hold"
                                                        {...field}
                                                        name="reason"
                                                        required
                                                    />
                                                )}
                                            </FormField>
                                            {account.is_held ? (
                                                <SubmitButton
                                                    processing={processing}
                                                    variant="default"
                                                >
                                                    {t(
                                                        'activation.hold.release',
                                                    )}
                                                </SubmitButton>
                                            ) : (
                                                <ConfirmButton
                                                    type="submit"
                                                    variant="outline"
                                                    className="w-full gap-2 sm:w-auto"
                                                    disabled={processing}
                                                    aria-busy={
                                                        processing || undefined
                                                    }
                                                    confirm={{
                                                        confirmLabel: t(
                                                            'activation.hold.hold',
                                                        ),
                                                    }}
                                                >
                                                    {processing && (
                                                        <Spinner className="size-3.5" />
                                                    )}
                                                    {t('activation.hold.hold')}
                                                </ConfirmButton>
                                            )}
                                        </>
                                    )}
                                </Form>
                            </SectionCard>
                        )}

                        <SectionCard title={t('activation.detail.history')}>
                            {history.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('activation.detail.no_history')}
                                </p>
                            ) : (
                                <PagedList
                                    items={history}
                                    pageKey="history_page"
                                    bleed
                                >
                                    {(rows) => (
                                        <ol className="divide-border divide-y">
                                            {rows.map((entry, position) => (
                                                <li
                                                    key={`${entry.created_at}-${position}`}
                                                    className="space-y-1 py-3 first:pt-0 last:pb-0"
                                                >
                                                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                                                        <span className="text-sm font-medium">
                                                            {entry.to_status}
                                                        </span>
                                                        <span className="text-muted-foreground text-xs">
                                                            {/* An automatic change has
                                                        no person behind it, and
                                                        saying so is clearer
                                                        than an em dash. */}
                                                            {entry.changed_by ??
                                                                'System'}{' '}
                                                            ·{' '}
                                                            {formatDateTime(
                                                                entry.created_at,
                                                            )}
                                                        </span>
                                                    </div>

                                                    {entry.reason && (
                                                        <p className="text-sm">
                                                            {entry.reason}
                                                        </p>
                                                    )}

                                                    {entry.user_visible_note && (
                                                        <p className="text-muted-foreground text-sm">
                                                            {
                                                                entry.user_visible_note
                                                            }
                                                        </p>
                                                    )}

                                                    {entry.internal_note && (
                                                        <p className="text-muted-foreground text-xs">
                                                            <span className="font-medium">
                                                                {t(
                                                                    'activation.detail.internal_note_label',
                                                                )}
                                                                :
                                                            </span>{' '}
                                                            {
                                                                entry.internal_note
                                                            }
                                                        </p>
                                                    )}
                                                </li>
                                            ))}
                                        </ol>
                                    )}
                                </PagedList>
                            )}
                        </SectionCard>
                    </div>

                    <aside className="lg:col-span-1">
                        <SectionCard
                            title={t('activation.decision.title')}
                            description={t('activation.decision.description')}
                        >
                            {available.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('activation.decision.not_permitted')}
                                </p>
                            ) : (
                                <div className="space-y-4">
                                    {/* Listing what is missing beats a disabled
                                        button that will not say why. */}
                                    {!account.is_ready && (
                                        <Notice
                                            tone="warning"
                                            inset
                                            role="alert"
                                            title={t(
                                                'activation.decision.not_ready',
                                            )}
                                        >
                                            <ul className="list-disc space-y-0.5 pl-5">
                                                {account.unmet.map((reason) => (
                                                    <li key={reason}>
                                                        {reason}
                                                    </li>
                                                ))}
                                            </ul>
                                        </Notice>
                                    )}

                                    <fieldset className="grid gap-1.5">
                                        <legend className="mb-1.5 text-sm font-medium">
                                            {t('activation.decision.title')}
                                        </legend>

                                        {available.map((option) => (
                                            <label
                                                key={option}
                                                className="border-border hover:bg-muted/50 has-checked:border-brand-border has-checked:bg-brand-subtle flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm has-disabled:cursor-not-allowed has-disabled:opacity-50"
                                            >
                                                <input
                                                    type="radio"
                                                    name="activation_outcome"
                                                    className="accent-brand"
                                                    checked={outcome === option}
                                                    // Approving an account that
                                                    // does not qualify is the
                                                    // one thing the action will
                                                    // refuse outright.
                                                    disabled={
                                                        option === 'approve' &&
                                                        !account.is_ready
                                                    }
                                                    onChange={() =>
                                                        setOutcome(option)
                                                    }
                                                />
                                                {t(
                                                    `activation.decision.${option}`,
                                                )}
                                            </label>
                                        ))}
                                    </fieldset>

                                    {outcome === 'approve' ? (
                                        <Form
                                            {...approve.form(account.id)}
                                            options={{ preserveScroll: true }}
                                            className="space-y-4"
                                        >
                                            {({ processing, errors }) => (
                                                <>
                                                    <FormField
                                                        label={t(
                                                            'activation.decision.note',
                                                        )}
                                                        error={errors.note}
                                                    >
                                                        {(field) => (
                                                            <textarea
                                                                {...field}
                                                                name="note"
                                                                rows={2}
                                                                maxLength={1000}
                                                                className={
                                                                    textareaClasses
                                                                }
                                                            />
                                                        )}
                                                    </FormField>

                                                    {/* Conditions can come
                                                        undone between this page
                                                        rendering and the submit
                                                        — the action re-checks
                                                        and reports back here. */}
                                                    {errors.activation && (
                                                        <p
                                                            role="alert"
                                                            className="text-danger text-xs font-medium"
                                                        >
                                                            {errors.activation}
                                                        </p>
                                                    )}

                                                    <SubmitButton
                                                        processing={processing}
                                                        disabled={
                                                            !account.is_ready
                                                        }
                                                        className="w-full"
                                                    >
                                                        {t(
                                                            'activation.decision.approve',
                                                        )}
                                                    </SubmitButton>
                                                </>
                                            )}
                                        </Form>
                                    ) : (
                                        <Form
                                            // Its own endpoint per outcome. A
                                            // shared one with an `outcome` field
                                            // would let a correction request and
                                            // a suspension share a permission.
                                            {...(outcome === 'suspend'
                                                ? suspend.form(account.id)
                                                : requestResubmission.form(
                                                      account.id,
                                                  ))}
                                            options={{ preserveScroll: true }}
                                            className="space-y-4"
                                        >
                                            {({ processing, errors }) => (
                                                <>
                                                    {outcome === 'suspend' && (
                                                        <p className="text-muted-foreground text-xs">
                                                            {t(
                                                                'activation.decision.suspend_warning',
                                                            )}
                                                        </p>
                                                    )}

                                                    <FormField
                                                        label={t(
                                                            'activation.decision.reason',
                                                        )}
                                                        description={t(
                                                            'activation.decision.reason_help',
                                                        )}
                                                        error={errors.reason}
                                                        // Suspending is a security
                                                        // matter; a correction
                                                        // request is filled in.
                                                        required={
                                                            outcome ===
                                                            'suspend'
                                                        }
                                                    >
                                                        {(field) => (
                                                            <ReasonTextarea
                                                                context={
                                                                    outcome ===
                                                                    'suspend'
                                                                        ? 'activation_suspend'
                                                                        : 'activation_corrections'
                                                                }
                                                                {...field}
                                                                name="reason"
                                                                maxLength={1000}
                                                            />
                                                        )}
                                                    </FormField>

                                                    {outcome ===
                                                        'corrections' && (
                                                        <FormField
                                                            label={t(
                                                                'activation.decision.feedback',
                                                            )}
                                                            description={t(
                                                                'reasons.left_empty',
                                                            )}
                                                            error={
                                                                errors.feedback
                                                            }
                                                        >
                                                            {(field) => (
                                                                <textarea
                                                                    {...field}
                                                                    name="feedback"
                                                                    placeholder={t(
                                                                        'reasons.sent_back.kyc_resubmit',
                                                                    )}
                                                                    rows={3}
                                                                    maxLength={
                                                                        1000
                                                                    }
                                                                    className={
                                                                        textareaClasses
                                                                    }
                                                                />
                                                            )}
                                                        </FormField>
                                                    )}

                                                    <FormField
                                                        label={t(
                                                            'activation.decision.internal_note',
                                                        )}
                                                        error={
                                                            errors.internal_note
                                                        }
                                                    >
                                                        {(field) => (
                                                            <textarea
                                                                {...field}
                                                                name="internal_note"
                                                                rows={2}
                                                                maxLength={2000}
                                                                className={
                                                                    textareaClasses
                                                                }
                                                            />
                                                        )}
                                                    </FormField>

                                                    {outcome === 'suspend' ? (
                                                        <ConfirmButton
                                                            type="submit"
                                                            variant="destructive"
                                                            className="w-full gap-2"
                                                            disabled={
                                                                processing
                                                            }
                                                            aria-busy={
                                                                processing ||
                                                                undefined
                                                            }
                                                            confirm={{
                                                                description: t(
                                                                    'activation.decision.suspend_warning',
                                                                ),
                                                                confirmLabel: t(
                                                                    'activation.decision.submit',
                                                                ),
                                                            }}
                                                        >
                                                            {processing && (
                                                                <Spinner className="size-3.5" />
                                                            )}
                                                            {t(
                                                                'activation.decision.submit',
                                                            )}
                                                        </ConfirmButton>
                                                    ) : (
                                                        <SubmitButton
                                                            processing={
                                                                processing
                                                            }
                                                            variant="default"
                                                            className="w-full"
                                                        >
                                                            {t(
                                                                'activation.decision.submit',
                                                            )}
                                                        </SubmitButton>
                                                    )}
                                                </>
                                            )}
                                        </Form>
                                    )}
                                </div>
                            )}
                        </SectionCard>
                    </aside>
                </div>
            </PageContainer>
        </>
    );
}

AdminActivationsShow.layout = {
    breadcrumbs: [
        {
            title: 'nav.activation_approvals',
            href: index(),
        },
    ],
};
