import { Form } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import CountryText from '@/components/country-text';
import FormField from '@/components/forms/form-field';
import PasswordGeneratorField from '@/components/forms/password-generator-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import TextArea from '@/components/forms/text-area';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import SupplierProfileFields from '@/components/suppliers/supplier-profile-fields';
import type {
    SupplierFormOptions,
    SupplierProfileValues,
} from '@/components/suppliers/supplier-profile-fields';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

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

function Detail({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div>
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd className="font-medium break-words whitespace-pre-line">
                {value || '—'}
            </dd>
        </div>
    );
}

/** Personal and business details, and correcting them. */
export function ProfileSection({
    supplier,
    form,
    options,
}: {
    supplier: SupplierProfile;
    form: SupplierProfileValues | null;
    options: SupplierFormOptions;
}) {
    const { t, locale } = useTranslation();
    const [editing, setEditing] = useState(false);
    const f = (key: string) => t(`supplier.onboarding.fields.${key}`);

    return (
        <>
            <SectionCard
                title={t('supplier.onboarding.sections.personal')}
                actions={
                    supplier.can_edit && form ? (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setEditing(true)}
                        >
                            <Pencil className="size-4" aria-hidden="true" />
                            {t('supplier.onboarding.edit')}
                        </Button>
                    ) : undefined
                }
            >
                <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <Detail
                        label={f('full_name')}
                        value={supplier.contact_person_name}
                    />
                    <Detail label={f('email')} value={supplier.email} />
                    <Detail label={f('mobile')} value={supplier.mobile} />
                    <Detail
                        label={f('alternative_mobile')}
                        value={supplier.alternative_mobile}
                    />
                    {/* Entered before identity moved to the KYC section (D57): shown only when kept. */}
                    {supplier.identity_document_hint && (
                        <Detail
                            label={f('identity_document_number')}
                            value={
                                supplier.identity_document_hint
                                    ? `${
                                          supplier.identity_document_type
                                              ? t(
                                                    `supplier.onboarding.identity.${supplier.identity_document_type}`,
                                                ) + ' · '
                                              : ''
                                      }${supplier.identity_document_hint}`
                                    : null
                            }
                        />
                    )}
                    {supplier.personal_address && (
                        <Detail
                            label={f('personal_address')}
                            value={supplier.personal_address}
                        />
                    )}
                </dl>
            </SectionCard>

            <SectionCard title={t('supplier.onboarding.sections.business')}>
                <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <Detail
                        label={f('business_name')}
                        value={supplier.business_name}
                    />
                    <Detail
                        label={f('business_type')}
                        value={supplier.business_type_label}
                    />
                    <Detail
                        label={f('country')}
                        value={<CountryText country={supplier.country} />}
                    />
                    <Detail
                        label={f('business_registration_number')}
                        value={supplier.business_registration_number}
                    />
                    <Detail
                        label={f('trade_licence_number')}
                        value={supplier.trade_licence_number}
                    />
                    <Detail
                        label={f('tax_identification_number')}
                        value={supplier.tax_identification_number}
                    />
                    <Detail
                        label={f('business_phone')}
                        value={supplier.business_phone}
                    />
                    <Detail
                        label={f('business_email')}
                        value={supplier.business_email}
                    />
                    <Detail
                        label={f('website_url')}
                        value={supplier.website_url}
                    />
                    <Detail
                        label={f('business_address')}
                        value={supplier.business_address}
                    />
                    <Detail
                        label={f('warehouse_address')}
                        value={supplier.warehouse_address}
                    />
                    <Detail
                        label={f('business_description')}
                        value={supplier.business_description}
                    />
                    <Detail
                        label={t('supplier.onboarding.created')}
                        value={
                            supplier.created_at
                                ? `${new Date(supplier.created_at).toLocaleString(locale)}${
                                      supplier.created_by
                                          ? ` · ${supplier.created_by}`
                                          : ''
                                  }`
                                : null
                        }
                    />
                </dl>
            </SectionCard>

            {form && (
                <Dialog open={editing} onOpenChange={setEditing}>
                    <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                        <DialogHeader>
                            <DialogTitle>
                                {t('supplier.onboarding.edit_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('supplier.onboarding.edit_help')}
                            </DialogDescription>
                        </DialogHeader>
                        <Form
                            {...ManagedSupplierController.updateDetails.form(
                                supplier.id,
                            )}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setEditing(false)}
                            className="space-y-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <SupplierProfileFields
                                        options={options}
                                        values={form}
                                        errors={errors}
                                        editing
                                    />
                                    <FormField
                                        label={t(
                                            'managed_accounts.fields.reason',
                                        )}
                                        error={errors.reason}
                                        required
                                    >
                                        {(field) => (
                                            <ReasonTextarea
                                                {...field}
                                                context="account_details"
                                                name="reason"
                                                required
                                            />
                                        )}
                                    </FormField>
                                    <SubmitButton processing={processing}>
                                        {t('supplier.onboarding.save_changes')}
                                    </SubmitButton>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}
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
 * Signing in: whether the Supplier still owes a new password, setting one, or
 * only requiring a change. Passwords are never shown or sent.
 */
export function SecuritySection({ supplier }: { supplier: SupplierProfile }) {
    const { t, locale } = useTranslation();
    const [resets, setResets] = useState(0);

    return (
        <SectionCard title={t('supplier.onboarding.sections.security')}>
            <dl className="mb-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <Detail
                    label={t('supplier.onboarding.login_label')}
                    value={`${supplier.email} · ${supplier.mobile}`}
                />
                <Detail
                    label={t('supplier.onboarding.password_status')}
                    value={
                        supplier.must_change_password
                            ? t('supplier.onboarding.password_owed')
                            : supplier.password_changed_at
                              ? t('supplier.onboarding.password_changed', {
                                    date: new Date(
                                        supplier.password_changed_at,
                                    ).toLocaleDateString(locale),
                                })
                              : t('supplier.onboarding.password_unknown')
                    }
                />
            </dl>

            {supplier.can_manage_credentials && (
                <div className="space-y-4 border-t pt-4">
                    <Form
                        {...ManagedSupplierController.setPassword.form(
                            supplier.id,
                        )}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        // The password boxes keep their own state; a new key
                        // clears them once the password is set.
                        onSuccess={() => setResets((count) => count + 1)}
                        className="space-y-3"
                    >
                        {({ processing, errors }) => (
                            <>
                                <p className="text-sm font-medium">
                                    {t('supplier.onboarding.set_password')}
                                </p>
                                <PasswordGeneratorField
                                    key={resets}
                                    errors={errors}
                                />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="hidden"
                                        name="must_change_password"
                                        value="0"
                                    />
                                    <input
                                        type="checkbox"
                                        name="must_change_password"
                                        value="1"
                                        defaultChecked
                                    />
                                    {t(
                                        'supplier.onboarding.must_change_password',
                                    )}
                                </label>
                                <FormField
                                    label={t('managed_accounts.fields.reason')}
                                    error={errors.reason}
                                    required
                                >
                                    {(field) => (
                                        <ReasonTextarea
                                            {...field}
                                            context="set_password"
                                            name="reason"
                                            required
                                        />
                                    )}
                                </FormField>
                                <SubmitButton processing={processing}>
                                    {t('managed_accounts.set_password')}
                                </SubmitButton>
                            </>
                        )}
                    </Form>

                    {!supplier.must_change_password && (
                        <Form
                            {...ManagedSupplierController.setPassword.form(
                                supplier.id,
                            )}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="flex flex-wrap items-end gap-2 border-t pt-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="only_require_change"
                                        value="1"
                                    />
                                    <FormField
                                        label={t(
                                            'supplier.onboarding.require_change_reason',
                                        )}
                                        error={errors.reason}
                                        className="min-w-48 flex-1"
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="reason"
                                                required
                                                minLength={5}
                                            />
                                        )}
                                    </FormField>
                                    <SubmitButton
                                        processing={processing}
                                        variant="outline"
                                    >
                                        {t(
                                            'supplier.onboarding.require_change',
                                        )}
                                    </SubmitButton>
                                </>
                            )}
                        </Form>
                    )}
                </div>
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

/** Closing the account for good. */
export function DeactivateSection({ supplierId }: { supplierId: string }) {
    const { t } = useTranslation();

    return (
        <SectionCard
            title={t('supplier.onboarding.deactivate_title')}
            description={t('supplier.onboarding.deactivate_help')}
        >
            <Form
                {...ManagedSupplierController.deactivate.form(supplierId)}
                options={{ preserveScroll: true }}
                className="space-y-3"
            >
                {({ processing, errors }) => (
                    <>
                        <FormField
                            label={t('managed_accounts.fields.reason')}
                            error={errors.reason}
                            required
                        >
                            {(field) => (
                                <ReasonTextarea
                                    {...field}
                                    context="account_suspend"
                                    name="reason"
                                    required
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('supplier.onboarding.note_to_supplier')}
                            error={errors.note}
                        >
                            {(field) => <Input {...field} name="note" />}
                        </FormField>
                        <SubmitButton
                            processing={processing}
                            variant="destructive"
                        >
                            {t('supplier.onboarding.deactivate')}
                        </SubmitButton>
                    </>
                )}
            </Form>
        </SectionCard>
    );
}
