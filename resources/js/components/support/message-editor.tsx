import { Form } from '@inertiajs/react';
import { useEffect, useId, useRef, type KeyboardEvent } from 'react';
import InputError from '@/components/input-error';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** Where a message's new words are sent. */
export type MessageEditForm = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * An agent changing the words of a message they sent, in its place in the
 * conversation. As in the reply box, Ctrl/⌘ + Enter saves; Esc leaves it as it
 * was. What is typed stays while the conversation is asked for again.
 */
export default function MessageEditor({
    form,
    body,
    internal,
    onDone,
}: {
    form: MessageEditForm;
    body: string;
    /** A note only Banij staff see, drawn as one. */
    internal: boolean;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    const box = useRef<HTMLTextAreaElement>(null);

    // Once, on opening, with the cursor after the last word. Not whenever the box
    // is focused: coming back from another window would lose what was selected.
    useEffect(() => {
        const element = box.current;
        element?.focus();
        element?.setSelectionRange(element.value.length, element.value.length);
    }, []);

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            onDone();
        } else if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();
            event.currentTarget.form?.requestSubmit();
        }
    };

    return (
        <Form
            {...form}
            options={{ preserveScroll: true }}
            onSuccess={onDone}
            className="grid w-full gap-2"
            data-test="ticket-message-editor"
        >
            {({ errors, processing }) => (
                <>
                    <Label htmlFor={id} className="sr-only">
                        {t('support.edit_message')}
                    </Label>
                    <Textarea
                        ref={box}
                        id={id}
                        name="body"
                        defaultValue={body}
                        maxLength={10000}
                        onKeyDown={onKeyDown}
                        aria-invalid={errors.body ? true : undefined}
                        placeholder={t('placeholder.message')}
                        className={cn(
                            'bg-background field-sizing-content max-h-72 min-h-20',
                            internal && 'border-warning/50',
                        )}
                    />
                    <InputError message={errors.body} />
                    <div className="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            disabled={processing}
                            onClick={onDone}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button type="submit" size="sm" disabled={processing}>
                            {processing && <Spinner />}
                            {t('common.actions.save')}
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}
