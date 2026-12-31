import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import NativeSelect from '@/components/forms/native-select';
import ReasonTextarea from '@/components/forms/reason-textarea';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { REASON_PRESETS, type ReasonContext } from '@/lib/reasons';
import { sendBack } from '@/routes/admin/activations';

/**
 * What can be sent back (D117): the application's fields, and each document
 * of the approved verification on its own (D120).
 */
export type SendBackOptions = {
    allowed: boolean;
    fields: {
        key: string;
        section: 'personal' | 'business' | 'domain';
        label: string;
        /** Which ready-made reasons fit it; a new field comes with the general ones. */
        reasons: string;
    }[];
    kyc_sections: {
        key: string;
        name: string;
        documents: { key: string; name: string }[];
    }[];
};

type Group = 'fields' | 'kyc_documents';
type Picked = Record<string, string>;

const SECTIONS = ['personal', 'business', 'domain'] as const;

const OWN_NOTE = '';

/**
 * The ready-made reasons for an item: a field says which list fits it (any
 * field added later comes with the general list), a document takes the KYC
 * ones (D120).
 */
const presetsFor = (reasons: string) =>
    REASON_PRESETS[reasons as ReasonContext] ??
    REASON_PRESETS.correction_general;

/**
 * Send an application back for correction (D117): tick exactly what is wrong,
 * any field or any single document (D120). Each ticked item comes with a
 * ready-made reason already chosen, which can be changed, and a note of the
 * reviewer's own; the partner reads both beside it. The partner is shown only
 * those to fix; everything else stays as it is.
 */
