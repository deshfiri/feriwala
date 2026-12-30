import { useEffect, useRef, useState } from 'react';
import {
    Bold,
    Heading2,
    Heading3,
    Italic,
    Link,
    List,
    ListOrdered,
    Pilcrow,
    Quote,
    RemoveFormatting,
    Underline,
    Unlink,
    type LucideIcon,
} from '@/components/icons';
import { useTranslation } from '@/hooks/use-translation';
import { cleanRichText, textToRichText } from '@/lib/rich-text';
import { cn } from '@/lib/utils';

/**
 * How the text looks, in the editor and where it is shown again: each
 * paragraph, heading, list and quote with its own space around it.
 */
export const RICH_TEXT = [
    'max-w-none text-sm leading-relaxed',
    '[&_p]:my-2.5 [&_div]:my-2.5',
    '[&_h2]:mt-5 [&_h2]:mb-2 [&_h2]:text-lg [&_h2]:font-semibold',
    '[&_h3]:mt-4 [&_h3]:mb-1.5 [&_h3]:text-base [&_h3]:font-semibold',
    '[&_h4]:mt-3 [&_h4]:mb-1 [&_h4]:font-semibold',
    '[&_b]:font-bold [&_strong]:font-bold [&_em]:italic [&_i]:italic [&_u]:underline',
    '[&_ul]:my-2.5 [&_ul]:list-disc [&_ul]:pl-6 [&_ol]:my-2.5 [&_ol]:list-decimal [&_ol]:pl-6 [&_li]:my-1',
    '[&_blockquote]:my-3 [&_blockquote]:border-l-4 [&_blockquote]:border-primary/40 [&_blockquote]:bg-muted/50 [&_blockquote]:py-2 [&_blockquote]:pl-3 [&_blockquote]:pr-2',
    '[&_hr]:my-5 [&_hr]:border-border',
    '[&_a]:text-primary [&_a]:underline',
    // Kept only in a product description (SafeHtml::cleanFormatted).
    '[&_s]:line-through [&_del]:line-through [&_sub]:align-sub [&_sub]:text-[0.75em] [&_sup]:align-super [&_sup]:text-[0.75em]',
    '[&_table]:my-3 [&_table]:block [&_table]:max-w-full [&_table]:w-max [&_table]:overflow-x-auto [&_table]:border-collapse',
    '[&_th]:border [&_th]:border-border [&_th]:bg-muted [&_th]:px-2.5 [&_th]:py-1.5 [&_th]:text-left [&_th]:font-semibold [&_th]:align-top',
    '[&_td]:border [&_td]:border-border [&_td]:px-2.5 [&_td]:py-1.5 [&_td]:align-top',
    '[&_td_p]:my-0 [&_th_p]:my-0 [&_li_p]:my-0',
    '[&>:first-child]:mt-0 [&>:last-child]:mb-0',
].join(' ');

type Props = {
    id: string;
    /** The form field the HTML is sent as. */
    name: string;
    defaultValue?: string | null;
    lang?: string;
    invalid?: boolean;
    'aria-labelledby'?: string;
    maxLength?: number;
    /** Said while it is empty: what to write. */
    placeholder?: string;
    /** Told the tidied HTML whenever it changes, for a form that is not a plain HTML form. */
    onChange?: (html: string) => void;
};

type Action = {
    key: string;
    icon: LucideIcon;
    run: () => void;
};

/**
 * Rich text for staff-written pages (policies): headings, bold, italic,
 * underline, lists, quotes and links, on the browser's own editing — no
 * package. Enter starts a new paragraph. Pasting from Word, Google Docs or a
 * web page keeps paragraphs, headings, lists, bold, italic and underline, and
 * drops everything else (fonts, colours, pictures). What it sends is tidied
 * HTML ({@see cleanRichText}) that the server cleans again ({@see SafeHtml}
 * on the PHP side) before anything is kept, so this is a convenience, never
 * the safety.
 */
