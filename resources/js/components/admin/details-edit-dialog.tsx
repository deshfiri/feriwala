import { Form } from '@inertiajs/react';
import type { FormComponentRef, FormDataConvertible } from '@inertiajs/core';
import {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { ReasonContext } from '@/lib/reasons';
import type { RouteFormDefinition } from '@/wayfinder';

export type FormValues = Record<string, string>;

export type EditSection = { key: string; label: string };

/**
 * One value the pop-up watches: which section it belongs to, and how to read
 * it out of the form, so only the sections that changed are sent.
 */
export type EditField = {
    key: string;
    section: string;
    /** The value compared; the field of the same name by default. */
    read?: (values: FormValues) => string;
    /** Changed by something other than its value (an area picked from a list). */
    touched?: boolean;
};

type Errors = Record<string, string | undefined>;

/** The form's values as plain strings, the way they are compared. */
const flat = (data: Record<string, unknown>): FormValues =>
    Object.fromEntries(
        Object.entries(data).map(([key, value]) => [
            key,
            typeof value === 'string'
                ? value
                : typeof value === 'number' || typeof value === 'boolean'
                  ? String(value)
                  : value === null || value === undefined
                    ? ''
                    : JSON.stringify(value),
        ]),
    );

/**
 * The account pages' one "Edit details" pop-up (D128): every part of the
 * details in one place, in sections, each filled with what is stored now.
 * Save sends what changed, with the reason, in one request, and the page
 * under it refreshes in place. Closing with changes asks first, so nothing
 * typed is lost by a stray click.
 */
export default function DetailsEditDialog({
    open,
    onOpenChange,
    title,
    description,
    form,
    sections,
    fields,
    reasonContext,
    children,
    transform,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: string;
    /** The wayfinder `.form()` of where it is saved. */
    form: RouteFormDefinition<'post'>;
    sections: EditSection[];
    fields: EditField[];
    reasonContext: ReasonContext;
    /** Each section's fields, told the server's errors. */
    children: (section: string, errors: Errors) => ReactNode;
    /** What is sent, given what the form holds and which sections changed. */
    transform?: (
        data: Record<string, FormDataConvertible>,
        changed: string[],
    ) => Record<string, FormDataConvertible>;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [dirty, setDirty] = useState(false);

    const close = useCallback(async () => {
        if (
            dirty &&
            !(await confirm({
                title: t('account.profile_edit.discard_title'),
                description: t('account.profile_edit.discard_description'),
                confirmLabel: t('account.profile_edit.discard'),
            }))
        ) {
            return;
        }

        setDirty(false);
        onOpenChange(false);
    }, [confirm, dirty, onOpenChange, t]);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => (next ? onOpenChange(true) : void close())}
        >
            <DialogContent
                className="flex max-h-[90vh] flex-col gap-0 p-0 sm:max-w-2xl"
                data-test="edit-details-dialog"
                // Opens to read first: no field grabbed, no text selected.
                onOpenAutoFocus={(event) => event.preventDefault()}
            >
                <DialogHeader className="border-b p-5">
                    <DialogTitle>{title}</DialogTitle>
                    {description && (
                        <DialogDescription>{description}</DialogDescription>
                    )}
                </DialogHeader>

                {open && (
                    <Sections
                        form={form}
                        sections={sections}
                        fields={fields}
                        context={reasonContext}
                        transform={transform}
                        onDirty={setDirty}
                        onCancel={() => void close()}
                        onSaved={() => {
                            setDirty(false);
                            onOpenChange(false);
                        }}
                    >
                        {children}
                    </Sections>
                )}
            </DialogContent>
        </Dialog>
    );
}

