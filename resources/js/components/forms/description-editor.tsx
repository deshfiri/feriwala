import { TableKit } from '@tiptap/extension-table';
import TextAlign from '@tiptap/extension-text-align';
import {
    EditorContent,
    useEditor,
    useEditorState,
    type Editor,
} from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { useState, type FormEvent, type ReactNode } from 'react';
import {
    AlignCenter,
    AlignJustify,
    AlignLeft,
    AlignRight,
    Bold,
    Heading2,
    Heading3,
    Heading4,
    Italic,
    Link as LinkIcon,
    List,
    ListOrdered,
    Minus,
    Pilcrow,
    Quote,
    Redo2,
    RemoveFormatting,
    Strikethrough,
    Table as TableIcon,
    Underline as UnderlineIcon,
    Undo2,
    Unlink,
} from '@/components/icons';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { RICH_TEXT } from '@/components/forms/rich-text-editor';
import { Toggle } from '@/components/ui/toggle';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import editorToolbarShape from '@/skeletons/editor-toolbar.json';

/** Link schemes the server keeps; anything else is refused here first. */
const LINK_SCHEMES = /^(https?:\/\/|mailto:|tel:)/i;

/**
 * Make what somebody typed into a link the server will keep: a bare
 * `example.com` becomes `https://example.com`, and a `javascript:` (or any
 * other scheme) is refused rather than silently stored.
 */
export function normaliseLink(value: string): string | null {
    const href = value.trim();

    if (href === '') {
        return null;
    }

    if (LINK_SCHEMES.test(href)) {
        return href;
    }

    return /^[a-z][a-z0-9+.-]*:/i.test(href) ? null : `https://${href}`;
}

/** The editor's HTML, or an empty string when there is nothing in it. */
function contentOf(editor: Editor): string {
    return editor.isEmpty ? '' : editor.getHTML();
}

/** Nothing in it, and no list, heading or table begun: room for the hint. */
function isBlank(editor: Editor): boolean {
    return (
        editor.isEmpty &&
        editor.state.doc.childCount === 1 &&
        editor.state.doc.firstChild?.type.name === 'paragraph'
    );
}

/**
 * The product description editor: headings, emphasis, lists, quotes, links,
 * tables, dividers and alignment, written the way customers will read it.
 *
 * Fuller than the policy editor ({@link ./rich-text-editor}), which keeps to
 * paragraphs, headings, emphasis, lists, quotes and links: a description needs
 * tables and alignment, and TipTap edits those reliably where the browser's own
 * editing does not.
 *
 * Submits its HTML through a hidden input named `name`, so it sits inside an
 * Inertia `<Form>` like any other field. The server cleans what arrives with
 * `SafeHtml::cleanFormatted()` — the same elements this toolbar offers — so
 * pasted styling never survives.
 */
