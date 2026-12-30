import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import DescriptionEditor from '@/components/forms/description-editor';
import FormField from '@/components/forms/form-field';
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
import { isAddress } from '@/hooks/use-content-uploads';
import { useTranslation } from '@/hooks/use-translation';

/** A text, a link, or the title and description of a file, as they are written. */
export type Written = {
    kind: 'text' | 'link' | 'file';
    type: string;
    body: string;
    url: string;
    label: string;
    description: string;
};

/**
 * A text, a link, or what is said of a file, changed in a small window. Text is plain: what is typed is
 * what Partners copy, line for line.
 */
export default function WrittenDialog({
    value,
    busy = false,
    onSave,
    onClose,
}: {
    /** What to start from; null while closed. */
    value: Written | null;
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
    const good = isText
        ? draft.body.trim() !== ''
        : draft.kind === 'file' || isAddress(draft.url);
    const set = (values: Partial<Written>) => setDraft({ ...draft, ...values });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setTried(true);

        if (good) {
            onSave(draft);
        }
    };

    const title = t(`content_library.form.${draft.kind}_edit`);

    return (
        <Dialog
            open={value !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent
                aria-describedby={undefined}
                className="max-h-[92dvh] overflow-y-auto sm:max-w-2xl"
            >
                <form onSubmit={submit} className="space-y-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                    </DialogHeader>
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
                            {draft.kind === 'link' && (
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
                            )}
                            <FormField
                                label={t('content_library.form.item_title')}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        maxLength={255}
                                        value={draft.label}
                                        onChange={(event) =>
                                            set({ label: event.target.value })
                                        }
                                        placeholder={t('placeholder.headline')}
                                    />
                                )}
                            </FormField>
                            <div className="grid min-w-0 gap-2">
                                <span className="text-sm leading-none font-medium">
                                    {t('content_library.form.item_description')}
                                </span>
                                <DescriptionEditor
                                    name="description"
                                    label={t(
                                        'content_library.form.item_description',
                                    )}
                                    defaultValue={draft.description}
                                    onChange={(description) =>
                                        setDraft(
                                            (now) =>
                                                now && { ...now, description },
                                        )
                                    }
                                    placeholder={t('placeholder.social_text')}
                                />
                            </div>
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
                            {t('content_library.form.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
