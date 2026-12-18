import { Form, Head } from '@inertiajs/react';
import {
    Activity,
    BadgeCheck,
    Building2,
    CalendarDays,
    ExternalLink,
    History,
    KeyRound,
    Package,
    ShieldCheck,
} from 'lucide-react';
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
    DeactivateSection,
    NotesSection,
    ProfileSection,
    SecuritySection,
} from './onboarding-sections';
import type {
    AuditRow,
    SupplierNoteRow,
    SupplierProfile,
} from './onboarding-sections';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import TextArea from '@/components/forms/text-area';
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
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { useUrlTab } from '@/hooks/use-url-tab';
import type { StatusTone } from '@/lib/status';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import { index } from '@/routes/admin/suppliers';
import type { SupplierProductsState } from '@/types';
import AssignedProductsSection from './assigned-products-section';
import { store as reactivation } from '@/routes/admin/suppliers/reactivation';
import { store as suspension } from '@/routes/admin/suppliers/suspension';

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
        kyc_verified_at?: string | null;
    };
    profile_form?: SupplierProfileValues | null;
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
    /** Email/mobile standing, including what staff confirmed by hand. */
    contact: ContactState;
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

const RAW_ROOT =
    'border-input focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm';

/**
 * One Supplier application, its KYC evidence, and the decisions staff may
 * take (D25). Each control is drawn only when the server says the viewer may
 * use it; the server refuses the request regardless.
 */
export default function AdminSupplierShow({
    dashboard_url: dashboardUrl,
    supplier,
    kyc,
    kyc_awaits_decision = false,
    contact,
    assigned_products,
    status_history,
    profile_form = null,
    form_options,
    verification_links = null,
    verification_history = [],
    notes = [],
    audit = [],
}: Props) {
    const { t, locale } = useTranslation();
    const [completing, setCompleting] = useState(false);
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
                            icon: Package,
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
                            icon: Package,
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
                    {form_options ? (
                        <ProfileSection
                            supplier={supplier}
                            form={profile_form}
                            options={form_options}
                        />
                    ) : null}

                    {(supplier.can_suspend || supplier.can_reactivate) && (
                        <SectionCard
                            title={t('account.status_card.title')}
                            description={t('account.status_card.help')}
                        >
                            <div className="max-w-md">
                                {supplier.can_suspend &&
                                    decisionForm(
                                        suspension,
                                        t('supplier.admin.suppliers.suspend'),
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
                                {supplier.can_reactivate &&
                                    decisionForm(
                                        reactivation,
                                        t(
                                            'supplier.admin.suppliers.reactivate',
                                        ),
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
                                    )}
                            </div>
                        </SectionCard>
                    )}

                    {supplier.can_deactivate && (
                        <DeactivateSection supplierId={supplier.id} />
                    )}
                </SectionTabPanel>

                <SectionTabPanel tab="kyc" active={tab}>
                    <KycStandingCard kyc={kyc} />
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
