import { Form } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import InputError from '@/components/input-error';
import Textarea from '@/components/forms/textarea';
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
}: {
    form: {
        action: string;
        method: 'get' | 'post' | 'put' | 'patch' | 'delete';
    };
    limits: SupportLimits;
    placeholder: string;
    submitLabel: string;
    extra?: ReactNode;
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
                    <Textarea
                        id="support-reply"
                        name="body"
                        rows={4}
                        maxLength={10000}
                        placeholder={placeholder}
                    />
                    <InputError message={errors.body} />

                    <div className="grid gap-1">
                        <Label
                            htmlFor="support-reply-files"
                            className="text-xs"
                        >
                            {t('support.fields.attachments')}
                        </Label>
                        <Input
                            id="support-reply-files"
                            type="file"
                            name="attachments[]"
                            multiple
                            accept={limits.accept}
                        />
                        <InputError
                            message={
                                errors.attachments ?? errors['attachments.0']
                            }
                        />
                    </div>

                    {extra}
                    <InputError message={errors.status} />

                    <Button
                        type="submit"
                        disabled={processing}
                        className="w-fit"
                    >
                        {processing && <Spinner />}
                        {submitLabel}
                    </Button>
                </>
            )}
        </Form>
    );
}
