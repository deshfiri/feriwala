import { useForm } from '@inertiajs/react';
import { Pencil } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import type { AddressPlace } from '@/components/address-book/area-picker';
import ReasonTextarea from '@/components/forms/reason-textarea';
import Textarea from '@/components/forms/textarea';
import type { DiallingCode } from '@/components/forms/phone-field';
import InputError from '@/components/input-error';
import OrderAddressFields, {
    OrderPhoneField,
} from '@/components/orders/order-address-fields';
import type { PartnerOrderLines } from '@/components/orders/partner-edit-products-dialog';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';

type Fields = Record<string, string | null>;

/**
 * What a business's own "Edit order" starts from
 * (App\Domain\Order\Queries\PartnerOrderEditor): only who the order is for,
 * where it goes and the note.
 */
export type PartnerOrderEditorData = {
    url: string;
    number: number;
    can_edit: boolean;
    closed_message: string | null;
    form: {
        customer: Fields | null;
        shipping_address: Fields | null;
        billing_address: Fields | null;
        customer_note: string | null;
    };
    places: {
        shipping_address: AddressPlace | null;
        billing_address: AddressPlace | null;
    };
    dialling_codes: DiallingCode[];
    /** The products, while they may still be changed here (cash on delivery, before processing). */
    lines?: PartnerOrderLines | null;
};

type Tab = 'customer' | 'address';

