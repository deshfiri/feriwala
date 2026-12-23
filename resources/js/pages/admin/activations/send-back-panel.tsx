import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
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
import { sendBack } from '@/routes/admin/activations';

/** What can be sent back (D117): the application's fields, the verification's sections. */
export type SendBackOptions = {
    allowed: boolean;
    fields: {
        key: string;
        section: 'personal' | 'business' | 'domain';
        label: string;
    }[];
    kyc_sections: { key: string; name: string }[];
};

type Picked = Record<string, string>;

const SECTIONS = ['personal', 'business', 'domain'] as const;

/**
 * Send an application back for correction (D117): tick exactly what is wrong,
 * each with an optional note the partner reads beside it, and write one
 * message. The partner is shown only those fields, or only those parts of
 * their verification, to fix; everything else stays as it is.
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
        kyc_sections: Picked;
        feedback: string;
        reason: string;
        internal_note: string;
    }>({
        fields: {},
        kyc_sections: {},
        feedback: '',
        reason: '',
        internal_note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const picked =
        Object.keys(form.data.fields).length +
        Object.keys(form.data.kyc_sections).length;

    const toggle = (
        group: 'fields' | 'kyc_sections',
        key: string,
        on: boolean,
    ) => {
        const next = { ...form.data[group] };

        if (on) {
            next[key] = '';
        } else {
            delete next[key];
        }

        form.setData(group, next);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(sendBack(accountId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
        });
    };

    const item = (
        group: 'fields' | 'kyc_sections',
        key: string,
        label: string,
    ) => {
        const chosen = key in form.data[group];
        const id = `send-back-${group}-${key}`;

        return (
            <li key={key} className="space-y-2">
                <div className="flex items-center gap-3">
                    <Checkbox
                        id={id}
                        checked={chosen}
                        onCheckedChange={(checked) =>
                            toggle(group, key, checked === true)
                        }
                    />
                    <Label htmlFor={id} className="font-normal">
                        {label}
                    </Label>
                </div>
                {chosen && (
                    <Input
                        aria-label={t('activation.send_back.note_for', {
                            field: label,
                        })}
                        placeholder={t('activation.send_back.note')}
                        value={form.data[group][key]}
                        maxLength={500}
                        onChange={(event) =>
                            form.setData(group, {
                                ...form.data[group],
                                [key]: event.target.value,
                            })
                        }
                        className="ml-7 w-[calc(100%-1.75rem)]"
                    />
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
                        {SECTIONS.map((section) => (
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
                                            ),
                                        )}
                                </ul>
                            </fieldset>
                        ))}

                        {options.kyc_sections.length > 0 && (
                            <fieldset className="space-y-3">
                                <legend className="mb-1 text-sm font-semibold">
                                    {t('activation.send_back.sections.kyc')}
                                </legend>
                                <p className="text-muted-foreground text-sm">
                                    {t('activation.send_back.kyc_help')}
                                </p>
                                <ul className="space-y-3">
                                    {options.kyc_sections.map((section) =>
                                        item(
                                            'kyc_sections',
                                            section.key,
                                            section.name,
                                        ),
                                    )}
                                </ul>
                            </fieldset>
                        )}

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
