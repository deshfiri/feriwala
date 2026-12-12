import { Form } from '@inertiajs/react';
import { Paperclip, SendHorizontal } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import InputError from '@/components/input-error';
import Textarea from '@/components/forms/textarea';
import SavedReplyComposer, {
    type SavedReply,
    type SavedReplyFill,
} from '@/components/support/saved-reply-composer';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { SupportLimits } from '@/types/support';

/**
 * The reply box under a conversation: text, files, and whatever extra
 * controls the page adds (an agent's "internal note" switch and "then" status).
 * The form resets after a successful send so a second message starts clean.
 */
export default function ReplyForm({
    form,
    limits,
    placeholder,
    submitLabel,
    extra,
    savedReplies,
    fill = {},
    manageSavedRepliesUrl,
}: {
    form: {
        action: string;
        method: 'get' | 'post' | 'put' | 'patch' | 'delete';
    };
    limits: SupportLimits;
    placeholder: string;
    submitLabel: string;
    extra?: ReactNode;
    /** Staff only: the saved replies "/" offers in the reply box. */
    savedReplies?: SavedReply[];
    /** What a saved reply's placeholders are filled with. */
    fill?: SavedReplyFill;
    manageSavedRepliesUrl?: string;
}) {
    const { t } = useTranslation();
    const [key, setKey] = useState(0);

    return (
        <Form
            key={key}
            {...form}
            options={{ preserveScroll: true }}
            onSuccess={() => setKey((current) => current + 1)}
            className="grid gap-3"
        >
            {({ errors, processing }) => (
                <>
                    <Label htmlFor="support-reply" className="sr-only">
                        {placeholder}
                    </Label>
                    {savedReplies ? (
                        <SavedReplyComposer
                            id="support-reply"
                            name="body"
                            placeholder={placeholder}
                            replies={savedReplies}
                            fill={fill}
                            manageUrl={manageSavedRepliesUrl}
                        />
                    ) : (
                        <Textarea
                            id="support-reply"
                            name="body"
                            rows={5}
                            maxLength={10000}
                            placeholder={placeholder}
                            className="min-h-32 resize-y"
                        />
                    )}
                    <InputError message={errors.body} />

                    {extra}

                    <div className="flex flex-wrap items-end justify-between gap-3 border-t pt-3">
                        <div className="grid min-w-0 flex-1 gap-1 sm:max-w-sm">
                            <Label
                                htmlFor="support-reply-files"
                                className="text-muted-foreground inline-flex items-center gap-1.5 text-xs"
                            >
                                <Paperclip className="size-3.5" aria-hidden />
                                {t('support.fields.attachments')}
                            </Label>
                            <Input
                                id="support-reply-files"
                                type="file"
                                name="attachments[]"
                                multiple
                                accept={limits.accept}
                                className="h-9 text-xs"
                            />
                            <InputError
                                message={
                                    errors.attachments ??
                                    errors['attachments.0']
                                }
                            />
                        </div>

                        <Button type="submit" disabled={processing}>
                            {processing ? <Spinner /> : <SendHorizontal />}
                            {submitLabel}
                        </Button>
                    </div>
                    <InputError message={errors.status} />
                </>
            )}
        </Form>
    );
}