const newKey = (): string =>
    typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random().toString(36).slice(2)}`;

// A field saved empty and one never saved are the same: neither is a change.
const changedFields = (before: Fields | null, after: Fields): Fields =>
    Object.fromEntries(
        Object.entries(after).filter(
            ([field, value]) => ((before ?? {})[field] ?? '') !== (value ?? ''),
        ),
    );

/**
 * "Edit order" for the business that owns the order, laid out as Banij staff's
 * editor is — but only its Customer and Address tabs. Products, prices and
 * payment are never reachable here, and the server refuses any change once the
 * order reaches processing. Every save is one recorded revision with a reason.
 */
export default function PartnerEditOrderDialog({
    editor,
    reference,
    size = 'default',
}: {
    editor: PartnerOrderEditorData;
    reference: string;
    size?: 'default' | 'sm';
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState<Tab>('customer');
    const [customer, setCustomer] = useState<Fields>(
        editor.form.customer ?? {},
    );
    const [shipping, setShipping] = useState<Fields>(
        editor.form.shipping_address ?? {},
    );
    const [billing, setBilling] = useState<Fields>(
        editor.form.billing_address ?? {},
    );
    const [note, setNote] = useState(editor.form.customer_note ?? '');
    const form = useForm({ reason: '', idempotency_key: newKey() });
    const errors = form.errors as Record<string, string | undefined>;
    const codes = editor.dialling_codes;

    const payload = useMemo(() => {
        const data: Record<string, unknown> = {
            base_revision: editor.number,
        };
        const customerChanges = changedFields(editor.form.customer, customer);
        const shippingChanges = changedFields(
            editor.form.shipping_address,
            shipping,
        );
        const billingChanges = changedFields(
            editor.form.billing_address,
            billing,
        );

        if (Object.keys(customerChanges).length > 0) {
            data.customer = customerChanges;
        }

        if (Object.keys(shippingChanges).length > 0) {
            data.shipping_address = shippingChanges;
        }

        if (Object.keys(billingChanges).length > 0) {
            data.billing_address = billingChanges;
        }

        if (note !== (editor.form.customer_note ?? '')) {
            data.customer_note = note;
        }

        return data;
    }, [editor, customer, shipping, billing, note]);

    const dirty = Object.keys(payload).length > 1;

    if (!editor.can_edit) {
        return null;
    }

    const reset = () => {
        setCustomer(editor.form.customer ?? {});
        setShipping(editor.form.shipping_address ?? {});
        setBilling(editor.form.billing_address ?? {});
        setNote(editor.form.customer_note ?? '');
        setTab('customer');
        form.reset();
        form.clearErrors();
        form.setData('idempotency_key', newKey());
    };

    const close = async () => {
        if (form.processing) {
            return;
        }

        if (dirty || form.data.reason.trim() !== '') {
            const discard = await confirm({
                title: t('orders.amend.discard_title'),
                description: t('orders.amend.discard_body'),
                confirmLabel: t('orders.amend.discard'),
            });

            if (!discard) {
                return;
            }
        }

        setOpen(false);
        reset();
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (form.processing || !dirty) {
            return;
        }

        form.transform((data) => ({
            ...payload,
            reason: data.reason.trim(),
            idempotency_key: data.idempotency_key,
        }));
        form.post(editor.url, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                reset();
            },
        });
    };

    const customerText = (field: string) => (
        <div key={field} className="grid min-w-0 content-start gap-1.5">
            <Label htmlFor={`partner-customer-${field}`}>
                {t(`orders.revision.fields.${field}`)}
            </Label>
            <Input
                id={`partner-customer-${field}`}
                type={field === 'email' ? 'email' : 'text'}
                value={customer[field] ?? ''}
                disabled={form.processing}
                onChange={(event) =>
                    setCustomer({ ...customer, [field]: event.target.value })
                }
                aria-invalid={errors[`customer.${field}`] ? true : undefined}
                autoComplete="off"
            />
            <InputError message={errors[`customer.${field}`]} />
        </div>
    );

    const tabs = [
        {
            key: 'customer',
            label: t('orders.amend.tabs.customer'),
            hasError: Object.keys(errors).some(
                (key) => key.startsWith('customer') || key === 'customer_note',
            ),
        },
        {
            key: 'address',
            label: t('orders.amend.tabs.address'),
            hasError: Object.keys(errors).some((key) =>
                key.includes('address'),
            ),
        },
    ];

    return (
        <>
            <Button variant="outline" size={size} onClick={() => setOpen(true)}>
                <Pencil className="size-4" aria-hidden="true" />
                {t('orders.partner_view.edit')}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (next) {
                        setOpen(true);
                    } else {
                        void close();
                    }
                }}
            >
                <DialogContent className="flex max-h-[94vh] w-[calc(100vw-1rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl">
                    <DialogHeader className="border-b px-4 py-4 sm:px-6">
                        <DialogTitle className="text-lg break-words">
                            {t('orders.partner_view.edit_title', { reference })}
                        </DialogTitle>
                        <DialogDescription>
                            {t('orders.partner_view.edit_description')}
                        </DialogDescription>
                    </DialogHeader>

                    <form
                        onSubmit={save}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div className="px-4 sm:px-6">
                            <SectionTabs
                                items={tabs}
                                active={tab}
                                onChange={(key) => setTab(key as Tab)}
                            />
                        </div>

                        <div className="min-h-0 flex-1 space-y-6 overflow-y-auto p-4 sm:p-6">
                            <SectionTabPanel tab="customer" active={tab}>
                                {/* An order kept without customer details (a wholesale order) edits only its note. */}
                                {editor.form.customer && (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {customerText('name')}
                                        {customerText('email')}
                                        <OrderPhoneField
                                            id="partner-customer-mobile"
                                            label={t('orders.amend.mobile')}
                                            value={customer.mobile ?? null}
                                            codes={codes}
                                            disabled={form.processing}
                                            error={errors['customer.mobile']}
                                            onChange={(value) =>
                                                setCustomer({
                                                    ...customer,
                                                    mobile: value,
                                                })
                                            }
                                        />
                                        {Object.keys(customer)
                                            .filter(
                                                (field) =>
                                                    ![
                                                        'name',
                                                        'email',
                                                        'mobile',
                                                    ].includes(field),
                                            )
                                            .map((field) =>
                                                customerText(field),
                                            )}
                                    </div>
                                )}
                                <div className="grid gap-1.5">
                                    <Label htmlFor="partner-edit-note">
                                        {t('orders.revision.customer_note')}
                                    </Label>
                                    <Textarea
                                        id="partner-edit-note"
                                        value={note}
                                        maxLength={2000}
                                        disabled={form.processing}
                                        onChange={(event) =>
                                            setNote(event.target.value)
                                        }
                                    />
                                    <InputError
                                        message={errors.customer_note}
                                    />
                                </div>
                            </SectionTabPanel>

                            <SectionTabPanel tab="address" active={tab}>
                                <section className="space-y-3">
                                    <h3 className="text-sm font-medium">
                                        {t('orders.revision.shipping_address')}
                                    </h3>
                                    <OrderAddressFields
                                        prefix="shipping_address"
                                        values={shipping}
                                        place={editor.places.shipping_address}
                                        codes={codes}
                                        editable={!form.processing}
                                        errors={errors}
                                        onChange={setShipping}
                                    />
                                </section>
                                {Object.keys(billing).length > 0 && (
                                    <section className="space-y-3">
                                        <h3 className="text-sm font-medium">
                                            {t(
                                                'orders.revision.billing_address',
                                            )}
                                        </h3>
                                        <OrderAddressFields
                                            prefix="billing_address"
                                            values={billing}
                                            place={
                                                editor.places.billing_address
                                            }
                                            codes={codes}
                                            editable={!form.processing}
                                            errors={errors}
                                            onChange={setBilling}
                                        />
                                    </section>
                                )}
                            </SectionTabPanel>
                        </div>

                        <div className="space-y-3 border-t px-4 py-4 sm:px-6">
                            <div className="grid gap-1.5">
                                <Label htmlFor="partner-edit-reason">
                                    {t('orders.amend.reason')}
                                </Label>
                                <ReasonTextarea
                                    context="order_revision"
                                    id="partner-edit-reason"
                                    value={form.data.reason}
                                    maxLength={1000}
                                    disabled={form.processing}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                    aria-invalid={
                                        errors.reason ? true : undefined
                                    }
                                />
                                <InputError
                                    message={errors.reason ?? errors.revision}
                                />
                            </div>
                            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => void close()}
                                    disabled={form.processing}
                                >
                                    {t('orders.amend.cancel')}
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={!dirty || form.processing}
                                >
                                    {form.processing
                                        ? t('orders.amend.saving')
                                        : t('orders.amend.save')}
                                </Button>
                            </div>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