function Sections({
    form,
    sections,
    fields,
    context,
    transform,
    onDirty,
    onCancel,
    onSaved,
    children,
}: {
    form: RouteFormDefinition<'post'>;
    sections: EditSection[];
    fields: EditField[];
    /** The reason list for this edit, handed on as the caller chose it. */
    context: ReasonContext;
    transform?: (
        data: Record<string, FormDataConvertible>,
        changed: string[],
    ) => Record<string, FormDataConvertible>;
    onDirty: (dirty: boolean) => void;
    onCancel: () => void;
    onSaved: () => void;
    children: (section: string, errors: Errors) => ReactNode;
}) {
    const { t } = useTranslation();
    const ref = useRef<FormComponentRef>(null);
    const [start, setStart] = useState<FormValues | null>(null);
    const [now, setNow] = useState<FormValues | null>(null);

    const read = useCallback(
        () => flat((ref.current?.getData() ?? {}) as Record<string, unknown>),
        [],
    );

    // What the form opened with: the yardstick every change is measured by.
    useEffect(() => {
        const frame = requestAnimationFrame(() => {
            const first = read();
            setStart(first);
            setNow(first);
        });

        return () => cancelAnimationFrame(frame);
    }, [read]);

    const changed = useMemo(() => {
        if (start === null || now === null) {
            return [];
        }

        const valueOf = (field: EditField, values: FormValues) =>
            (field.read
                ? field.read(values)
                : (values[field.key] ?? '')
            ).trim();

        return [
            ...new Set(
                fields
                    .filter(
                        (field) =>
                            field.touched === true ||
                            valueOf(field, start) !== valueOf(field, now),
                    )
                    .map((field) => field.section),
            ),
        ];
    }, [fields, start, now]);

    useEffect(() => {
        onDirty(changed.length > 0);
    }, [changed.length, onDirty]);

    // Read just after the event, never during it. Drawn again between a
    // list's `input` and its `change`, a select fell back to its old value
    // and the reason picked was lost (2026-12-27).
    const refresh = () => window.setTimeout(() => setNow(read()), 0);

    return (
        <Form
            ref={ref}
            {...form}
            // Sent as the form holds it: an address block stays a block.
            transform={(data) =>
                transform
                    ? transform(
                          data as Record<string, FormDataConvertible>,
                          changed,
                      )
                    : (data as Record<string, FormDataConvertible>)
            }
            options={{ preserveScroll: true, preserveState: true }}
            onSuccess={onSaved}
            onChange={refresh}
            onInput={refresh}
            // A choice made in a list drawn outside the form (a country, an
            // area) reaches here through React; read it once it has landed.
            onClick={refresh}
            // The server checks every field and names the one that is wrong.
            noValidate
            className="flex min-h-0 flex-1 flex-col"
        >
            {({ errors, processing }) => (
                <>
                    <div className="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
                        {sections.map((section, index) => (
                            <fieldset
                                key={section.key}
                                className={
                                    index > 0
                                        ? 'space-y-4 border-t pt-5'
                                        : 'space-y-4'
                                }
                                data-test={`edit-section-${section.key}`}
                            >
                                {/* One part needs no heading of its own:
                                    the pop-up's title already names it. */}
                                <legend
                                    className={
                                        sections.length > 1
                                            ? 'float-left mb-4 w-full text-sm font-semibold'
                                            : 'sr-only'
                                    }
                                >
                                    {section.label}
                                </legend>
                                <div className="clear-left space-y-4">
                                    {children(section.key, errors as Errors)}
                                </div>
                            </fieldset>
                        ))}

                        <div className="border-t pt-5">
                            <FormField
                                label={t('account.edit_details.reason')}
                                error={errors.reason}
                                required
                            >
                                {(field) => (
                                    <ReasonTextarea
                                        {...field}
                                        context={context}
                                        name="reason"
                                        rows={2}
                                    />
                                )}
                            </FormField>
                        </div>
                    </div>

                    <DialogFooter className="gap-2 border-t p-4 sm:gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onCancel}
                            disabled={processing}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={processing || changed.length === 0}
                            aria-busy={processing || undefined}
                            data-test="edit-save"
                        >
                            {processing && <Spinner />}
                            {t('account.edit_details.submit')}
                        </Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}
