import { Form } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { KeyRound } from '@/components/icons';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import CountryText from '@/components/country-text';
import DetailList, { DetailItem } from '@/components/detail-list';
import SubmitButton from '@/components/forms/submit-button';
import TextArea from '@/components/forms/text-area';
import PhoneText from '@/components/phone-text';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { VendorPasswordDialog } from './vendor-action-dialogs';
import type { KycFact, KycFacts } from '@/components/kyc/submitted-kyc';
import WebsiteLinks from '@/components/website-links';

export type SupplierProfile = {
    id: string;
    contact_person_name: string;
    email: string;
    mobile: string;
    alternative_mobile: string | null;
    identity_document_type: string | null;
    identity_document_hint: string | null;
    personal_address: string | null;
    business_name: string;
    business_type_label: string | null;
    business_registration_number: string | null;
    trade_licence_number: string | null;
    tax_identification_number: string | null;
    business_address: string;
    warehouse_address: string | null;
    business_phone: string | null;
    business_email: string | null;
    website_url: string | null;
    business_description: string | null;
    country: string | null;
    created_at: string | null;
    created_by: string | null;
    must_change_password: boolean;
    password_changed_at: string | null;
    can_edit: boolean;
    can_manage_credentials: boolean;
    can_deactivate: boolean;
};

export type DocumentStatusRow = {
    requirement: string;
    slot: string;
    name: string;
    required: boolean;
    status: string;
    status_label: string;
    tone: StatusTone;
    expires_on: string | null;
    expiring_soon: boolean;
    note: string | null;
    internal_note: string | null;
    reviewed_at: string | null;
};

export type SupplierNoteRow = {
    id: number;
    body: string;
    author: string | null;
    created_at: string;
};

export type AuditRow = {
    id: string;
    action: string;
    actor: string | null;
    reason: string | null;
    before: Record<string, unknown> | null;
    after: Record<string, unknown> | null;
    created_at: string;
};

/**
 * Personal and business details, read-only (D128): grouped as the edit
 * sidebar's steps are, so what is read here is where it is changed there.
 * Changing them is the header's one "Edit details".
 */
