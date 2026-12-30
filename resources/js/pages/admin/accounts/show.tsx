import {
    Activity,
    BadgeCheck,
    Building2,
    CalendarDays,
    ExternalLink,
    History,
    KeyRound,
    Lock,
    Package,
    PackageMinus,
    PackagePlus,
    Pencil,
    RefreshCw,
    ShieldCheck,
    Wallet,
} from '@/components/icons';
import RestrictionsPanel, {
    RestrictedPill,
    type RestrictionPanelData,
} from '@/components/restrictions/restrictions-panel';
import {
    remove as removeRestrictions,
    store as storeRestrictions,
    update as updateRestriction,
} from '@/routes/admin/accounts/restrictions';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import ManagedAccountController from '@/actions/App/Http/Controllers/Admin/ManagedAccountController';
import CopyableText from '@/components/copyable-text';
import MoneyAmount from '@/components/money-amount';
import AccountSummary from '@/components/admin/account-summary';
import ClosureCard, {
    type UnsettledItem,
} from '@/components/admin/closure-card';
import SubmittedKycSection, {
    KycFactValue,
    type KycFacts,
    type SubmittedKyc,
} from '@/components/kyc/submitted-kyc';
import KycStandingCard, {
    type KycStanding,
} from '@/components/admin/kyc-standing-card';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import ContactVerificationCard, {
    type VerificationHistoryEntry,
    type ContactState,
} from '@/components/contact-verification-card';
import ContactVerificationController from '@/actions/App/Http/Controllers/Admin/ContactVerificationController';
import Notice from '@/components/notice';
import DetailList, { DetailItem } from '@/components/detail-list';
import ApplicationDetails, {
    type SubmittedApplication,
} from '@/components/application/application-details';
import ActivationStepper from '@/components/onboarding/activation-stepper';
import SectionCard from '@/components/section-card';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { useUrlTab } from '@/hooks/use-url-tab';
import WebsiteLinks, { type WebsiteLink } from '@/components/website-links';
import {
    close,
    index as accountsIndex,
    reactivate,
    reopen,
    suspend,
} from '@/routes/admin/accounts';
import { update as changeSuspension } from '@/routes/admin/accounts/suspension';
import { evidenceValue as kycEvidenceValue } from '@/routes/admin/kyc';
import {
    download as kycDocumentDownload,
    show as kycDocument,
} from '@/routes/kyc/documents';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import type { AccountSubscriptionRow, OnboardingProgress } from '@/types';
import RequestKycUpdateDialog, {
    type ConsequenceOption,
    type RequestBatch,
} from './request-kyc-update-dialog';
import AssignPackageDialog, {
    type AssignablePackage,
} from './assign-package-dialog';
import SignInAccessDialog, { type Person } from './sign-in-access-dialog';
import WithdrawKycRequestDialog from './withdraw-kyc-request-dialog';
import SuspensionControls, {
    SuspensionEnd,
    type Suspension,
} from '@/components/admin/suspension-controls';
import CompleteAccountDialog from './complete-account-dialog';
import RemovePackageDialog from './remove-package-dialog';
import PartnerEditDialog, {
    type PartnerEditPart,
    type ProfileEdit,
} from './partner-edit-dialog';
import AccountTypeDialog, {
    type AccountTypeOption,
} from './account-type-dialog';

type Owner = {
    name: string;
    email: string;
    mobile: string | null;
    country: string | null;
    identity_status: string | null;
    identity_status_label: string | null;
    identity_status_tone: StatusTone | null;
};

type KycRound = {
    id: string;
    opened_at: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    submitted_at: string | null;
    reviewed_at: string | null;
    deadline_at: string | null;
    documents_count: number;
    requirements: { name: string; is_required: boolean }[];
    requested_at: string | null;
    requested_by: string | null;
    request_reason: string | null;
    request_instructions: string | null;
    purpose: string;
    purpose_label: string;
    /** What this round costs the business while it stands (§7.4). */
    consequences: { value: string; label: string; in_force: boolean }[];
    cancelled_at: string | null;
    cancelled_by: string | null;
    cancellation_reason: string | null;
    is_withdrawable: boolean;
};