export default function DescriptionEditor({
    name,
    defaultValue,
    id,
    label,
    placeholder,
    invalid = false,
    describedBy,
    onChange,
}: {
    name: string;
    defaultValue?: string | null;
    id?: string;
    /** The field's name, read out for the editing area (a label cannot point at it). */
    label?: string;
    placeholder?: string;
    invalid?: boolean;
    describedBy?: string;
    /** Told the HTML whenever it changes, for a form that is not a plain HTML form. */
    onChange?: (html: string) => void;
}) {
    const [html, setHtml] = useState(defaultValue ?? '');
    const [blank, setBlank] = useState((defaultValue ?? '') === '');

    const editor = useEditor({
        // Rendered after mount, so a server-rendered page never disagrees.
        immediatelyRender: false,
        extensions: [
            StarterKit.configure({
                heading: { levels: [2, 3, 4] },
                code: false,
                codeBlock: false,
                link: {
                    openOnClick: false,
                    autolink: true,
                    defaultProtocol: 'https',
                    protocols: ['mailto', 'tel'],
                },
            }),
            TextAlign.configure({ types: ['heading', 'paragraph'] }),
            TableKit.configure({ table: { resizable: false } }),
        ],
        content: defaultValue ?? '',
        editorProps: {
            attributes: {
                class: cn(
                    RICH_TEXT,
                    '[&_.selectedCell]:bg-accent min-h-48 px-3 py-2.5 focus:outline-none',
                ),
                role: 'textbox',
                'aria-multiline': 'true',
                ...(id ? { id } : {}),
                ...(label ? { 'aria-label': label } : {}),
                ...(describedBy ? { 'aria-describedby': describedBy } : {}),
                ...(placeholder ? { 'aria-placeholder': placeholder } : {}),
                ...(invalid ? { 'aria-invalid': 'true' } : {}),
            },
        },
        onUpdate: ({ editor: current }) => {
            setHtml(contentOf(current));
            setBlank(isBlank(current));
            onChange?.(contentOf(current));
        },
    });

    return (
        <div
            className={cn(
                'border-input bg-background focus-within:border-ring focus-within:ring-ring/50 overflow-hidden rounded-lg border shadow-xs transition-[color,box-shadow] focus-within:ring-[3px]',
                invalid && 'border-destructive',
            )}
            data-test="rich-text-editor"
        >
            <FetchedSection
                name="editor-toolbar"
                shape={editorToolbarShape as Shape}
                content={editor}
            >
                {editor && <Toolbar editor={editor} />}
            </FetchedSection>
            <div className="relative">
                {blank && placeholder && (
                    <p
                        aria-hidden="true"
                        className="text-muted-foreground pointer-events-none absolute inset-x-3 top-2.5 text-sm leading-relaxed"
                    >
                        {placeholder}
                    </p>
                )}
                <EditorContent editor={editor} />
                {editor === null && (
                    <div className="min-h-48 px-3 py-2.5 text-sm" />
                )}
            </div>
            <input type="hidden" name={name} value={html} />
        </div>
    );
}