export function ProfileSection({
    supplier,
    verified,
    actions,
    facts,
    fact,
}: {
    supplier: SupplierProfile;
    /** Whether the sign-in email and mobile are verified (D163). */
    verified: { email: boolean; mobile: boolean };
    /** Each card's own Edit (D130). */
    actions?: { personal?: ReactNode; business?: ReactNode };
    /** What the KYC round gave (D130). */
    facts?: KycFacts | null;
    /** How a number from the round is shown: masked, revealed on request. */
    fact: (value: KycFact | undefined, fallback?: string | null) => ReactNode;
}) {
    const { t, locale } = useTranslation();
    const f = (key: string) => t(`supplier.onboarding.fields.${key}`);
    const missing = t('account.profile_edit.not_provided');
    const text = (value: string | null | undefined) =>
        value ? (
            <span className="whitespace-pre-line">{value}</span>
        ) : (
            <span className="text-muted-foreground">{missing}</span>
        );
    const proved = (isVerified: boolean) => (
        <StatusPill
            tone={isVerified ? 'success' : 'warning'}
            label={t(
                `activation.details.${isVerified ? 'verified' : 'unverified'}`,
            )}
        />
    );
    // An address on one line, its parts joined (Project Owner, 2026-12-25).
    const address = (value: string | null | undefined) =>
        text(
            value
                ?.split(/\r?\n/)
                .map((part) => part.trim())
                .filter(Boolean)
                .join(', '),
        );
    // Entered before identity moved to the KYC section (D57): the last digits.
    const keptId = supplier.identity_document_hint
        ? `${
              supplier.identity_document_type
                  ? t(
                        `supplier.onboarding.identity.${supplier.identity_document_type}`,
                    ) + ' · '
                  : ''
          }${supplier.identity_document_hint}`
        : null;

    return (
        <>
            <SectionCard
                title={t('account.profile_edit.cards.personal')}
                actions={actions?.personal}
            >
                <DetailList>
                    <DetailItem label={f('full_name')}>
                        {text(supplier.contact_person_name)}
                    </DetailItem>
                    <DetailItem
                        label={t('account.profile_edit.facts.date_of_birth')}
                    >
                        {text(facts?.date_of_birth)}
                    </DetailItem>
                    <DetailItem label={f('country')}>
                        <CountryText
                            country={supplier.country}
                            fallback={missing}
                        />
                    </DetailItem>
                    <DetailItem label={t('account.profile_edit.facts.address')}>
                        {address(supplier.personal_address)}
                    </DetailItem>
                    <DetailItem
                        label={
                            facts?.id_number?.label ??
                            t('account.profile_edit.facts.id_number')
                        }
                    >
                        {fact(facts?.id_number, keptId)}
                    </DetailItem>
                    <DetailItem label={f('email')}>
                        <span className="flex flex-wrap items-center gap-2">
                            <span className="break-all">
                                {text(supplier.email)}
                            </span>
                            {proved(verified.email)}
                        </span>
                    </DetailItem>
                    <DetailItem label={f('mobile')}>
                        <span className="flex flex-wrap items-center gap-2">
                            <span>
                                <PhoneText
                                    number={supplier.mobile}
                                    fallback={missing}
                                />
                            </span>
                            {proved(verified.mobile)}
                        </span>
                    </DetailItem>
                    <DetailItem label={f('alternative_mobile')}>
                        <PhoneText
                            number={supplier.alternative_mobile}
                            fallback={missing}
                        />
                    </DetailItem>
                </DetailList>
            </SectionCard>

            {/* The business, its registration and its addresses: one card,
                one Edit (D130), in one grid so every column lines up. */}
            <SectionCard
                title={t('account.profile_edit.cards.business')}
                actions={actions?.business}
            >
                <DetailList>
                    <DetailItem label={f('business_name')}>
                        {text(supplier.business_name)}
                    </DetailItem>
                    <DetailItem label={f('business_type')}>
                        {text(supplier.business_type_label)}
                    </DetailItem>
                    <DetailItem label={f('business_phone')}>
                        <PhoneText
                            number={supplier.business_phone ?? supplier.mobile}
                            fallback={missing}
                        />
                    </DetailItem>
                    <DetailItem label={f('business_email')}>
                        {text(supplier.business_email ?? supplier.email)}
                    </DetailItem>
                    <DetailItem label={f('website_url')}>
                        <WebsiteLinks
                            websites={
                                supplier.website_url
                                    ? [
                                          {
                                              address:
                                                  supplier.website_url.replace(
                                                      /^https?:\/\//i,
                                                      '',
                                                  ),
                                              url: supplier.website_url,
                                              external: true,
                                          },
                                      ]
                                    : []
                            }
                        />
                    </DetailItem>
                    <DetailItem label={f('business_registration_number')}>
                        {text(supplier.business_registration_number)}
                    </DetailItem>
                    <DetailItem label={f('business_address')}>
                        {address(supplier.business_address)}
                    </DetailItem>
                    <DetailItem label={f('warehouse_address')}>
                        {address(supplier.warehouse_address)}
                    </DetailItem>
                    <DetailItem label={f('trade_licence_number')}>
                        {/* What staff keep on the record first; the round's otherwise. */}
                        {supplier.trade_licence_number
                            ? text(supplier.trade_licence_number)
                            : fact(facts?.trade_licence_number)}
                    </DetailItem>
                    <DetailItem label={f('tax_identification_number')}>
                        {/* What staff keep on the record first; the round's otherwise. */}
                        {supplier.tax_identification_number
                            ? text(supplier.tax_identification_number)
                            : fact(facts?.tin_number)}
                    </DetailItem>
                    <DetailItem label={t('account.profile_edit.facts.bin')}>
                        {fact(facts?.bin_number)}
                    </DetailItem>
                    <DetailItem label={t('supplier.onboarding.created')}>
                        {supplier.created_at
                            ? `${new Date(supplier.created_at).toLocaleString(locale)}${
                                  supplier.created_by
                                      ? ` · ${supplier.created_by}`
                                      : ''
                              }`
                            : text(null)}
                    </DetailItem>
                    <DetailItem label={f('business_description')} span>
                        {text(supplier.business_description)}
                    </DetailItem>
                </DetailList>
            </SectionCard>
        </>
    );
}