export default function RichTextEditor({
    id,
    name,
    defaultValue,
    lang,
    invalid,
    maxLength,
    placeholder,
    'aria-labelledby': labelledBy,
    onChange,
}: Props) {
    const { t } = useTranslation();
    const editor = useRef<HTMLDivElement>(null);
    const [html, setHtml] = useState(defaultValue ?? '');
    const [blank, setBlank] = useState((defaultValue ?? '') === '');

    useEffect(() => {
        // Enter makes a paragraph, not the `div` Chrome makes by default.
        // (Not every place it runs can edit text: a test page, say.)
        if (typeof document.execCommand === 'function') {
            document.execCommand('defaultParagraphSeparator', false, 'p');
        }

        if (editor.current && editor.current.innerHTML === '') {
            editor.current.innerHTML = defaultValue ?? '';
        }
        // Only the first value: after that the editor owns its content.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // What is sent: the editor's HTML, tidied (lines as paragraphs, bold kept).
    const sync = () => {
        const next = cleanRichText(editor.current?.innerHTML ?? '');
        setHtml(next);
        // A list or a heading just begun has no words yet, but takes the hint's room.
        setBlank(
            next === '' &&
                !editor.current?.querySelector('ul, ol, blockquote, h2, h3'),
        );
        onChange?.(next);
    };

    const command = (name: string, value?: string) => {
        editor.current?.focus();
        document.execCommand(name, false, value);
        sync();
    };

    const actions: Action[] = [
        { key: 'bold', icon: Bold, run: () => command('bold') },
        { key: 'italic', icon: Italic, run: () => command('italic') },
        { key: 'underline', icon: Underline, run: () => command('underline') },
        {
            key: 'heading2',
            icon: Heading2,
            run: () => command('formatBlock', 'h2'),
        },
        {
            key: 'heading3',
            icon: Heading3,
            run: () => command('formatBlock', 'h3'),
        },
        {
            key: 'paragraph',
            icon: Pilcrow,
            run: () => command('formatBlock', 'p'),
        },
        {
            key: 'bullets',
            icon: List,
            run: () => command('insertUnorderedList'),
        },
        {
            key: 'numbers',
            icon: ListOrdered,
            run: () => command('insertOrderedList'),
        },
        {
            key: 'quote',
            icon: Quote,
            run: () => command('formatBlock', 'blockquote'),
        },
        {
            key: 'link',
            icon: Link,
            run: () => {
                const url = window.prompt(t('editor.link_prompt'), 'https://');

                if (
                    url &&
                    /^(https?:\/\/|mailto:|tel:|\/(?!\/))/i.test(url.trim())
                ) {
                    command('createLink', url.trim());
                }
            },
        },
        { key: 'unlink', icon: Unlink, run: () => command('unlink') },
        {
            key: 'clear',
            icon: RemoveFormatting,
            run: () => command('removeFormat'),
        },
    ];

    return (
        <div
            className={cn(
                'border-input focus-within:ring-ring/50 focus-within:border-ring rounded-md border shadow-xs focus-within:ring-[3px]',
                invalid && 'border-destructive',
            )}
        >
            <div
                role="toolbar"
                aria-label={t('editor.toolbar')}
                aria-controls={id}
                className="border-input bg-muted/40 flex flex-wrap gap-0.5 border-b p-1"
            >
                {actions.map(({ key, icon: Icon, run }) => (
                    <button
                        key={key}
                        type="button"
                        title={t(`editor.${key}`)}
                        aria-label={t(`editor.${key}`)}
                        // Keeps the selection in the editor while the button is pressed.
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={run}
                        className="text-muted-foreground hover:bg-background hover:text-foreground rounded p-1.5"
                    >
                        <Icon className="size-4" aria-hidden="true" />
                    </button>
                ))}
            </div>
            <div className="relative">
                {blank && placeholder && (
                    <p
                        aria-hidden="true"
                        className="text-muted-foreground pointer-events-none absolute inset-x-3 top-2 text-sm leading-relaxed"
                    >
                        {placeholder}
                    </p>
                )}
                <div
                    ref={editor}
                    id={id}
                    role="textbox"
                    aria-multiline="true"
                    aria-labelledby={labelledBy}
                    aria-placeholder={placeholder}
                    aria-invalid={invalid || undefined}
                    lang={lang}
                    contentEditable
                    suppressContentEditableWarning
                    onInput={sync}
                    onBlur={sync}
                    onPaste={(event) => {
                        event.preventDefault();
                        const copied = event.clipboardData.getData('text/html');
                        const html =
                            (copied ? cleanRichText(copied) : '') ||
                            textToRichText(
                                event.clipboardData.getData('text/plain'),
                            );

                        if (html !== '') {
                            document.execCommand('insertHTML', false, html);
                        }

                        sync();
                    }}
                    className={cn(RICH_TEXT, 'min-h-40 px-3 py-2 outline-none')}
                />
            </div>
            <input
                type="hidden"
                name={name}
                value={html}
                maxLength={maxLength}
            />
        </div>
    );
}
