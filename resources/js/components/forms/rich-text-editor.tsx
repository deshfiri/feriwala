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
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** How the text looks, in the editor and where it is shown again. */
export const RICH_TEXT =
    'prose prose-sm dark:prose-invert max-w-none text-sm [&_a]:underline [&_blockquote]:border-l-2 [&_blockquote]:pl-3 [&_h2]:text-base [&_h2]:font-semibold [&_h3]:font-semibold [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5';

type Props = {
    id: string;
    /** The form field the HTML is sent as. */
    name: string;
    defaultValue?: string | null;
    lang?: string;
    invalid?: boolean;
    'aria-labelledby'?: string;
    maxLength?: number;
};

type Action = {
    key: string;
    icon: LucideIcon;
    run: () => void;
};

/**
 * Rich text for staff-written pages (policies): headings, bold, italic,
 * underline, lists, quotes and links, on the browser's own editing — no
 * package. What it sends is HTML the server cleans again ({@see SafeHtml} on
 * the PHP side) before anything is kept, so this is a convenience, never the
 * safety. Pasting takes the words only, so formatting copied from a word
 * processor or a web page never comes along.
 */
export default function RichTextEditor({
    id,
    name,
    defaultValue,
    lang,
    invalid,
    maxLength,
    'aria-labelledby': labelledBy,
}: Props) {
    const { t } = useTranslation();
    const editor = useRef<HTMLDivElement>(null);
    const [html, setHtml] = useState(defaultValue ?? '');

    useEffect(() => {
        if (editor.current && editor.current.innerHTML === '') {
            editor.current.innerHTML = defaultValue ?? '';
        }
        // Only the first value: after that the editor owns its content.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const sync = () => setHtml(editor.current?.innerHTML ?? '');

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
            <div
                ref={editor}
                id={id}
                role="textbox"
                aria-multiline="true"
                aria-labelledby={labelledBy}
                aria-invalid={invalid || undefined}
                lang={lang}
                contentEditable
                suppressContentEditableWarning
                onInput={sync}
                onBlur={sync}
                onPaste={(event) => {
                    event.preventDefault();
                    const text = event.clipboardData.getData('text/plain');
                    document.execCommand('insertText', false, text);
                    sync();
                }}
                className={cn(RICH_TEXT, 'min-h-40 px-3 py-2 outline-none')}
            />
            <input
                type="hidden"
                name={name}
                value={html}
                maxLength={maxLength}
            />
        </div>
    );
}