function Toolbar({ editor }: { editor: Editor }) {
    const { t } = useTranslation();
    const [linkOpen, setLinkOpen] = useState(false);

    const state = useEditorState({
        editor,
        selector: ({ editor: current }) => ({
            paragraph: current.isActive('paragraph'),
            h2: current.isActive('heading', { level: 2 }),
            h3: current.isActive('heading', { level: 3 }),
            h4: current.isActive('heading', { level: 4 }),
            bold: current.isActive('bold'),
            italic: current.isActive('italic'),
            underline: current.isActive('underline'),
            strike: current.isActive('strike'),
            bulletList: current.isActive('bulletList'),
            orderedList: current.isActive('orderedList'),
            blockquote: current.isActive('blockquote'),
            link: current.isActive('link'),
            table: current.isActive('table'),
            left: current.isActive({ textAlign: 'left' }),
            center: current.isActive({ textAlign: 'center' }),
            right: current.isActive({ textAlign: 'right' }),
            justify: current.isActive({ textAlign: 'justify' }),
            canUndo: current.can().undo(),
            canRedo: current.can().redo(),
        }),
    });

    const chain = () => editor.chain().focus();

    return (
        <div
            role="toolbar"
            aria-label={t('editor.toolbar')}
            className="bg-muted/40 flex flex-wrap items-center gap-0.5 border-b p-1"
        >
            <Group>
                <Tool
                    label={t('editor.paragraph')}
                    pressed={state.paragraph}
                    onPress={() => chain().setParagraph().run()}
                >
                    <Pilcrow />
                </Tool>
                <Tool
                    label={t('editor.heading', { level: 2 })}
                    pressed={state.h2}
                    onPress={() => chain().toggleHeading({ level: 2 }).run()}
                >
                    <Heading2 />
                </Tool>
                <Tool
                    label={t('editor.heading', { level: 3 })}
                    pressed={state.h3}
                    onPress={() => chain().toggleHeading({ level: 3 }).run()}
                >
                    <Heading3 />
                </Tool>
                <Tool
                    label={t('editor.heading', { level: 4 })}
                    pressed={state.h4}
                    onPress={() => chain().toggleHeading({ level: 4 }).run()}
                >
                    <Heading4 />
                </Tool>
            </Group>

            <Group>
                <Tool
                    label={t('editor.bold')}
                    pressed={state.bold}
                    onPress={() => chain().toggleBold().run()}
                >
                    <Bold />
                </Tool>
                <Tool
                    label={t('editor.italic')}
                    pressed={state.italic}
                    onPress={() => chain().toggleItalic().run()}
                >
                    <Italic />
                </Tool>
                <Tool
                    label={t('editor.underline')}
                    pressed={state.underline}
                    onPress={() => chain().toggleUnderline().run()}
                >
                    <UnderlineIcon />
                </Tool>
                <Tool
                    label={t('editor.strike')}
                    pressed={state.strike}
                    onPress={() => chain().toggleStrike().run()}
                >
                    <Strikethrough />
                </Tool>
            </Group>

            <Group>
                <Tool
                    label={t('editor.bullet_list')}
                    pressed={state.bulletList}
                    onPress={() => chain().toggleBulletList().run()}
                >
                    <List />
                </Tool>
                <Tool
                    label={t('editor.ordered_list')}
                    pressed={state.orderedList}
                    onPress={() => chain().toggleOrderedList().run()}
                >
                    <ListOrdered />
                </Tool>
                <Tool
                    label={t('editor.quote')}
                    pressed={state.blockquote}
                    onPress={() => chain().toggleBlockquote().run()}
                >
                    <Quote />
                </Tool>
                <Tool
                    label={t('editor.divider')}
                    onPress={() => chain().setHorizontalRule().run()}
                >
                    <Minus />
                </Tool>
            </Group>

            <Group>
                <Tool
                    label={t('editor.align_left')}
                    pressed={state.left}
                    onPress={() => chain().setTextAlign('left').run()}
                >
                    <AlignLeft />
                </Tool>
                <Tool
                    label={t('editor.align_center')}
                    pressed={state.center}
                    onPress={() => chain().setTextAlign('center').run()}
                >
                    <AlignCenter />
                </Tool>
                <Tool
                    label={t('editor.align_right')}
                    pressed={state.right}
                    onPress={() => chain().setTextAlign('right').run()}
                >
                    <AlignRight />
                </Tool>
                <Tool
                    label={t('editor.align_justify')}
                    pressed={state.justify}
                    onPress={() => chain().setTextAlign('justify').run()}
                >
                    <AlignJustify />
                </Tool>
            </Group>

            <Group>
                <Tool
                    label={t('editor.link')}
                    pressed={state.link}
                    onPress={() => setLinkOpen(true)}
                >
                    <LinkIcon />
                </Tool>
                {state.link && (
                    <Tool
                        label={t('editor.unlink')}
                        onPress={() =>
                            chain().extendMarkRange('link').unsetLink().run()
                        }
                    >
                        <Unlink />
                    </Tool>
                )}
                <TableMenu editor={editor} inTable={state.table} />
            </Group>

            <Group last>
                <Tool
                    label={t('editor.clear_formatting')}
                    onPress={() => chain().unsetAllMarks().clearNodes().run()}
                >
                    <RemoveFormatting />
                </Tool>
                <Tool
                    label={t('editor.undo')}
                    disabled={!state.canUndo}
                    onPress={() => chain().undo().run()}
                >
                    <Undo2 />
                </Tool>
                <Tool
                    label={t('editor.redo')}
                    disabled={!state.canRedo}
                    onPress={() => chain().redo().run()}
                >
                    <Redo2 />
                </Tool>
            </Group>

            <LinkDialog
                editor={editor}
                open={linkOpen}
                onOpenChange={setLinkOpen}
            />
        </div>
    );
}

