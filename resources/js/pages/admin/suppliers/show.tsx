import {
    Activity,
    BadgeCheck,
    BookMarked,
    Building2,
    CalendarDays,
    ExternalLink,
    History,
    KeyRound,
    Lock,
    Pencil,
    ShieldCheck,
} from '@/components/icons';
import RestrictionsPanel, {
    RestrictedPill,
    type RestrictionPanelData,
} from '@/components/restrictions/restrictions-panel';
import {
    remove as removeRestrictions,
    store as storeRestrictions,
    update as updateRestriction,
} from '@/routes/admin/suppliers/restrictions';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import CompleteSupplierDialog from './complete-supplier-dialog';
import ContactVerificationCard, {
    type ContactState,
    type VerificationHistoryEntry,
} from '@/components/contact-verification-card';
import ContactVerificationController from '@/actions/App/Http/Controllers/Admin/ContactVerificationController';
import type {
    SupplierFormOptions,
    SupplierProfileValues,
} from '@/components/suppliers/supplier-profile-fields';
import {
    AuditSection,
    NotesSection,
    ProfileSection,
    SecuritySection,
} from './onboarding-sections';
import VendorEditDialog, { type VendorEditPart } from './vendor-edit-dialog';
import type { KycFill } from '@/components/kyc/id-document-fields';
import SubmittedKycSection, {
    KycFactValue,
    type KycFacts,
    type SubmittedKyc,
} from '@/components/kyc/submitted-kyc';
import { evidenceValue as kycEvidenceValue } from '@/routes/admin/suppliers/kyc';
import { show as kycDocument } from '@/routes/admin/suppliers/kyc/documents';
import type { PlaceForm } from '@/components/address-book/banij-address-fields';
import type {
    AuditRow,
    SupplierNoteRow,
    SupplierProfile,
} from './onboarding-sections';
import ClosureCard, {
    type UnsettledItem,
} from '@/components/admin/closure-card';
import SuspensionControls, {
    SuspensionEnd,
    type Suspension,
} from '@/components/admin/suspension-controls';
import AccountSummary from '@/components/admin/account-summary';
import KycStandingCard, {
    type KycStanding,
} from '@/components/admin/kyc-standing-card';
import CopyableText from '@/components/copyable-text';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { useUrlTab } from '@/hooks/use-url-tab';
import type { StatusTone } from '@/lib/status';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import { index } from '@/routes/admin/suppliers';
import { store as reactivate } from '@/routes/admin/suppliers/reactivation';
import {
    store as suspend,
    update as changeSuspension,
} from '@/routes/admin/suppliers/suspension';
import type { SupplierProductsState } from '@/types';
import AssignedProductsSection from './assigned-products-section';

type Props = {
    /**
     * A signed, expiring link that opens this Supplier's own portal as the
     * Supplier, or null when this administrator may not.
     */
    dashboard_url: string | null;
    supplier: SupplierProfile & {
        reference: string;
        status: string;
        status_label: string;
        status_tone: StatusTone;
        can_decide: boolean;
        /** One-click "Complete & activate", like a Partner account's. */
        can_complete?: boolean;
        can_reject?: boolean;
        can_verify_contact: boolean;
        can_verify_email?: boolean;
        can_verify_mobile?: boolean;
        can_send_code?: boolean;
        can_manage_setup: boolean;
        can_upload_kyc_document: boolean;
        can_suspend: boolean;
        can_reactivate: boolean;
        /** Another end for the suspension it is under (D149). */
        can_change_suspension: boolean;
        /** Opening a closed account again (D148). */
        can_reopen: boolean;
        /** Stopping single features, changing or ending that (D137). */
        can_restrict?: boolean;
        kyc_verified_at?: string | null;
    };
    profile_form?: SupplierProfileValues | null;
    /** The Banij addresses behind the business and warehouse text (D128). */
    place_forms?: Record<string, PlaceForm | null> | null;
    form_options?: SupplierFormOptions & {
        check_methods: { value: string; label: string }[];
    };
    verification_links?: { email: string | null; mobile: string | null } | null;
    verification_history?: VerificationHistoryEntry[];
    notes?: SupplierNoteRow[];
    audit?: AuditRow[];
    /** A round waiting for a decision, marked on the KYC tab. */
    kyc_awaits_decision?: boolean;
    /** Where the KYC stands, as on a partner's page. */
    kyc: KycStanding;
    /** Everything sent for verification, read-only (D130). */
    kyc_submitted?: SubmittedKyc | null;
    /** The cards' facts: the KYC's own, then numbers staff typed in (D134). */
    kyc_facts?: KycFacts | null;
    can_reveal_kyc?: boolean;
    /** Which KYC numbers the Edit pop-ups may fill in (D133). */
    kyc_fill?: KycFill | null;
    /** Email/mobile standing, including what staff confirmed by hand. */
    contact: ContactState;
    /** Until when it is suspended, and the lengths to choose from (D149). */
    suspension: Suspension;
    /** What has to be settled before it may be closed (D148). */
    unsettled: UnsettledItem[];
    /** Features stopped without suspending, and their history (D137). */
    restrictions?: RestrictionPanelData | null;
    /** Staff-only: Products this Supplier has; null without product_supplier.view. */
    assigned_products: SupplierProductsState | null;
    status_history: {
        previous_status: string | null;
        new_status: string;
        changed_by: string | null;
        changed_at: string;
        reason: string | null;
        public_note: string | null;
    }[];
};

