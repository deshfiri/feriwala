import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import {
    BadgeCheck,
    CreditCard,
    FileCheck2,
    MailCheck,
    PauseCircle,
    PlayCircle,
    Undo2,
} from '@/components/icons';
import AccountSummary from '@/components/admin/account-summary';
import ApplicationDetails, {
    type ApplicationEditForm,
    type SubmittedApplication,
} from '@/components/application/application-details';
import ConfirmButton from '@/components/confirm/confirm-button';
import {
    KycAddress,
    KycBusinessNumbers,
    KycPersonalId,
} from '@/components/kyc/kyc-card-facts';
import type { KycFacts, SubmittedKyc } from '@/components/kyc/submitted-kyc';
import NativeSelect from '@/components/forms/native-select';
import ReasonDialog from '@/components/forms/reason-dialog';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import SendBackPanel, {
    type SendBackOptions,
} from '@/pages/admin/activations/send-back-panel';
import {
    approve,
    domainCheck,
    hold,
    index,
    suspend,
} from '@/routes/admin/activations';
import type {
    AccountHistoryEntry,
    ActivationAccount,
    ActivationCondition,
} from '@/types';

const CONDITION_ICONS = {
    verified: MailCheck,
    kyc: BadgeCheck,
    payment: CreditCard,
    application: FileCheck2,
} as const;

/**
 * One account at the activation gate (§5.1, §44), laid out as Banij's other
 * detail pages (D117): the four conditions as figures, what the partner gave
 * beside its evidence, and the decision on the right.
 *
 * Wrong details are either corrected here by Banij, on the same records the
 * partner filled in, or sent back field by field, each with a note the
 * partner reads beside it. There is still no "reject" (§5.3): an account at
 * the gate is activated, sent back, held for a person to decide, or
 * suspended.
 */