function Group({
    children,
    last = false,
}: {
    children: ReactNode;
    last?: boolean;
}) {
    return (
        <div
            className={cn(
                'flex items-center gap-0.5',
                !last && 'border-border mr-0.5 border-r pr-0.5',
            )}
        >
            {children}
        </div>
    );
}

function Tool({
    label,
    pressed,
    disabled = false,
    onPress,
    children,
}: {
    label: string;
    pressed?: boolean;
    disabled?: boolean;
    onPress: () => void;
    children: ReactNode;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Toggle
                    type="button"
                    size="sm"
                    aria-label={label}
                    pressed={pressed ?? false}
                    disabled={disabled}
                    onPressedChange={onPress}
                    className="size-8 p-0 [&_svg]:size-4"
                >
                    {children}
                </Toggle>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

function TableMenu({ editor, inTable }: { editor: Editor; inTable: boolean }) {
    const { t } = useTranslation();
    const chain = () => editor.chain().focus();

    return (
        <DropdownMenu>
            <Tooltip>
                <TooltipTrigger asChild>
                    <DropdownMenuTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            aria-label={t('editor.table')}
                            className={cn(
                                'size-8 p-0 [&_svg]:size-4',
                                inTable && 'bg-accent text-accent-foreground',
                            )}
                        >
                            <TableIcon />
                        </Button>
                    </DropdownMenuTrigger>
                </TooltipTrigger>
                <TooltipContent>{t('editor.table')}</TooltipContent>
            </Tooltip>
            <DropdownMenuContent align="start">
                {!inTable ? (
                    <DropdownMenuItem
                        onSelect={() =>
                            chain()
                                .insertTable({
                                    rows: 3,
                                    cols: 3,
                                    withHeaderRow: true,
                                })
                                .run()
                        }
                    >
                        {t('editor.table_insert')}
                    </DropdownMenuItem>
                ) : (
                    <>
                        <DropdownMenuItem
                            onSelect={() => chain().addRowAfter().run()}
                        >
                            {t('editor.table_add_row')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => chain().addColumnAfter().run()}
                        >
                            {t('editor.table_add_column')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => chain().toggleHeaderRow().run()}
                        >
                            {t('editor.table_header_row')}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            onSelect={() => chain().deleteRow().run()}
                        >
                            {t('editor.table_delete_row')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            onSelect={() => chain().deleteColumn().run()}
                        >
                            {t('editor.table_delete_column')}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() => chain().deleteTable().run()}
                        >
                            {t('editor.table_delete')}
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function LinkDialog({
    editor,
    open,
    onOpenChange,
}: {
    editor: Editor;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();
    const [value, setValue] = useState('');
    const [error, setError] = useState<string | null>(null);

    const opened = (next: boolean) => {
        if (next) {
            setValue(
                (editor.getAttributes('link').href as string | undefined) ?? '',
            );
            setError(null);
        }

        onOpenChange(next);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        event.stopPropagation();

        if (value.trim() === '') {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
            onOpenChange(false);

            return;
        }

        const href = normaliseLink(value);

        if (href === null) {
            setError(t('editor.link_invalid'));

            return;
        }

        editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
        onOpenChange(false);
    };

    return (
        <Dialog open={open} onOpenChange={opened}>
            <DialogContent className="sm:max-w-md">
                {/* A form of its own, never nested in the product form. */}
                <form onSubmit={save} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>{t('editor.link')}</DialogTitle>
                        <DialogDescription>
                            {t('editor.link_help')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5">
                        <Label htmlFor="rich-text-link">
                            {t('editor.link_address')}
                        </Label>
                        <Input
                            id="rich-text-link"
                            value={value}
                            onChange={(event) => setValue(event.target.value)}
                            placeholder="https://"
                            inputMode="url"
                            autoFocus
                            aria-invalid={error !== null}
                        />
                        {error && (
                            <p className="text-danger text-sm">{error}</p>
                        )}
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button type="submit">{t('editor.link_save')}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