/**
 * One Supplier application, its KYC evidence, and the decisions staff may
 * take (D25). Each control is drawn only when the server says the viewer may
 * use it; the server refuses the request regardless.
 */
export default function AdminSupplierShow({
    dashboard_url: dashboardUrl,
    supplier,
    kyc,
    kyc_submitted: kycSubmitted = null,
    kyc_facts: kycFacts = null,
    can_reveal_kyc: canRevealKyc = false,
    kyc_fill: kycFill = null,
    kyc_awaits_decision = false,
    contact,
    suspension,
    unsettled,
    restrictions = null,
    assigned_products,
    status_history,
    profile_form = null,
    place_forms = null,
    form_options,
    verification_links = null,
    verification_history = [],
    notes = [],
    audit = [],
}: Props) {
    const { t, locale } = useTranslation();
    const [completing, setCompleting] = useState(false);
    const [editing, setEditing] = useState(false);
    const [editingPart, setEditingPart] = useState<VendorEditPart>('personal');
    const [restricting, setRestricting] = useState(false);
    const restrictedCount = restrictions?.in_force.length ?? 0;
    const canEdit =
        supplier.can_edit &&
        profile_form !== null &&
        form_options !== undefined;
    const editButton = (part: VendorEditPart) => (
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
        ['overview', 'kyc', 'products', 'access', 'activity'] as const,
        'overview',
    );
    const date = (value: string | null) =>
        value === null
            ? '—'
            : new Date(value).toLocaleDateString(locale, {
                  dateStyle: 'medium',
              });

    const decisionsOpen = kyc_awaits_decision;

    return (
        <>
            <Head title={supplier.business_name} />

            <PageContainer>
                <PageHeader
                    title={supplier.business_name}
                    back={{
                        href: index(),
                        label: t('supplier.admin.suppliers.back'),
                    }}
                    meta={
                        <>
                            <CopyableText
                                value={supplier.reference}
                                label={t('supplier.admin.suppliers.reference')}
                            />
                            <StatusPill
                                tone={supplier.status_tone}
                                label={supplier.status_label}
                            />
                            <SuspensionEnd suspension={suspension} />
                            {/* Beside the status, never in its place (D137). */}
                            <RestrictedPill
                                count={restrictedCount}
                                onClick={() => setRestricting(true)}
                            />
                            {supplier.business_type_label && (
                                <span className="text-muted-foreground text-xs">
                                    {supplier.business_type_label}
                                </span>
                            )}
                        </>
                    }
                    actions={
                        <>
                            {dashboardUrl !== null && (
                                <Button variant="outline" size="sm" asChild>
                                    <a
                                        href={dashboardUrl}
                                        target="_blank"
                                        rel="noopener"
                                        title={t(
                                            'account.dashboard_access.open_hint',
                                        )}
                                    >
                                        <ExternalLink aria-hidden="true" />
                                        {t('account.dashboard_access.open')}
                                    </a>
                                </Button>
                            )}
                            {restrictions &&
                                (supplier.can_restrict ||
                                    restrictedCount > 0) && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setRestricting(true)}
                                        data-test="restrictions-open"
                                    >
                                        <Lock aria-hidden="true" />
                                        {t('restriction.panel.action')}
                                    </Button>
                                )}
                            <SuspensionControls
                                can={{
                                    suspend: supplier.can_suspend,
                                    change: supplier.can_change_suspension,
                                    reactivate: supplier.can_reactivate,
                                }}
                                forms={{
                                    suspend: suspend.form(supplier.id),
                                    change: changeSuspension.form(supplier.id),
                                    reactivate: reactivate.form(supplier.id),
                                }}
                                noteName="note"
                                suspension={suspension}
                            />
                            {supplier.can_complete && (
                                <Button
                                    size="sm"
                                    onClick={() => setCompleting(true)}
                                    data-test="open-complete-supplier"
                                >
                                    <BadgeCheck aria-hidden="true" />
                                    {t('supplier.complete.action')}
                                </Button>
                            )}
                        </>
                    }
                />

                <AccountSummary
                    items={[
                        {
                            key: 'status',
                            label: t('account.summary.status'),
                            value: supplier.status_label,
                            icon: Activity,
                            tone: supplier.status_tone,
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
                            key: 'products',
                            label: t('account.summary.products'),
                            value: String(
                                assigned_products?.offers.length ?? 0,
                            ),
                            icon: BookMarked,
                            tone: 'brand',
                        },
                        {
                            key: 'since',
                            label: t('account.summary.since'),
                            value: date(supplier.created_at),
                            hint: supplier.kyc_verified_at
                                ? t('account.summary.verified_on', {
                                      date: date(supplier.kyc_verified_at),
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
                            hasError: decisionsOpen,
                        },
                        {
                            key: 'products',
                            label: t('managed_accounts.tabs.products'),
                            icon: BookMarked,
                        },
                        {
                            key: 'access',
                            label: t('managed_accounts.tabs.access'),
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
                    {/* Each card's own Edit (D130): no second button in the header. */}
                    <ProfileSection
                        supplier={supplier}
                        verified={{
                            email: contact.email.verified,
                            mobile: contact.mobile.verified,
                        }}
                        facts={kycFacts ?? kycSubmitted?.facts}
                        fact={(value, fallback) => (
                            <KycFactValue
                                fact={value}
                                fallback={fallback}
                                allowed={canRevealKyc}
                                url={(requirement, slot) =>
                                    kycEvidenceValue.url(supplier.id, {
                                        query: { requirement, slot },
                                    })
                                }
                            />
                        )}
                        actions={
                            canEdit
                                ? {
                                      personal: editButton('personal'),
                                      business: editButton('business'),
                                  }
                                : undefined
                        }
                    />
                </SectionTabPanel>

                <SectionTabPanel tab="kyc" active={tab}>
                    <KycStandingCard kyc={kyc} />
                    {/* Everything sent, read-only (D130); deciding stays on the review. */}
                    <SubmittedKycSection
                        submitted={kycSubmitted}
                        documentUrl={(id) => kycDocument.url([supplier.id, id])}
                        downloadUrl={(id) =>
                            kycDocument.url([supplier.id, id], {
                                query: { download: 1 },
                            })
                        }
                        revealUrl={(_round, requirement, slot) =>
                            kycEvidenceValue.url(supplier.id, {
                                query: { requirement, slot },
                            })
                        }
                    />
                </SectionTabPanel>

                <SectionTabPanel tab="products" active={tab}>
                    {assigned_products ? (
                        <AssignedProductsSection assigned={assigned_products} />
                    ) : (
                        <Notice tone="neutral">
                            {t('supplier.admin.suppliers.no_products_access')}
                        </Notice>
                    )}
                </SectionTabPanel>

                <SectionTabPanel tab="access" active={tab}>
                    <ContactVerificationCard
                        contact={contact}
                        canVerify={supplier.can_verify_contact}
                        canVerifyEmail={
                            supplier.can_verify_email ??
                            supplier.can_verify_contact
                        }
                        canVerifyMobile={
                            supplier.can_verify_mobile ??
                            supplier.can_verify_contact
                        }
                        canSendCode={supplier.can_send_code ?? false}
                        sendCodeForm={(channel) =>
                            ContactVerificationController.sendForSupplier.form({
                                supplier: supplier.id,
                                channel,
                            })
                        }
                        resetForm={(channel) =>
                            ContactVerificationController.resetForSupplier.form(
                                { supplier: supplier.id, channel },
                            )
                        }
                        links={verification_links}
                        checkMethods={form_options?.check_methods}
                        history={verification_history}
                        evidenceUrl={(event) =>
                            ContactVerificationController.evidenceForSupplier.url(
                                { supplier: supplier.id, event },
                            )
                        }
                        canManageSetup={supplier.can_manage_setup}
                        verifyForm={ManagedSupplierController.verifyContact.form(
                            supplier.id,
                        )}
                        sendLinkForm={ManagedSupplierController.sendSetupLink.form(
                            supplier.id,
                        )}
                        revokeLinkForm={ManagedSupplierController.revokeSetupLink.form(
                            supplier.id,
                        )}
                    />

                    <SecuritySection supplier={supplier} />

                    {/* Last on purpose, and only here (owner, 2026-12-29). */}
                    {(supplier.can_deactivate || supplier.can_reopen) && (
                        <ClosureCard
                            closed={supplier.can_reopen}
                            holder="vendor"
                            unsettled={unsettled}
                            form={
                                supplier.can_reopen
                                    ? ManagedSupplierController.reopen.form(
                                          supplier.id,
                                      )
                                    : ManagedSupplierController.deactivate.form(
                                          supplier.id,
                                      )
                            }
                            noteName="note"
                        />
                    )}
                </SectionTabPanel>

                <SectionTabPanel tab="activity" active={tab}>
                    <SectionCard title={t('supplier.admin.suppliers.history')}>
                        <PagedList
                            items={status_history}
                            pageKey="status_page"
                            bleed
                        >
                            {(rows) => (
                                <ol className="divide-border divide-y text-sm">
                                    {rows.map((change, position) => (
                                        <li
                                            key={position}
                                            className="space-y-0.5 py-3 first:pt-0 last:pb-0"
                                        >
                                            <div className="flex flex-wrap justify-between gap-2">
                                                <span className="font-medium">
                                                    {change.new_status}
                                                </span>
                                                <span className="text-muted-foreground text-xs">
                                                    {change.changed_by ?? '—'} ·{' '}
                                                    {new Date(
                                                        change.changed_at,
                                                    ).toLocaleString(locale)}
                                                </span>
                                            </div>
                                            {change.reason && (
                                                <p>{change.reason}</p>
                                            )}
                                            {change.public_note && (
                                                <p className="text-muted-foreground">
                                                    {change.public_note}
                                                </p>
                                            )}
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </PagedList>
                    </SectionCard>

                    <NotesSection
                        supplierId={supplier.id}
                        notes={notes}
                        canAdd={supplier.can_edit}
                    />

                    <AuditSection entries={audit} />
                </SectionTabPanel>
            </PageContainer>

            {canEdit && (
                <VendorEditDialog
                    key={editingPart}
                    part={editingPart}
                    kycFill={kycFill}
                    facts={kycFacts ?? kycSubmitted?.facts}
                    supplierId={supplier.id}
                    values={profile_form}
                    canEditEmail={supplier.can_manage_credentials ?? false}
                    options={form_options}
                    places={place_forms}
                    open={editing}
                    onOpenChange={setEditing}
                />
            )}

            {restrictions && (
                <RestrictionsPanel
                    open={restricting}
                    onOpenChange={setRestricting}
                    panel={restrictions}
                    canRestrict={supplier.can_restrict === true}
                    urls={{
                        store: storeRestrictions.url(supplier.id),
                        update: (id) =>
                            updateRestriction.url({
                                supplier: supplier.id,
                                restriction: id,
                            }),
                        remove: removeRestrictions.url(supplier.id),
                    }}
                />
            )}

            {supplier.can_complete && (
                <CompleteSupplierDialog
                    supplierId={supplier.id}
                    open={completing}
                    onOpenChange={setCompleting}
                />
            )}
        </>
    );
}

AdminSupplierShow.layout = {
    breadcrumbs: [{ title: 'nav.suppliers', href: index() }],
};
