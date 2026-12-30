import { Form } from '@inertiajs/react';
import {
    useEffect,
    useRef,
    useState,
    type ClipboardEvent,
    type DragEvent,
    type KeyboardEvent,
    type ReactNode,
} from 'react';
import {
    FileText,
    MessageSquareQuote,
    Paperclip,
    SendHorizontal,
    X,
} from '@/components/icons';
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
 * The text of a reply, sized to what is written: two lines to start, growing
 * with the message up to a limit, then scrolling inside itself. Browsers that
 * size a field to its content do it in CSS (`field-sizing`); the others here.
 */
const FIELD =
    'field-sizing-content min-h-11 max-h-40 resize-none border-0 bg-transparent px-2 py-1.5 shadow-none focus-visible:ring-0 sm:max-h-60 dark:bg-transparent';

function grow(element: HTMLTextAreaElement) {
    if (
        typeof CSS !== 'undefined' &&
        CSS.supports?.('field-sizing', 'content')
    ) {
        return;
    }

    element.style.height = 'auto';
    element.style.height = `${element.scrollHeight}px`;
}

/**
 * The reply box at the foot of a ticket: one box holding the text, the files
 * and a single row of tools, so it takes little room under the conversation
 * and never pushes the newest message away. Whatever the page adds goes in
 * that row: an agent's "then" status ({@see extra}), and above the text the
 * reply-or-note switch ({@see header}). The form resets after a successful
 * send so a second message starts clean.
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
    header,
    extra,
    internal = false,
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
    /** Above the text: an agent's reply-or-note switch. */
    header?: ReactNode;
    /** In the tools row: an agent's "then" status, and hidden fields. */
    extra?: ReactNode;
    /** Shown as a note only Banij staff see. */
    internal?: boolean;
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
    const saved = useRef<{ openList: () => void }>(null);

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
            className="grid gap-1.5"
        >
            {({ errors, processing }) => (
                <>
                    <div
                        className={cn(
                            'bg-background grid gap-1.5 rounded-xl border p-1.5 shadow-xs transition-[border-color,box-shadow,background-color]',
                            'focus-within:border-ring focus-within:ring-ring/30 focus-within:ring-[3px]',
                            internal &&
                                'border-warning/50 bg-warning-subtle/40 focus-within:border-warning focus-within:ring-warning/25',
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
                        {header}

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
                                compact
                                controls={saved}
                                textareaClassName={FIELD}
                                onInput={grow}
                            />
                        ) : (
                            <Textarea
                                id="support-reply"
                                name="body"
                                rows={2}
                                maxLength={10000}
                                placeholder={placeholder}
                                className={FIELD}
                                onInput={(event) => grow(event.currentTarget)}
                            />
                        )}

                        {files.length > 0 && (
                            <ul
                                className="flex flex-wrap gap-1.5 px-1"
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
                                            aria-label={t(
                                                'support.files.remove',
                                                { name: file.name },
                                            )}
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

                        <div className="flex flex-wrap items-center gap-1">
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
                                variant="ghost"
                                size="sm"
                                className="text-muted-foreground"
                                asChild
                            >
                                <label
                                    htmlFor="support-reply-files"
                                    className="cursor-pointer"
                                    title={t('support.files.hint')}
                                >
                                    <Paperclip aria-hidden="true" />
                                    <span className="max-sm:sr-only">
                                        {t('support.files.attach')}
                                    </span>
                                </label>
                            </Button>
                            {savedReplies && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="text-muted-foreground"
                                    title={t(
                                        'support.saved_replies.slash_hint',
                                    )}
                                    onClick={() => saved.current?.openList()}
                                    data-test="support-saved-replies"
                                >
                                    <MessageSquareQuote aria-hidden="true" />
                                    <span className="max-sm:sr-only">
                                        {t('support.saved_replies.insert')}
                                    </span>
                                </Button>
                            )}
                            {extra}

                            <div className="ms-auto flex items-center gap-2">
                                <kbd className="text-muted-foreground hidden font-sans text-xs 2xl:inline">
                                    {t('support.files.send_hint')}
                                </kbd>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                    data-test="support-send"
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : (
                                        <SendHorizontal />
                                    )}
                                    {submitLabel}
                                </Button>
                            </div>
                        </div>
                    </div>

                    <InputError message={errors.body} />
                    {tooMany && (
                        <InputError
                            message={t('support.files.too_many', {
                                count: String(limits.max_files),
                            })}
                        />
                    )}
                    <InputError
                        message={errors.attachments ?? errors['attachments.0']}
                    />
                    <InputError message={errors.status} />
                </>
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
