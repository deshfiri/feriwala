import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/** A text or a link as it is written: what the server is sent of it. */
export type Written = {
    kind: 'text' | 'link';
    type: string;
    body: string;
    url: string;
    label: string;
    description: string;
};

export const nothingWritten = (
    kind: Written['kind'],
    type: string,
): Written => ({ kind, type, body: '', url: '', label: '', description: '' });

export function isAddress(value: string): boolean {
    try {
        return ['http:', 'https:'].includes(new URL(value.trim()).protocol);
    } catch {
        return false;
    }
}

/**
 * A text or a link, written in a small window. Text is plain: what is typed is
 * what Partners copy, line for line.
 */
export default function WrittenDialog({
    value,
    types,
    editing,
    nameOf,
    busy = false,
    onSave,
    onClose,
}: {
    /** What to start from; null while closed. */
    value: Written | null;
    /** The types it may be; none to leave the type as it is. */
    types: string[];
    editing: boolean;
    /** What it will be called, for its type. */
    nameOf?: (type: string) => string;
    busy?: boolean;
    onSave: (written: Written) => void;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState<Written | null>(value);
    const [tried, setTried] = useState(false);

    useEffect(() => {
        if (value !== null) {
            setDraft(value);
            setTried(false);
        }
    }, [value]);

    if (draft === null) {
        return null;
    }

    const isText = draft.kind === 'text';
    const good = isText ? draft.body.trim() !== '' : isAddress(draft.url);
    const set = (values: Partial<Written>) => setDraft({ ...draft, ...values });
    const name = nameOf?.(draft.type) ?? '';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTried(true);

        if (good) {
            onSave(draft);
        }
    };

    const verb = editing ? 'edit' : 'add';
    const title = editing
        ? t(`content_library.form.${draft.kind}_edit`)
        : t(`content_library.form.${verb}_${draft.kind}`);

    return (
        <Dialog
            open={value !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent aria-describedby={undefined} className="sm:max-w-xl">
                <form onSubmit={submit} className="space-y-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                    </DialogHeader>
                    {types.length > 1 && (
                        <FormField label={t('content_library.form.text_type')}>
                            {(field) => (
                                <NativeSelect
                                    {...field}
                                    value={draft.type}
                                    onChange={(event) =>
                                        set({ type: event.target.value })
                                    }
                                >
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {t(`content_library.types.${type}`)}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                    )}
                    {isText ? (
                        <FormField
                            label={t('content_library.form.text')}
                            error={
                                tried && !good
                                    ? t('content_library.errors.empty_item')
                                    : undefined
                            }
                            required
                        >
                            {(field) => (
                                <Textarea
                                    {...field}
                                    value={draft.body}
                                    onChange={(event) =>
                                        set({ body: event.target.value })
                                    }
                                    placeholder={t(
                                        'content_library.form.text_placeholder',
                                    )}
                                    className="max-h-[50dvh] min-h-48 leading-6"
                                />
                            )}
                        </FormField>
                    ) : (
                        <>
                            <FormField
                                label={t('content_library.form.link_url')}
                                error={
                                    tried && !good
                                        ? t('content_library.form.link_bad')
                                        : undefined
                                }
                                required
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        type="url"
                                        inputMode="url"
                                        value={draft.url}
                                        onChange={(event) =>
                                            set({ url: event.target.value })
                                        }
                                        placeholder="https://"
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t('content_library.form.link_label')}
                                hint={
                                    name === ''
                                        ? undefined
                                        : t(
                                              'content_library.form.link_label_hint',
                                              { name },
                                          )
                                }
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        maxLength={255}
                                        value={draft.label}
                                        onChange={(event) =>
                                            set({ label: event.target.value })
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t(
                                    'content_library.form.link_description',
                                )}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        maxLength={2000}
                                        value={draft.description}
                                        onChange={(event) =>
                                            set({
                                                description: event.target.value,
                                            })
                                        }
                                    />
                                )}
                            </FormField>
                        </>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t('content_library.form.cancel')}
                        </Button>
                        <Button type="submit" disabled={busy}>
                            {busy && <Spinner />}
                            {t(
                                editing
                                    ? 'content_library.form.save'
                                    : 'content_library.form.add',
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