type Props = {
    /**
     * The business being looked at. Deliberately not called `account`: that name
     * belongs to the shared prop describing the *viewer's* own account, and a
     * page prop would overwrite it for the whole shell.
     */
    business: {
        id: string;
        /** `BJ` and eleven digits; null until `partners:assign-numbers` reaches an older account. */
        partner_number: string | null;
        name: string;
        status: string;
        status_label: string;
        status_tone: StatusTone;
        account_type: string;
        account_type_label: string;
        registered_at: string | null;
        activated_at: string | null;
        owner: Owner | null;
    };
    /**
     * A signed, expiring link that opens this business's own dashboard as its
     * owner, or null when this administrator may not (or there is no owner).
     */
    dashboard_url: string | null;
    account_type_options: AccountTypeOption[];
    status_history: {
        id: number;
        to_status: string | null;
        from_status: string | null;
        changed_by: string | null;
        reason: string | null;
        created_at: string | null;
    }[];
    kyc_rounds: KycRound[];
    subscription: AccountSubscriptionRow | null;
    subscription_history: AccountSubscriptionRow[];
    payments: {
        id: string;
        reference: string;
        status: string;
        status_label: string;
        status_tone: StatusTone;
        purpose: string;
        amount: Money;
        initiated_at: string | null;
        completed_at: string | null;
    }[];
    staff: {
        id: number;
        name: string | null;
        email: string | null;
        role: string;
        role_label: string;
    }[];
    /**
     * Who can sign in, and whether they still can (§6). A different question
     * from `staff`, which is about what somebody may do inside the business.
     */
    people: Person[];
    /** Plans an administrator may grant this account without a sale (§8.3). */
    assignable_packages: AssignablePackage[];
    /** What staff may attach to a re-verification round (§7.4). */
    kyc_consequences: ConsequenceOption[];
    /** Batch templates a re-verification round may be opened against (D30). */
    /** What a verification update may ask for, by batch (the default first). */
    kyc_batches: RequestBatch[];
    /** May choose a batch other than the default. */
    can_choose_kyc_batch?: boolean;
    can: {
        request_kyc_update: boolean;
        withdraw_kyc_request: boolean;
        suspend: boolean;
        reactivate: boolean;
        /** Another end for the suspension it is under (D149). */
        change_suspension: boolean;
        /** Closing the account, or opening a closed one again (D148). */
        close: boolean;
        reopen: boolean;
        /** Stopping single features, changing or ending that (D137). */
        restrict?: boolean;
        complete_manually: boolean;
        upload_kyc_document: boolean;
        verify_kyc_on_the_spot: boolean;
        verify_contact: boolean;
        verify_email?: boolean;
        verify_mobile?: boolean;
        send_verification_code?: boolean;
        manage_identity: boolean;
        waive_activation_payment?: boolean;
        remove_package?: boolean;
    };
    /** Email/mobile standing, including what staff confirmed by hand. */
    contact: ContactState | null;
    verification_history?: VerificationHistoryEntry[];
    verification_links?: { email: string | null; mobile: string | null } | null;
    check_methods?: { value: string; label: string }[];
    /** What each card's Edit starts from (D128, D130); null for someone who may not edit. */
    profile_edit?: ProfileEdit | null;
    /** Everything sent for verification, read-only (D130). */
    kyc_submitted?: SubmittedKyc | null;
    /** The cards' facts: the KYC's own, then numbers staff typed in (D134). */
    kyc_facts?: KycFacts | null;
    can_reveal_kyc?: boolean;
    /** Until when it is suspended, and the lengths to choose from (D149). */
    suspension: Suspension;
    /** What has to be settled before it may be closed (D148). */
    unsettled: UnsettledItem[];
    /** Features stopped without suspending, and their history (D137). */
    restrictions?: RestrictionPanelData | null;
    /** The partner's websites once set up, each opening its page here (D130). */
    websites?: WebsiteLink[];
    blockers: string[];
    /** Where the KYC stands now, as on a vendor's page. */
    kyc: KycStanding;
    /** Where the partner is in setting up (D109); null once activated. */
    onboarding?: OnboardingProgress | null;
    /** Everything the partner gave (D117), from the same records as their forms. */
    application?: SubmittedApplication | null;
    /** How the activation payment was settled, until activation. */
    activation_payment?: string | null;
    activation_review_url?: string | null;
};

/**
 * One trading business, in full (P1-79).
 *
 * The activation queue answers "should this account be let in"; this answers
 * "what is going on with this account" — which is a different question asked
 * about a different set of businesses, long after the first one was settled.
 *
 * Read-only except for the §7.2 verification request (FD-1). Everything else
 * here belongs to a screen that owns it, and duplicating those actions would
 * mean duplicating their guards.
 */
