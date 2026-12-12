import { Form } from '@inertiajs/react';
import { FileText, Paperclip, SendHorizontal, X } from 'lucide-react';
import {
    useEffect,
    useRef,
    useState,
    type ClipboardEvent,
    type DragEvent,
    type KeyboardEvent,
    type ReactNode,
} from 'react';
import InputError from '@/components/input-error';
import Textarea from '@/components/forms/textarea';
import SavedReplyComposer, {
    type SavedReply,
    type SavedReplyFill,
} from '@/components/support/saved-reply-composer';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { SupportLimits } from '@/types/support';

/**
 * The reply box under a conversation: text, files, and whatever extra
 * controls the page adds (an agent's "internal note" switch and "then" status).
 * The form resets after a successful send so a second message starts clean.
 *
 * As a support desk's box works: Ctrl/⌘ + Enter sends, and files can be
 * chosen, dropped on the box or pasted into it, each shown as a chip that can
 * be taken off again before sending.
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
    const [files, setFiles] = useState<File[]>([]);
    const [dragging, setDragging] = useState(false);
    const [tooMany, setTooMany] = useState(false);
    const input = useRef<HTMLInputElement>(null);

    // The chosen files travel in the form's own file input, so the form sends
    // them as it always has.
    useEffect(() => {
        if (input.current === null || typeof DataTransfer === 'undefined') {
            return;
        }
        const transfer = new DataTransfer();
        files.forEach((file) => transfer.items.add(file));
        input.current.files = transfer.files;
    }, [files]);

    const add = (incoming: File[]) => {
        if (incoming.length === 0) {
            return;
        }
        setFiles((current) => {
            const next = [...current, ...incoming];
            setTooMany(next.length > limits.max_files);

            return next.slice(0, limits.max_files);
        });
    };

    const remove = (index: number) => {
        setTooMany(false);
        setFiles((current) => current.filter((_, at) => at !== index));
    };

    const sendOnShortcut = (event: KeyboardEvent<HTMLDivElement>) => {
        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();
            event.currentTarget.closest('form')?.requestSubmit();
        }
    };

    const pasteFiles = (event: ClipboardEvent<HTMLDivElement>) => {
        const pasted = Array.from(event.clipboardData?.files ?? []);
        if (pasted.length > 0) {
            event.preventDefault();
            add(pasted);
        }
    };

    const dropFiles = (event: DragEvent<HTMLDivElement>) => {
        event.preventDefault();
        setDragging(false);
        add(Array.from(event.dataTransfer?.files ?? []));
    };

    return (
        <Form
            key={key}
            {...form}
            options={{ preserveScroll: true }}
            onSuccess={() => {
                setFiles([]);
                setTooMany(false);
                setKey((current) => current + 1);
            }}
            className="grid gap-3"
        >
            {({ errors, processing }) => (
                <div
                    className={cn(
                        'grid gap-3 rounded-lg transition-colors',
                        dragging && 'bg-brand-subtle ring-brand ring-2',
                    )}
                    onKeyDown={sendOnShortcut}
                    onPaste={pasteFiles}
                    onDragOver={(event) => {
                        event.preventDefault();
                        setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={dropFiles}
                    data-test="support-reply-box"
                >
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

                    {files.length > 0 && (
                        <ul
                            className="flex flex-wrap gap-2"
                            data-test="support-reply-files"
                        >
                            {files.map((file, index) => (
                                <li
                                    key={`${file.name}-${index}`}
                                    className="bg-muted flex max-w-64 items-center gap-2 rounded-lg border py-1 ps-2.5 pe-1 text-xs"
                                >
                                    <FileText
                                        aria-hidden="true"
                                        className="text-muted-foreground size-3.5 shrink-0"
                                    />
                                    <span className="min-w-0 truncate">
                                        {file.name}
                                    </span>
                                    <span className="text-muted-foreground shrink-0">
                                        {size(file.size)}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => remove(index)}
                                        aria-label={t('support.files.remove', {
                                            name: file.name,
                                        })}
                                        className="hover:bg-background grid size-6 shrink-0 place-items-center rounded-md"
                                    >
                                        <X
                                            aria-hidden="true"
                                            className="size-3.5"
                                        />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {tooMany && (
                        <InputError
                            message={t('support.files.too_many', {
                                count: String(limits.max_files),
                            })}
                        />
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-3">
                        <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-1">
                            <input
                                ref={input}
                                id="support-reply-files"
                                type="file"
                                name="attachments[]"
                                multiple
                                accept={limits.accept}
                                className="sr-only"
                                onChange={(event) => {
                                    add(Array.from(event.target.files ?? []));
                                }}
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                asChild
                            >
                                <label
                                    htmlFor="support-reply-files"
                                    className="cursor-pointer"
                                >
                                    <Paperclip aria-hidden="true" />
                                    {t('support.fields.attachments')}
                                </label>
                            </Button>
                            <span className="text-muted-foreground text-xs">
                                {t('support.files.hint')}
                            </span>
                            <InputError
                                message={
                                    errors.attachments ??
                                    errors['attachments.0']
                                }
                            />
                        </div>

                        <div className="flex items-center gap-2">
                            <kbd className="text-muted-foreground hidden text-xs sm:inline">
                                {t('support.files.send_hint')}
                            </kbd>
                            <Button type="submit" disabled={processing}>
                                {processing ? <Spinner /> : <SendHorizontal />}
                                {submitLabel}
                            </Button>
                        </div>
                    </div>
                    <InputError message={errors.status} />
                </div>
            )}
        </Form>
    );
}

/** A file's size, short: "820 KB", "2.4 MB". */
function size(bytes: number): string {
    return bytes < 1024 * 1024
        ? `${Math.max(1, Math.round(bytes / 1024))} KB`
        : `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}