export default function AdminActivationsShow({
    account,
    conditions,
    history,
    application,
    kyc,
    send_back,
    edit = null,
}: {
    account: ActivationAccount;
    conditions: ActivationCondition[];
    history: AccountHistoryEntry[];
    /** What the partner submitted (D39). */
    application?: SubmittedApplication;
    /** What they gave with their documents, for the same cards (D130). */
    kyc?: {
        round: string | null;
        facts: KycFacts;
        address: SubmittedKyc['address'];
        can_reveal: boolean;
    };
    send_back?: SendBackOptions;
    edit?: ApplicationEditForm | null;
}) {
    const { t, locale } = useTranslation();
    const [panel, setPanel] = useState<
        'send_back' | 'hold' | 'release' | 'suspend' | null
    >(null);

    const formatDateTime = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleString(locale);

    const correction = application?.correction ?? null;
    const canSendBack = send_back?.allowed ?? false;
    const revealing = {
        round: kyc?.round,
        allowed: kyc?.can_reveal ?? false,
    };

    return (
        <>
            <Head title={t('activation.detail.title')} />

            <PageContainer>
                <PageHeader
                    back={{
                        href: index(),
                        label: t('activation.detail.back_to_queue'),
                    }}
                    title={account.name}
                    description={t('activation.detail.subtitle', {
                        owner: account.owner ?? '—',
                        at: formatDateTime(account.registered_at),
                    })}
                    meta={
                        <StatusPill
                            tone={account.status_tone}
                            label={account.status_label}
                        />
                    }
                />

                {/* An open correction is the first thing to know: the
                    partner has it, and the account waits on them. */}
                {correction && (
                    <Notice
                        tone="warning"
                        title={t('activation.send_back.open_title')}
                    >
                        {correction.fields && correction.fields.length > 0 && (
                            <ul className="mb-2 list-disc space-y-0.5 pl-5">
                                {correction.fields.map((field) => (
                                    <li key={field.key}>
                                        <span className="font-medium">
                                            {field.label}
                                        </span>
                                        {field.note && `: ${field.note}`}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {correction.feedback && <p>{correction.feedback}</p>}
                    </Notice>
                )}

                {account.is_held && (
                    <Notice
                        tone="info"
                        title={t('activation.hold.held_by', {
                            name: account.held_by ?? '—',
                            at: formatDateTime(account.held_at),
                        })}
                    >
                        <p className="break-words">{account.hold_reason}</p>
                    </Notice>
                )}

                {/* The same thin figure cards as a partner's account page
                    (D120): each says its answer in a word or two. */}
                <AccountSummary
                    items={conditions.map((condition) => ({
                        key: condition.key,
                        label: t(`activation.conditions.${condition.key}`),
                        value: t(`activation.state.${condition.state}`),
                        icon:
                            CONDITION_ICONS[
                                condition.key as keyof typeof CONDITION_ICONS
                            ] ?? BadgeCheck,
                        tone: condition.met ? 'success' : 'warning',
                    }))}
                />

                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-3">
                    <div className="space-y-4 sm:space-y-6 lg:col-span-2">
                        {application && (
                            <ApplicationDetails
                                accountId={account.id}
                                application={application}
                                edit={edit}
                                dateOfBirth={kyc?.facts.date_of_birth}
                                address={
                                    <KycAddress
                                        {...revealing}
                                        address={kyc?.address}
                                        recorded={application.personal.address}
                                    />
                                }
                                personalId={
                                    <KycPersonalId
                                        {...revealing}
                                        facts={kyc?.facts}
                                    />
                                }
                                businessExtra={
                                    <KycBusinessNumbers
                                        {...revealing}
                                        facts={kyc?.facts}
                                    />
                                }
                                tradeLicence={
                                    kyc?.facts.trade_licence_number?.preview
                                }
                                domainExtra={
                                    account.can_hold &&
                                    application.domain.address ? (
                                        <DomainCheckForm
                                            accountId={account.id}
                                        />
                                    ) : undefined
                                }
                            />
                        )}
                    </div>

                    {/* On a phone the decision follows what it is about,
                        before the history. */}
                    <aside className="lg:col-span-1 lg:row-span-2">
                        <div className="space-y-4 lg:sticky lg:top-20">
                            <SectionCard title={t('activation.decision.title')}>
                                <div className="space-y-4">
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

                                    {account.can_approve && (
                                        <Form
                                            {...approve.form(account.id)}
                                            className="space-y-2"
                                        >
                                            {({ errors, processing }) => (
                                                <>
                                                    <Label htmlFor="approve-note">
                                                        {t(
                                                            'activation.decision.note',
                                                        )}
                                                    </Label>
                                                    <Textarea
                                                        id="approve-note"
                                                        name="note"
                                                        rows={2}
                                                        placeholder={t(
                                                            'placeholder.their_note',
                                                        )}
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.activation ??
                                                            errors.note
                                                        }
                                                    />
                                                    <ConfirmButton
                                                        type="submit"
                                                        className="w-full gap-2"
                                                        disabled={
                                                            processing ||
                                                            !account.is_ready
                                                        }
                                                        confirm={{
                                                            destructive: false,
                                                            title: t(
                                                                'activation.decision.approve_confirm',
                                                            ),
                                                            confirmLabel: t(
                                                                'activation.decision.approve',
                                                            ),
                                                        }}
                                                    >
                                                        {processing && (
                                                            <Spinner className="size-3.5" />
                                                        )}
                                                        {t(
                                                            'activation.decision.approve',
                                                        )}
                                                    </ConfirmButton>
                                                </>
                                            )}
                                        </Form>
                                    )}

                                    {canSendBack && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className="w-full"
                                            onClick={() =>
                                                setPanel('send_back')
                                            }
                                        >
                                            <Undo2 aria-hidden="true" />
                                            {t('activation.send_back.open')}
                                        </Button>
                                    )}

                                    {account.can_hold && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            className="w-full"
                                            onClick={() =>
                                                setPanel(
                                                    account.is_held
                                                        ? 'release'
                                                        : 'hold',
                                                )
                                            }
                                        >
                                            {account.is_held ? (
                                                <PlayCircle aria-hidden="true" />
                                            ) : (
                                                <PauseCircle aria-hidden="true" />
                                            )}
                                            {account.is_held
                                                ? t('activation.hold.release')
                                                : t('activation.hold.hold')}
                                        </Button>
                                    )}

                                    {account.can_suspend && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            className="text-danger w-full"
                                            onClick={() => setPanel('suspend')}
                                        >
                                            {t('activation.decision.suspend')}
                                        </Button>
                                    )}

                                    {!account.can_approve &&
                                        !canSendBack &&
                                        !account.can_suspend && (
                                            <p className="text-muted-foreground text-sm">
                                                {t(
                                                    'activation.decision.not_permitted',
                                                )}
                                            </p>
                                        )}
                                </div>
                            </SectionCard>
                        </div>
                    </aside>

                    <div className="lg:col-span-2">
                        <SectionCard title={t('activation.detail.history')}>
                            <History
                                history={history}
                                formatDateTime={formatDateTime}
                            />
                        </SectionCard>
                    </div>
                </div>
            </PageContainer>

            {send_back && canSendBack && (
                <SendBackPanel
                    accountId={account.id}
                    options={send_back}
                    open={panel === 'send_back'}
                    onClose={() => setPanel(null)}
                />
            )}

            <ReasonDialog
                open={panel === 'hold'}
                onClose={() => setPanel(null)}
                title={t('activation.hold.title')}
                description={t('activation.hold.open_help')}
                form={hold.form(account.id)}
                confirmLabel={t('activation.hold.hold')}
                context="activation_hold"
            />
            <ReasonDialog
                open={panel === 'release'}
                onClose={() => setPanel(null)}
                title={t('activation.hold.release')}
                description={t('activation.hold.held_help')}
                form={hold.form(account.id, { query: { release: '1' } })}
                confirmLabel={t('activation.hold.release')}
                context="activation_hold"
            />
            <ReasonDialog
                open={panel === 'suspend'}
                onClose={() => setPanel(null)}
                title={t('activation.decision.suspend_title')}
                description={t('activation.decision.suspend_help')}
                form={suspend.form(account.id)}
                confirmLabel={t('activation.decision.suspend')}
                destructive
                context="activation_suspend"
            />
        </>
    );
}

/** Staff's manual availability check of the preferred domain (D39); buys nothing. */
function DomainCheckForm({ accountId }: { accountId: string }) {
    const { t } = useTranslation();

    return (
        <Form
            {...domainCheck.form(accountId)}
            options={{ preserveScroll: true }}
            className="flex flex-wrap items-center gap-2"
        >
            {({ processing, errors }) => (
                <>
                    <NativeSelect
                        name="result"
                        size="sm"
                        className="w-auto"
                        defaultValue="available"
                        aria-label={t('activation.details.domain_check')}
                    >
                        <option value="available">
                            {t('activation.application.mark_available')}
                        </option>
                        <option value="unavailable">
                            {t('activation.application.mark_unavailable')}
                        </option>
                    </NativeSelect>
                    <ConfirmButton
                        type="submit"
                        size="sm"
                        variant="outline"
                        disabled={processing}
                        confirm={{ destructive: false }}
                    >
                        {t('activation.application.record_check')}
                    </ConfirmButton>
                    <InputError message={errors.result} />
                </>
            )}
        </Form>
    );
}

function History({
    history,
    formatDateTime,
}: {
    history: AccountHistoryEntry[];
    formatDateTime: (value: string | null) => string;
}) {
    const { t } = useTranslation();

    if (history.length === 0) {
        return (
            <p className="text-muted-foreground text-sm">
                {t('activation.detail.no_history')}
            </p>
        );
    }

    return (
        <PagedList items={history} pageKey="history_page" bleed>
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
                                <span className="text-muted-foreground text-sm">
                                    {entry.changed_by ??
                                        t('activation.detail.system')}{' '}
                                    · {formatDateTime(entry.created_at)}
                                </span>
                            </div>
                            {entry.reason && (
                                <p className="text-sm">{entry.reason}</p>
                            )}
                            {entry.user_visible_note && (
                                <p className="text-muted-foreground text-sm">
                                    {entry.user_visible_note}
                                </p>
                            )}
                            {entry.internal_note && (
                                <p className="text-muted-foreground text-sm">
                                    <span className="font-medium">
                                        {t(
                                            'activation.detail.internal_note_label',
                                        )}
                                        :
                                    </span>{' '}
                                    {entry.internal_note}
                                </p>
                            )}
                        </li>
                    ))}
                </ol>
            )}
        </PagedList>
    );
}