export default function AdminAccountShow({
    business,
    dashboard_url: dashboardUrl,
    account_type_options: accountTypeOptions,
    status_history: statusHistory,
    kyc_rounds: kycRounds,
    subscription,
    payments,
    staff,
    people,
    assignable_packages: assignablePackages,
    kyc_consequences: kycConsequences,
    kyc_batches: kycBatches,
    can_choose_kyc_batch: canChooseKycBatch = false,
    contact,
    verification_history = [],
    verification_links = null,
    check_methods,
    profile_edit: profileEdit = null,
    kyc_submitted: kycSubmitted = null,
    kyc_facts: kycFacts = null,
    can_reveal_kyc: canRevealKyc = false,
    suspension,
    unsettled,
    restrictions = null,
    websites = [],
    can,
    blockers,
    kyc,
    onboarding = null,
    application = null,
    activation_payment: activationPayment = null,
    activation_review_url: activationReviewUrl = null,
}: Props) {
    const [editingPart, setEditingPart] = useState<PartnerEditPart>('personal');
    const [editing, setEditing] = useState(false);
    // Each card's own Edit (D130): no second button in the header.
    const editButton = (part: PartnerEditPart) =>
        profileEdit === null ? undefined : (
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => {
                    setEditingPart(part);
                    setEditing(true);
                }}
                data-test={`edit-${part}`}
            >
                <Pencil aria-hidden="true" />
                {t('account.profile_edit.edit')}
            </Button>
        );
    const [tab, setTab] = useUrlTab(
        ['overview', 'kyc', 'billing', 'people', 'activity'] as const,
        'overview',
    );
    const { t, locale } = useTranslation();
    // What the KYC round gave (D130): numbers masked until revealed, each read recorded.
    const facts = kycFacts ?? kycSubmitted?.facts;
    const kycFact = (
        fact: NonNullable<typeof facts>['id_number'] | undefined,
    ) => (
        <KycFactValue
            fact={fact}
            allowed={canRevealKyc}
            url={(requirement, slot) =>
                kycEvidenceValue.url(kycSubmitted?.round ?? '', {
                    query: { requirement, slot },
                })
            }
        />
    );
    const [requesting, setRequesting] = useState(false);
    /** The round being withdrawn, or null. Holds the row so the dialog can
     *  name which one it is about. */
    const [withdrawing, setWithdrawing] = useState<KycRound | null>(null);
    const [changingAccessFor, setChangingAccessFor] = useState<Person | null>(
        null,
    );
    const [assigning, setAssigning] = useState(false);
    const [removingPackage, setRemovingPackage] = useState(false);
    const [completing, setCompleting] = useState(false);
    const [changingAccountType, setChangingAccountType] = useState(false);
    const [restricting, setRestricting] = useState(false);
    const restrictedCount = restrictions?.in_force.length ?? 0;

    const date = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleDateString(locale);

    const dateTime = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleString(locale);

    return (
        <>
            <Head title={`${business.name} — ${t('account.detail.title')}`} />

            <PageContainer>
                <PageHeader
                    title={business.name}
                    back={{
                        href: accountsIndex(),
                        label: t('account.detail.back'),
                    }}
                    meta={
                        <>
                            {business.partner_number && (
                                <CopyableText
                                    value={business.partner_number}
                                    label={t('account.detail.partner_number')}
                                />
                            )}
                            <StatusPill
                                tone={business.status_tone}
                                label={business.status_label}
                            />
                            <SuspensionEnd suspension={suspension} />
                            {/* Beside the status, never in its place (D137). */}
                            <RestrictedPill
                                count={restrictedCount}
                                onClick={() => setRestricting(true)}
                            />
                            <span className="text-muted-foreground text-xs">
                                {business.account_type_label}
                            </span>
                        </>
                    }
                    actions={
                        <>
                            {/* Opens the owner's own dashboard in a new tab. A
                                signed link, so it is a plain anchor.
                                On a phone this and "Edit details" are square
                                icon buttons (named for a screen reader), so
                                the account's own action keeps the row; from
                                `sm` the worded buttons, as before. */}
                            {dashboardUrl !== null && (
                                <>
                                    <Button
                                        variant="outline"
                                        size="icon"
                                        className="size-8 sm:hidden"
                                        asChild
                                    >
                                        <a
                                            href={dashboardUrl}
                                            target="_blank"
                                            rel="noopener"
                                            title={t(
                                                'account.dashboard_access.open_hint',
                                            )}
                                            aria-label={t(
                                                'account.dashboard_access.open',
                                            )}
                                        >
                                            <ExternalLink
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                        </a>
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="max-sm:hidden"
                                        asChild
                                    >
                                        <a
                                            href={dashboardUrl}
                                            target="_blank"
                                            rel="noopener"
                                            title={t(
                                                'account.dashboard_access.open_hint',
                                            )}
                                        >
                                            <ExternalLink
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                            {t('account.dashboard_access.open')}
                                        </a>
                                    </Button>
                                </>
                            )}

                            {can.complete_manually && (
                                <Button
                                    size="sm"
                                    onClick={() => setCompleting(true)}
                                >
                                    <BadgeCheck
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    {t('account.complete_manually.action')}
                                </Button>
                            )}

                            {restrictions &&
                                (can.restrict || restrictedCount > 0) && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setRestricting(true)}
                                        data-test="restrictions-open"
                                    >
                                        <Lock
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        {t('restriction.panel.action')}
                                    </Button>
                                )}

                            <SuspensionControls
                                can={{
                                    suspend: can.suspend,
                                    change: can.change_suspension,
                                    reactivate: can.reactivate,
                                }}
                                forms={{
                                    suspend: suspend.form(business.id),
                                    change: changeSuspension.form(business.id),
                                    reactivate: reactivate.form(business.id),
                                }}
                                noteName="feedback"
                                suspension={suspension}
                            />
                        </>
                    }
                />

                <AccountSummary
                    items={[
                        {
                            key: 'status',
                            label: t('account.summary.status'),
                            value: business.status_label,
                            icon: Activity,
                            tone: business.status_tone,
                        },
                        {
                            key: 'kyc',
                            label: t('account.summary.kyc'),
                            value: kyc.status_label,
                            hint: kyc.batch ?? undefined,
                            icon: ShieldCheck,
                            tone: kyc.status_tone,
                        },
                        {
                            key: 'package',
                            label: t('account.summary.package'),
                            value:
                                subscription?.package ??
                                t('account.summary.no_package'),
                            hint: subscription?.expires_at
                                ? t('account.summary.until', {
                                      date: date(subscription.expires_at),
                                  })
                                : undefined,
                            icon: Package,
                            tone: 'brand',
                        },
                        {
                            key: 'since',
                            label: t('account.summary.since'),
                            value: date(business.registered_at),
                            hint: business.activated_at
                                ? t('account.summary.activated_on', {
                                      date: date(business.activated_at),
                                  })
                                : undefined,
                            icon: CalendarDays,
                            tone: 'info',
                        },
                    ]}
                />

                <SectionTabs
                    items={[
                        {
                            key: 'overview',
                            label: t('managed_accounts.tabs.overview'),
                            icon: Building2,
                        },
                        {
                            key: 'kyc',
                            label: t('managed_accounts.tabs.kyc'),
                            icon: ShieldCheck,
                        },
                        {
                            key: 'billing',
                            label: t('managed_accounts.tabs.billing'),
                            icon: Wallet,
                        },
                        {
                            key: 'people',
                            label: t('managed_accounts.tabs.people'),
                            icon: KeyRound,
                        },
                        {
                            key: 'activity',
                            label: t('managed_accounts.tabs.activity'),
                            icon: History,
                        },
                    ]}
                    active={tab}
                    onChange={setTab}
                />

                <SectionTabPanel tab="overview" active={tab}>
                    {/* The partner's own stepper, from the same records (D109). */}
                    {onboarding && (
                        <SectionCard
                            title={t('account.detail.onboarding')}
                            description={onboarding.package?.heading}
                            actions={
                                activationReviewUrl ? (
                                    <Button variant="outline" size="sm" asChild>
                                        <Link href={activationReviewUrl}>
                                            {t('account.detail.open_review')}
                                        </Link>
                                    </Button>
                                ) : undefined
                            }
                        >
                            <div className="space-y-4">
                                <ActivationStepper steps={onboarding.steps} />
                                {/* What the partner is waiting on, as they read it. */}
                                {onboarding.blocked_reason && (
                                    <Notice
                                        tone="warning"
                                        inset
                                        title={onboarding.blocked_reason}
                                    >
                                        {(onboarding.corrections ?? []).length >
                                            0 && (
                                            <ul className="mb-1 list-disc space-y-0.5 pl-5">
                                                {(
                                                    onboarding.corrections ?? []
                                                ).map((field) => (
                                                    <li key={field.key}>
                                                        <span className="font-medium">
                                                            {field.label}
                                                        </span>
                                                        {field.note &&
                                                            `: ${field.note}`}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                        {onboarding.feedback && (
                                            <p className="whitespace-pre-line">
                                                {onboarding.feedback}
                                            </p>
                                        )}
                                    </Notice>
                                )}
                                {activationPayment && (
                                    <DetailList>
                                        <DetailItem
                                            label={t(
                                                'activation.conditions.payment',
                                            )}
                                        >
                                            {activationPayment}
                                        </DetailItem>
                                    </DetailList>
                                )}
                            </div>
                        </SectionCard>
                    )}
                    {application && (
                        <ApplicationDetails
                            accountId={business.id}
                            application={application}
                            actions={{
                                personal: editButton('personal'),
                                business: editButton('business'),
                            }}
                            withoutDomain
                            dateOfBirth={facts?.date_of_birth}
                            personalId={
                                <DetailItem
                                    label={
                                        facts?.id_number?.label ??
                                        t(
                                            'account.profile_edit.facts.id_number',
                                        )
                                    }
                                >
                                    {kycFact(facts?.id_number)}
                                </DetailItem>
                            }
                            businessExtra={
                                <>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.facts.website',
                                        )}
                                    >
                                        {/* The website once Banij has set it up, by the
                                            address it was set up on (Project Owner,
                                            2026-12-25); it opens its page here. */}
                                        <WebsiteLinks websites={websites} />
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.facts.trade_licence',
                                        )}
                                    >
                                        {kycFact(facts?.trade_licence_number)}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.facts.tin',
                                        )}
                                    >
                                        {kycFact(facts?.tin_number)}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.facts.bin',
                                        )}
                                    >
                                        {kycFact(facts?.bin_number)}
                                    </DetailItem>
                                </>
                            }
                            personalExtra={
                                business.owner?.identity_status_label && (
                                    <DetailItem
                                        label={t(
                                            'account.detail.identity_status',
                                        )}
                                    >
                                        <StatusPill
                                            tone={
                                                business.owner
                                                    .identity_status_tone ??
                                                'neutral'
                                            }
                                            label={
                                                business.owner
                                                    .identity_status_label
                                            }
                                        />
                                    </DetailItem>
                                )
                            }
                        />
                    )}
                    {/* Its own place and its own button (D128), drawn as the
                        cards above it (Project Owner, 2026-12-26). */}
                    <SectionCard
                        title={t('account.account_type.field')}
                        actions={
                            can.manage_identity ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setChangingAccountType(true)}
                                    data-test="change-account-type"
                                >
                                    <Pencil aria-hidden="true" />
                                    {t('account.account_type.change')}
                                </Button>
                            ) : undefined
                        }
                    >
                        <DetailList>
                            <DetailItem label={t('account.account_type.field')}>
                                {business.account_type_label}
                            </DetailItem>
                        </DetailList>
                    </SectionCard>
                    <SectionCard
                        title={t('account.detail.subscription')}
                        actions={
                            assignablePackages.length > 0 ||
                            can.remove_package ? (
                                <div className="flex flex-wrap gap-2">
                                    {/* Only before activation, and never once paid for (D109). */}
                                    {can.remove_package && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setRemovingPackage(true)
                                            }
                                        >
                                            <PackageMinus aria-hidden="true" />
                                            {t('package.remove.action')}
                                        </Button>
                                    )}
                                    {assignablePackages.length > 0 && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setAssigning(true)}
                                            data-test="assign-package"
                                        >
                                            <PackagePlus aria-hidden="true" />
                                            {t('package.assign.action')}
                                        </Button>
                                    )}
                                </div>
                            ) : undefined
                        }
                    >
                        <DetailList>
                            <DetailItem
                                label={t('account.profile_edit.package.name')}
                            >
                                {subscription?.package ?? (
                                    <span className="text-muted-foreground">
                                        {t('account.detail.no_subscription')}
                                    </span>
                                )}
                            </DetailItem>
                            {subscription && (
                                <>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.package.status',
                                        )}
                                    >
                                        <StatusPill
                                            tone={subscription.status_tone}
                                            label={subscription.status_label}
                                        />
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.package.paid',
                                        )}
                                    >
                                        {subscription.paid ? (
                                            <MoneyAmount
                                                amount={subscription.paid}
                                            />
                                        ) : (
                                            <span className="text-muted-foreground">
                                                {t(
                                                    'account.profile_edit.not_provided',
                                                )}
                                            </span>
                                        )}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'account.profile_edit.package.given',
                                        )}
                                    >
                                        {subscription.source_label}
                                    </DetailItem>
                                    {subscription.expires_at && (
                                        <DetailItem
                                            label={t(
                                                'account.profile_edit.package.expires',
                                            )}
                                        >
                                            {date(subscription.expires_at)}
                                        </DetailItem>
                                    )}
                                </>
                            )}
                        </DetailList>
                    </SectionCard>
                </SectionTabPanel>

                <SectionTabPanel tab="kyc" active={tab}>
                    <KycStandingCard
                        kyc={kyc}
                        actions={
                            can.request_kyc_update && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setRequesting(true)}
                                >
                                    <RefreshCw aria-hidden="true" />
                                    {t('account.kyc_update.action')}
                                </Button>
                            )
                        }
                    >
                        {/* Naming the blocker beats a disabled button that will
                            not say why — it is a fact about the account. */}
                        {!can.request_kyc_update && blockers.length > 0 && (
                            <p className="text-muted-foreground text-xs">
                                {blockers.join(' ')}
                            </p>
                        )}
                    </KycStandingCard>

                    {/* Everything sent, read-only (D130); deciding stays on the review. */}
                    <SubmittedKycSection
                        submitted={kycSubmitted}
                        documentUrl={(id) => kycDocument.url(id)}
                        downloadUrl={(id) => kycDocumentDownload.url(id)}
                        revealUrl={(round, requirement, slot) =>
                            kycEvidenceValue.url(round, {
                                query: { requirement, slot },
                            })
                        }
                    />

                    <SectionCard
                        title={t('account.detail.verification')}
                        description={t('account.detail.verification_help')}
                        contentClassName="p-0"
                    >
                        {kycRounds.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                                {t('account.detail.no_verification')}
                            </p>
                        ) : (
                            <PagedList items={kycRounds} pageKey="kyc_page">
                                {(rows) => (
                                    <ol className="divide-border divide-y">
                                        {rows.map((round) => (
                                            <li
                                                key={round.id}
                                                className="space-y-2 px-4 py-4 sm:px-5"
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="text-sm font-medium">
                                                        {t(
                                                            'account.detail.entry',
                                                        )}
                                                    </span>
                                                    <StatusPill
                                                        tone={round.status_tone}
                                                        label={
                                                            round.status_label
                                                        }
                                                    />
                                                </div>

                                                <p className="text-muted-foreground text-xs">
                                                    {[
                                                        round.submitted_at &&
                                                            t(
                                                                'account.detail.submitted',
                                                                {
                                                                    date: date(
                                                                        round.submitted_at,
                                                                    ),
                                                                },
                                                            ),
                                                        round.reviewed_at &&
                                                            t(
                                                                'account.detail.reviewed',
                                                                {
                                                                    date: date(
                                                                        round.reviewed_at,
                                                                    ),
                                                                },
                                                            ),
                                                        round.deadline_at &&
                                                            t(
                                                                'account.detail.due',
                                                                {
                                                                    date: date(
                                                                        round.deadline_at,
                                                                    ),
                                                                },
                                                            ),
                                                        t(
                                                            'account.detail.documents_count',
                                                            {
                                                                count: round.documents_count,
                                                            },
                                                        ),
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </p>

                                                {round.requirements.length >
                                                    0 && (
                                                    <p className="text-muted-foreground text-xs">
                                                        <span className="font-medium">
                                                            {t(
                                                                'account.detail.asked_for',
                                                            )}
                                                            :
                                                        </span>{' '}
                                                        {round.requirements
                                                            .map(
                                                                (requirement) =>
                                                                    `${requirement.name} (${
                                                                        requirement.is_required
                                                                            ? t(
                                                                                  'account.detail.required',
                                                                              )
                                                                            : t(
                                                                                  'account.detail.optional',
                                                                              )
                                                                    })`,
                                                            )
                                                            .join(', ')}
                                                    </p>
                                                )}

                                                {/*
                                                 * The request half. Present only on
                                                 * rounds an administrator opened,
                                                 * which is what makes this list the
                                                 * §7.2 request history as well.
                                                 */}
                                                {round.requested_at && (
                                                    <div className="bg-muted/40 space-y-1 rounded-lg p-3 text-xs">
                                                        <p className="text-muted-foreground">
                                                            {t(
                                                                'account.detail.requested_by',
                                                                {
                                                                    name:
                                                                        round.requested_by ??
                                                                        t(
                                                                            'account.detail.by_system',
                                                                        ),
                                                                    date: dateTime(
                                                                        round.requested_at,
                                                                    ),
                                                                },
                                                            )}
                                                        </p>

                                                        {round.request_reason && (
                                                            <p>
                                                                <span className="font-medium">
                                                                    {t(
                                                                        'account.detail.internal_reason',
                                                                    )}
                                                                    :
                                                                </span>{' '}
                                                                {
                                                                    round.request_reason
                                                                }
                                                            </p>
                                                        )}

                                                        {round.request_instructions && (
                                                            <p>
                                                                <span className="font-medium">
                                                                    {t(
                                                                        'account.detail.instructions_sent',
                                                                    )}
                                                                    :
                                                                </span>{' '}
                                                                {
                                                                    round.request_instructions
                                                                }
                                                            </p>
                                                        )}
                                                    </div>
                                                )}

                                                {/*
                                                 * What this round costs the
                                                 * business (§7.4). The only place
                                                 * staff can see what they imposed,
                                                 * so it names each restriction in
                                                 * words and says whether it is in
                                                 * force yet — a consequence that
                                                 * only bites after the deadline is
                                                 * not restricting anybody today.
                                                 */}
                                                {round.consequences.length >
                                                    0 && (
                                                    <ul className="flex flex-wrap gap-1.5">
                                                        {round.consequences.map(
                                                            (consequence) => (
                                                                <li
                                                                    key={
                                                                        consequence.value
                                                                    }
                                                                >
                                                                    <StatusPill
                                                                        tone={
                                                                            consequence.in_force
                                                                                ? 'warning'
                                                                                : 'neutral'
                                                                        }
                                                                        label={
                                                                            consequence.in_force
                                                                                ? consequence.label
                                                                                : t(
                                                                                      'account.detail.consequence_pending',
                                                                                      {
                                                                                          label: consequence.label,
                                                                                      },
                                                                                  )
                                                                        }
                                                                    />
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                )}

                                                {/*
                                                 * A round that was asked and then
                                                 * taken back keeps both facts: the
                                                 * business was notified, and
                                                 * possibly restricted, while it
                                                 * stood.
                                                 */}
                                                {round.cancelled_at && (
                                                    <p className="text-muted-foreground text-xs">
                                                        <span className="font-medium">
                                                            {t(
                                                                'account.detail.withdrawn_by',
                                                                {
                                                                    name:
                                                                        round.cancelled_by ??
                                                                        t(
                                                                            'account.detail.by_system',
                                                                        ),
                                                                    date: dateTime(
                                                                        round.cancelled_at,
                                                                    ),
                                                                },
                                                            )}
                                                        </span>
                                                        {round.cancellation_reason &&
                                                            ` — ${round.cancellation_reason}`}
                                                    </p>
                                                )}

                                                {can.withdraw_kyc_request &&
                                                    round.is_withdrawable && (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setWithdrawing(
                                                                    round,
                                                                )
                                                            }
                                                        >
                                                            {t(
                                                                'account.kyc_withdraw.action',
                                                            )}
                                                        </Button>
                                                    )}
                                            </li>
                                        ))}
                                    </ol>
                                )}
                            </PagedList>
                        )}
                    </SectionCard>
                </SectionTabPanel>

                <SectionTabPanel tab="billing" active={tab}>
                    <SectionCard
                        title={t('account.detail.payments')}
                        contentClassName="p-0"
                    >
                        {payments.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                                {t('account.detail.no_payments')}
                            </p>
                        ) : (
                            <PagedList items={payments} pageKey="payments_page">
                                {(rows) => (
                                    <ul className="divide-border divide-y text-sm">
                                        {rows.map((payment) => (
                                            <li
                                                key={payment.id}
                                                // On a phone the amount and its status
                                                // stack on the right, as a list row's
                                                // figure does, instead of wrapping
                                                // under the reference on some rows.
                                                className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 max-sm:flex-nowrap max-sm:items-start sm:px-5"
                                            >
                                                <div className="min-w-0 max-sm:flex-1">
                                                    <p className="truncate font-medium">
                                                        {payment.reference}
                                                    </p>
                                                    <p className="text-muted-foreground text-xs">
                                                        {payment.purpose} ·{' '}
                                                        {date(
                                                            payment.completed_at ??
                                                                payment.initiated_at,
                                                        )}
                                                    </p>
                                                </div>

                                                <div className="flex items-center gap-3 max-sm:shrink-0 max-sm:flex-col max-sm:items-end max-sm:gap-1 max-sm:text-right">
                                                    <MoneyAmount
                                                        amount={payment.amount}
                                                    />
                                                    <StatusPill
                                                        tone={
                                                            payment.status_tone
                                                        }
                                                        label={
                                                            payment.status_label
                                                        }
                                                    />
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </PagedList>
                        )}
                    </SectionCard>
                </SectionTabPanel>

                <SectionTabPanel tab="people" active={tab}>
                    {contact !== null && (
                        <ContactVerificationCard
                            contact={contact}
                            canVerify={can.verify_contact}
                            canVerifyEmail={
                                can.verify_email ?? can.verify_contact
                            }
                            canVerifyMobile={
                                can.verify_mobile ?? can.verify_contact
                            }
                            canSendCode={can.send_verification_code ?? false}
                            sendCodeForm={(channel) =>
                                ContactVerificationController.sendForAccount.form(
                                    { account: business.id, channel },
                                )
                            }
                            resetForm={(channel) =>
                                ContactVerificationController.resetForAccount.form(
                                    { account: business.id, channel },
                                )
                            }
                            links={verification_links}
                            checkMethods={check_methods}
                            history={verification_history}
                            evidenceUrl={(event) =>
                                ContactVerificationController.evidenceForAccount.url(
                                    { account: business.id, event },
                                )
                            }
                            canManageSetup={can.manage_identity}
                            verifyForm={ManagedAccountController.verifyContact.form(
                                business.id,
                            )}
                            sendLinkForm={ManagedAccountController.sendSetupLink.form(
                                business.id,
                            )}
                            revokeLinkForm={ManagedAccountController.revokeSetupLink.form(
                                business.id,
                            )}
                            setPasswordForm={ManagedAccountController.setPassword.form(
                                business.id,
                            )}
                        />
                    )}
                    <SectionCard
                        title={t('account.detail.staff')}
                        contentClassName="p-0"
                    >
                        {staff.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                                {t('account.detail.no_staff')}
                            </p>
                        ) : (
                            <ul className="divide-border divide-y text-sm">
                                {staff.map((member) => (
                                    <li
                                        key={member.id}
                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate">
                                                {member.name}
                                            </p>
                                            <p className="text-muted-foreground truncate text-xs">
                                                {member.email}
                                            </p>
                                        </div>
                                        <span className="text-muted-foreground text-xs">
                                            {member.role_label}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                    <SectionCard
                        title={t('security.lock.title')}
                        description={t('security.lock.description')}
                        contentClassName="p-0"
                    >
                        <ul className="divide-border divide-y text-sm">
                            {people.map((person) => (
                                <li
                                    key={person.id}
                                    className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate">
                                            {person.name}
                                        </p>
                                        <p className="text-muted-foreground truncate text-xs">
                                            {person.role_label} · {person.email}
                                        </p>
                                    </div>

                                    <div className="flex items-center gap-3">
                                        <StatusPill
                                            tone={
                                                person.identity_status_tone as StatusTone
                                            }
                                            label={person.identity_status_label}
                                        />

                                        {person.can_change && (
                                            <Button
                                                variant={
                                                    person.is_locked
                                                        ? 'secondary'
                                                        : 'ghost'
                                                }
                                                size="sm"
                                                className={
                                                    person.is_locked
                                                        ? undefined
                                                        : 'text-destructive hover:bg-destructive/10 hover:text-destructive'
                                                }
                                                onClick={() =>
                                                    setChangingAccessFor(person)
                                                }
                                            >
                                                {t(
                                                    person.is_locked
                                                        ? 'security.lock.unlock'
                                                        : 'security.lock.lock',
                                                )}
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </SectionCard>

                    {/* Last on purpose, and only here (owner, 2026-12-29). */}
                    {(can.close || can.reopen) && (
                        <ClosureCard
                            closed={can.reopen}
                            holder="partner"
                            unsettled={unsettled}
                            form={
                                can.reopen
                                    ? reopen.form(business.id)
                                    : close.form(business.id)
                            }
                            noteName="feedback"
                        />
                    )}
                </SectionTabPanel>

                <SectionTabPanel tab="activity" active={tab}>
                    <SectionCard
                        title={t('account.detail.status_history')}
                        contentClassName="p-0"
                    >
                        {statusHistory.length === 0 ? (
                            <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                                {t('account.detail.no_status_history')}
                            </p>
                        ) : (
                            <PagedList
                                items={statusHistory}
                                pageKey="status_page"
                            >
                                {(rows) => (
                                    <ol className="divide-border divide-y text-sm">
                                        {rows.map((entry) => (
                                            <li
                                                key={entry.id}
                                                className="space-y-0.5 px-4 py-3 sm:px-5"
                                            >
                                                <p className="font-medium">
                                                    {entry.to_status}
                                                </p>
                                                <p className="text-muted-foreground text-xs">
                                                    {entry.changed_by ??
                                                        t(
                                                            'account.detail.by_system',
                                                        )}{' '}
                                                    ·{' '}
                                                    {dateTime(entry.created_at)}
                                                </p>
                                                {entry.reason && (
                                                    <p className="text-muted-foreground text-xs">
                                                        {entry.reason}
                                                    </p>
                                                )}
                                            </li>
                                        ))}
                                    </ol>
                                )}
                            </PagedList>
                        )}
                    </SectionCard>
                </SectionTabPanel>
            </PageContainer>

            {restrictions && (
                <RestrictionsPanel
                    open={restricting}
                    onOpenChange={setRestricting}
                    panel={restrictions}
                    canRestrict={can.restrict === true}
                    urls={{
                        store: storeRestrictions.url(business.id),
                        update: (id) =>
                            updateRestriction.url({
                                account: business.id,
                                restriction: id,
                            }),
                        remove: removeRestrictions.url(business.id),
                    }}
                />
            )}

            <CompleteAccountDialog
                accountId={business.id}
                open={completing}
                onOpenChange={setCompleting}
            />

            <RequestKycUpdateDialog
                open={requesting}
                onOpenChange={setRequesting}
                accountId={business.id}
                consequenceOptions={kycConsequences}
                batches={kycBatches}
                canChooseBatch={canChooseKycBatch}
            />

            <WithdrawKycRequestDialog
                round={withdrawing}
                onOpenChange={(open) => !open && setWithdrawing(null)}
            />

            <AssignPackageDialog
                accountId={business.id}
                packages={assignablePackages}
                open={assigning}
                onOpenChange={setAssigning}
                onboarding={onboarding !== null}
                canWaivePayment={can.waive_activation_payment ?? false}
            />

            <RemovePackageDialog
                accountId={business.id}
                packageName={subscription?.package ?? null}
                open={removingPackage}
                onOpenChange={setRemovingPackage}
            />

            {profileEdit !== null && (
                <PartnerEditDialog
                    key={editingPart}
                    accountId={business.id}
                    edit={profileEdit}
                    part={editingPart}
                    facts={kycFacts ?? kycSubmitted?.facts}
                    open={editing}
                    onOpenChange={setEditing}
                />
            )}

            <AccountTypeDialog
                accountId={business.id}
                currentType={business.account_type}
                options={accountTypeOptions}
                open={changingAccountType}
                onOpenChange={setChangingAccountType}
            />

            <SignInAccessDialog
                person={changingAccessFor}
                open={changingAccessFor !== null}
                onOpenChange={(open) => !open && setChangingAccessFor(null)}
            />
        </>
    );
}