/** Where each KYC document stands, with its expiry date and staff note. */
export function DocumentStatusSection({
    documents,
}: {
    documents: DocumentStatusRow[];
}) {
    const { t, locale } = useTranslation();

    if (documents.length === 0) {
        return null;
    }

    return (
        <SectionCard title={t('supplier.documents.title')}>
            <ul className="divide-border divide-y text-sm">
                {documents.map((doc) => (
                    <li
                        key={`${doc.requirement}|${doc.slot}`}
                        className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5"
                    >
                        <span className="min-w-0 flex-1 font-medium">
                            {doc.name}
                            {!doc.required && (
                                <span className="text-muted-foreground ml-1 text-xs font-normal">
                                    ({t('kyc.batch_form.optional')})
                                </span>
                            )}
                        </span>
                        <StatusPill tone={doc.tone} label={doc.status_label} />
                        {doc.expires_on && (
                            <span
                                className={`text-xs ${
                                    doc.expiring_soon ||
                                    doc.status === 'expired'
                                        ? 'text-warning font-medium'
                                        : 'text-muted-foreground'
                                }`}
                            >
                                {t('supplier.documents.valid_until', {
                                    date: new Date(
                                        doc.expires_on,
                                    ).toLocaleDateString(locale),
                                })}
                            </span>
                        )}
                        {(doc.note || doc.internal_note) && (
                            <p className="text-muted-foreground w-full text-xs">
                                {doc.note}
                                {doc.note && doc.internal_note ? ' · ' : ''}
                                {doc.internal_note && (
                                    <span>
                                        {t('supplier.documents.internal')}:{' '}
                                        {doc.internal_note}
                                    </span>
                                )}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

/**
 * Signing in: whether the Supplier still owes a new password. Setting one, or
 * only requiring a change, opens its own pop-up (D128). Passwords are never
 * shown or sent.
 */
export function SecuritySection({ supplier }: { supplier: SupplierProfile }) {
    const { t, locale } = useTranslation();
    const [password, setPassword] = useState<'set' | 'require' | null>(null);

    return (
        <SectionCard
            title={t('supplier.onboarding.sections.security')}
            actions={
                supplier.can_manage_credentials ? (
                    <div className="flex flex-wrap gap-2">
                        {!supplier.must_change_password && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setPassword('require')}
                            >
                                {t('supplier.onboarding.require_change')}
                            </Button>
                        )}
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setPassword('set')}
                            data-test="vendor-set-password"
                        >
                            <KeyRound aria-hidden="true" />
                            {t('supplier.onboarding.set_password')}
                        </Button>
                    </div>
                ) : undefined
            }
        >
            <DetailList>
                <DetailItem label={t('supplier.onboarding.login_label')}>
                    {`${supplier.email} · ${supplier.mobile}`}
                </DetailItem>
                <DetailItem label={t('supplier.onboarding.password_status')}>
                    {supplier.must_change_password
                        ? t('supplier.onboarding.password_owed')
                        : supplier.password_changed_at
                          ? t('supplier.onboarding.password_changed', {
                                date: new Date(
                                    supplier.password_changed_at,
                                ).toLocaleDateString(locale),
                            })
                          : t('supplier.onboarding.password_unknown')}
                </DetailItem>
            </DetailList>

            {supplier.can_manage_credentials && (
                <VendorPasswordDialog
                    supplierId={supplier.id}
                    mode={password ?? 'set'}
                    open={password !== null}
                    onOpenChange={(open) => !open && setPassword(null)}
                />
            )}
        </SectionCard>
    );
}

/** Notes staff keep; never shown to the Supplier. */
export function NotesSection({
    supplierId,
    notes,
    canAdd,
}: {
    supplierId: string;
    notes: SupplierNoteRow[];
    canAdd: boolean;
}) {
    const { t, locale } = useTranslation();

    return (
        <SectionCard
            title={t('supplier.onboarding.sections.notes')}
            description={t('supplier.onboarding.notes_help')}
        >
            {canAdd && (
                <Form
                    {...ManagedSupplierController.storeNote.form(supplierId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="mb-4 space-y-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <TextArea
                                name="body"
                                rows={2}
                                maxLength={5000}
                                required
                                aria-label={t('supplier.onboarding.add_note')}
                                placeholder={t(
                                    'supplier.onboarding.note_placeholder',
                                )}
                            />
                            {errors.body && (
                                <p className="text-destructive text-xs">
                                    {errors.body}
                                </p>
                            )}
                            <SubmitButton
                                processing={processing}
                                size="sm"
                                variant="outline"
                            >
                                {t('supplier.onboarding.add_note')}
                            </SubmitButton>
                        </>
                    )}
                </Form>
            )}
            {notes.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('supplier.onboarding.no_notes')}
                </p>
            ) : (
                <PagedList items={notes} pageKey="notes_page" bleed>
                    {(rows) => (
                        <ul className="space-y-3 text-sm">
                            {rows.map((note) => (
                                <li key={note.id} className="border-l-2 pl-3">
                                    <p className="whitespace-pre-line">
                                        {note.body}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {note.author ?? '—'} ·{' '}
                                        {new Date(
                                            note.created_at,
                                        ).toLocaleString(locale)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </PagedList>
            )}
        </SectionCard>
    );
}

/** Every recorded change to this account: who, what, why, before and after. */
export function AuditSection({ entries }: { entries: AuditRow[] }) {
    const { t, locale } = useTranslation();
    const [open, setOpen] = useState<string | null>(null);

    return (
        <SectionCard title={t('supplier.onboarding.sections.audit')}>
            {entries.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('supplier.onboarding.no_audit')}
                </p>
            ) : (
                <PagedList items={entries} pageKey="audit_page" bleed>
                    {(rows) => (
                        <ul className="divide-border divide-y text-sm">
                            {rows.map((entry) => (
                                <li key={entry.id} className="py-2">
                                    <button
                                        type="button"
                                        className="flex w-full flex-wrap items-baseline gap-x-2 text-left"
                                        onClick={() =>
                                            setOpen(
                                                open === entry.id
                                                    ? null
                                                    : entry.id,
                                            )
                                        }
                                        aria-expanded={open === entry.id}
                                    >
                                        <span className="font-mono text-xs">
                                            {entry.action}
                                        </span>
                                        <span className="text-muted-foreground text-xs">
                                            {entry.actor ?? '—'} ·{' '}
                                            {new Date(
                                                entry.created_at,
                                            ).toLocaleString(locale)}
                                        </span>
                                    </button>
                                    {entry.reason && (
                                        <p className="text-muted-foreground text-xs">
                                            {entry.reason}
                                        </p>
                                    )}
                                    {open === entry.id && (
                                        <pre className="bg-muted mt-2 overflow-x-auto rounded-md p-2 text-xs">
                                            {JSON.stringify(
                                                {
                                                    before: entry.before,
                                                    after: entry.after,
                                                },
                                                null,
                                                2,
                                            )}
                                        </pre>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </PagedList>
            )}
        </SectionCard>
    );
}