export default function SendBackPanel({
    accountId,
    options,
    open,
    onClose,
}: {
    accountId: string;
    options: SendBackOptions;
    open: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm<{
        fields: Picked;
        kyc_documents: Picked;
        feedback: string;
        reason: string;
        internal_note: string;
    }>({
        fields: {},
        kyc_documents: {},
        feedback: '',
        reason: '',
        internal_note: '',
    });
    // Each ticked item's ready-made reason and own note; what is sent is the two together.
    const [choices, setChoices] = useState<
        Record<string, { preset: string; note: string }>
    >({});
    const errors = form.errors as Record<string, string | undefined>;
    const picked =
        Object.keys(form.data.fields).length +
        Object.keys(form.data.kyc_documents).length;

    const textOf = (preset: string, note: string) =>
        [preset === OWN_NOTE ? '' : t(`reasons.items.${preset}`), note.trim()]
            .filter((part) => part !== '')
            .join(' ');

    const choose = (
        group: Group,
        key: string,
        choice: { preset: string; note: string } | null,
    ) => {
        const id = `${group}:${key}`;
        const next = { ...form.data[group] };
        const nextChoices = { ...choices };

        if (choice === null) {
            delete next[key];
            delete nextChoices[id];
        } else {
            next[key] = textOf(choice.preset, choice.note);
            nextChoices[id] = choice;
        }

        setChoices(nextChoices);
        form.setData(group, next);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(sendBack(accountId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setChoices({});
                onClose();
            },
        });
    };

    const item = (
        group: Group,
        key: string,
        label: string,
        reasons: string,
    ) => {
        const choice = choices[`${group}:${key}`];
        const id = `send-back-${group}-${key}`;
        const presets = presetsFor(reasons);

        return (
            <li key={key} className="space-y-2">
                <div className="flex items-center gap-3">
                    <Checkbox
                        id={id}
                        checked={choice !== undefined}
                        onCheckedChange={(checked) =>
                            choose(
                                group,
                                key,
                                checked === true
                                    ? { preset: presets[0], note: '' }
                                    : null,
                            )
                        }
                    />
                    <Label htmlFor={id} className="font-normal">
                        {label}
                    </Label>
                </div>
                {choice && (
                    <div className="ml-7 grid gap-2">
                        <NativeSelect
                            aria-label={t('activation.send_back.reason_for', {
                                field: label,
                            })}
                            value={choice.preset}
                            onChange={(event) =>
                                choose(group, key, {
                                    ...choice,
                                    preset: event.target.value,
                                })
                            }
                        >
                            {presets.map((preset) => (
                                <option key={preset} value={preset}>
                                    {t(`reasons.items.${preset}`)}
                                </option>
                            ))}
                            <option value={OWN_NOTE}>
                                {t('activation.send_back.own_note')}
                            </option>
                        </NativeSelect>
                        <Input
                            aria-label={t('activation.send_back.note_for', {
                                field: label,
                            })}
                            placeholder={t('activation.send_back.note')}
                            value={choice.note}
                            maxLength={300}
                            onChange={(event) =>
                                choose(group, key, {
                                    ...choice,
                                    note: event.target.value,
                                })
                            }
                        />
                    </div>
                )}
            </li>
        );
    };

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()}>
            <SheetContent side="right" className="w-full sm:max-w-xl">
                <form
                    onSubmit={submit}
                    className="flex min-h-0 flex-1 flex-col"
                >
                    <SheetHeader>
                        <SheetTitle>
                            {t('activation.send_back.title')}
                        </SheetTitle>
                        <SheetDescription>
                            {t('activation.send_back.description')}
                        </SheetDescription>
                    </SheetHeader>

                    <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-4 pb-4">
                        {SECTIONS.filter((section) =>
                            options.fields.some(
                                (field) => field.section === section,
                            ),
                        ).map((section) => (
                            <fieldset key={section} className="space-y-3">
                                <legend className="mb-3 text-sm font-semibold">
                                    {t(
                                        `activation.send_back.sections.${section}`,
                                    )}
                                </legend>
                                <ul className="space-y-3">
                                    {options.fields
                                        .filter(
                                            (field) =>
                                                field.section === section,
                                        )
                                        .map((field) =>
                                            item(
                                                'fields',
                                                field.key,
                                                field.label,
                                                field.reasons,
                                            ),
                                        )}
                                </ul>
                            </fieldset>
                        ))}

                        {/* Each part of the approved verification, document
                            by document (D120). */}
                        {options.kyc_sections.map((section) => (
                            <fieldset key={section.key} className="space-y-3">
                                <legend className="mb-3 text-sm font-semibold">
                                    {section.name}
                                </legend>
                                <ul className="space-y-3">
                                    {section.documents.map((document) =>
                                        item(
                                            'kyc_documents',
                                            document.key,
                                            document.name,
                                            'kyc_send_back',
                                        ),
                                    )}
                                </ul>
                            </fieldset>
                        ))}

                        <div className="grid gap-2">
                            <Label htmlFor="send-back-feedback">
                                {t('activation.send_back.message')}
                            </Label>
                            <Textarea
                                id="send-back-feedback"
                                rows={3}
                                value={form.data.feedback}
                                placeholder={t('reasons.sent_back.application')}
                                onChange={(event) =>
                                    form.setData('feedback', event.target.value)
                                }
                            />
                            <p className="text-muted-foreground text-sm">
                                {t('reasons.left_empty')}
                            </p>
                            <InputError message={errors.feedback} />
                        </div>
                    </div>

                    <SheetFooter className="border-border border-t">
                        <div className="grid w-full gap-3">
                            {(errors.send_back || errors.fields) && (
                                <Notice tone="danger" inset role="alert">
                                    {errors.send_back ?? errors.fields}
                                </Notice>
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="send-back-reason">
                                    {t('activation.send_back.reason')}
                                </Label>
                                <ReasonTextarea
                                    context="activation_corrections"
                                    id="send-back-reason"
                                    rows={2}
                                    value={form.data.reason}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errors.reason} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="send-back-internal-note">
                                    {t('activation.send_back.internal_note')}
                                </Label>
                                <Input
                                    id="send-back-internal-note"
                                    value={form.data.internal_note}
                                    onChange={(event) =>
                                        form.setData(
                                            'internal_note',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={t('support.note_placeholder')}
                                />
                            </div>
                            <div className="flex items-center justify-between gap-2 pt-1">
                                <span className="text-muted-foreground text-sm">
                                    {t('activation.send_back.picked', {
                                        count: String(picked),
                                    })}
                                </span>
                                <div className="flex gap-2">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={onClose}
                                        disabled={form.processing}
                                    >
                                        {t('common.actions.cancel')}
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={
                                            form.processing || picked === 0
                                        }
                                    >
                                        {form.processing && <Spinner />}
                                        {t('activation.send_back.submit')}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </SheetFooter>
                </form>
            </SheetContent>
        </Sheet>
    );
}
