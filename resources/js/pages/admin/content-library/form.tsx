import { Head, Link, router } from '@inertiajs/react';
import {
    CheckCircle2,
    ChevronDown,
    Eye,
    PenLine,
    Send,
    Plus,
    RefreshCw,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import BlockEditor from '@/components/content-library/block-editor';
import BlockView from '@/components/content-library/block-view';
import ProductPickerSheet from '@/components/content-library/product-picker-sheet';
import FormField from '@/components/forms/form-field';
import Textarea from '@/components/forms/textarea';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import {
    isFilled,
    typeOf,
    useContentUploads,
    type Entry,
} from '@/hooks/use-content-uploads';
import { useTranslation } from '@/hooks/use-translation';
import { formatBytes, libraryChanged, namesFor } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { ProductPhoto } from '@/pages/catalog/products';
import {
    create,
    index,
    products as findProducts,
} from '@/routes/admin/content-library';
import { show } from '@/routes/admin/content-library/products';
import { store, update } from '@/routes/admin/content-library/releases';
import type {
    ContentAbilities,
    ContentKind,
    ContentTypes,
    PresentedBlock,
    UploadLimits,
    UploadProduct,
} from '@/types/content-library';

type SavedItem = {
    id: string;
    kind: ContentKind;
    type: string;
    file_id: string | null;
    thumbnail_id: string | null;
    thumbnail: string | null;
    url: string | null;
    mime: string | null;
    size: number | null;
    original_name: string | null;
    body: string | null;
    label: string | null;
    description: string | null;
    alt: string | null;
};

type Props = {
    /** A draft or a scheduled release, to go on with. */
    release: {
        id: string;
        status: 'draft' | 'scheduled';
        scheduled_at: string | null;
        notes: string | null;
        internal_notes: string | null;
        notify_partners: boolean;
        items: SavedItem[];
    } | null;
    /** Chosen already: a draft's own, or the one the form was opened from. */
    products: UploadProduct[];
    /** What was just published or scheduled here. */
    done: {
        status: string;
        items: number;
        scheduled_at: string | null;
        products: { id: string; name: string }[];
    } | null;
    types: ContentTypes;
    limits: UploadLimits;
    timezone: string;
    can: ContentAbilities;
};

const toEntry = (item: SavedItem): Entry => ({
    key: item.id,
    id: item.id,
    // A video that is a link goes back in the block it came from.
    kind:
        item.kind === 'link' && item.type !== 'external_link'
            ? 'video'
            : item.kind,
    linked: item.kind === 'link' && item.type !== 'external_link',
    type: item.type,
    name: item.original_name ?? '',
    mime: item.mime ?? '',
    size: item.size ?? 0,
    file_id: item.file_id ?? undefined,
    thumbnail_id: item.thumbnail_id,
    source: item.file_id === null ? undefined : (item.url ?? undefined),
    picture: item.thumbnail ?? undefined,
    body: item.body ?? undefined,
    link: item.file_id === null ? (item.url ?? undefined) : undefined,
    label: item.label ?? undefined,
    description: item.description ?? undefined,
    alt: item.alt ?? undefined,
    state: 'ready',
    sent: 0,
});

/** Only what a block of its kind holds, whatever was in it before. */
function toPayload(entry: Entry) {
    const about = {
        id: entry.id,
        type: typeOf(entry),
        label: entry.label,
        description: entry.description,
    };

    if (entry.kind === 'text') {
        return { id: about.id, type: about.type, body: entry.body };
    }

    return entry.kind === 'link' || entry.linked
        ? { ...about, url: entry.link?.trim() }
        : {
              ...about,
              file_id: entry.file_id,
              thumbnail_id: entry.thumbnail_id,
              original_name: entry.name || undefined,
              alt: entry.alt,
          };
}

/** The blocks as a Partner would see them, for the Preview tab. */
function toPreview(entries: Entry[]): PresentedBlock[] {
    return entries.filter(isFilled).flatMap((entry): PresentedBlock[] => {
        const caption =
            [entry.label, entry.description].filter(Boolean).join('\n') || null;

        if (entry.kind === 'text') {
            return [{ type: 'text', text: entry.body ?? '' }];
        }

        if (entry.kind === 'link' || entry.linked) {
            return [
                {
                    type: 'link',
                    url: entry.link ?? '',
                    label: entry.label || (entry.link ?? ''),
                    description: entry.description || null,
                },
            ];
        }

        return entry.source === undefined
            ? []
            : entry.kind === 'video'
              ? [
                    {
                        type: 'video',
                        url: entry.source,
                        mime_type: entry.mime,
                        caption,
                    },
                ]
              : [
                    {
                        type: 'image',
                        url: entry.source,
                        alt: entry.alt || entry.label || null,
                        caption,
                    },
                ];
    });
}

/** An instant as Banij's own clock shows it, for a date and time field. */
function clockAt(instant: string, timeZone: string): string {
    return new Date(instant)
        .toLocaleString('sv-SE', {
            timeZone,
            dateStyle: 'short',
            timeStyle: 'short',
        })
        .replace(' ', 'T');
}

/**
 * Content for one product, put together on one page (D92): choose the product,
 * drop the files, publish. Banij names and numbers everything itself.
 */
export default function ContentLibraryForm(props: Props) {
    const { t } = useTranslation();
    const { release, done } = props;

    return (
        <>
            <Head
                title={t(
                    release === null
                        ? 'content_library.form.title'
                        : 'content_library.form.edit_title',
                )}
            />
            <PageContainer width="narrow">
                <PageHeader
                    title={t(
                        release === null
                            ? 'content_library.form.title'
                            : 'content_library.form.edit_title',
                    )}
                    back={{
                        href: index(),
                        label: t('content_library.form.back'),
                    }}
                />
                {done !== null ? (
                    <Done done={done} timezone={props.timezone} />
                ) : (
                    <Editor {...props} />
                )}
            </PageContainer>
        </>
    );
}

function Done({
    done,
    timezone,
}: {
    done: NonNullable<Props['done']>;
    timezone: string;
}) {
    const { t, locale } = useTranslation();

    // The library has more than it had when its list was last looked at.
    useEffect(libraryChanged, []);

    return (
        <SectionCard>
            <div
                role="status"
                className="flex flex-col items-center gap-4 py-8 text-center"
            >
                <CheckCircle2
                    className="text-success size-10"
                    aria-hidden="true"
                />
                <p className="font-medium">
                    {done.scheduled_at === null
                        ? t('content_library.form.done_published', {
                              count: done.items,
                          })
                        : t('content_library.form.done_scheduled', {
                              count: done.items,
                              when: new Date(done.scheduled_at).toLocaleString(
                                  locale,
                                  {
                                      timeZone: timezone,
                                      dateStyle: 'medium',
                                      timeStyle: 'short',
                                  },
                              ),
                          })}
                </p>
                <p className="text-muted-foreground max-w-xl text-sm">
                    {done.products.map((product) => product.name).join(', ')}
                </p>
                <div className="flex flex-wrap justify-center gap-2">
                    <Button asChild>
                        <Link
                            href={
                                done.products.length === 1
                                    ? show(done.products[0].id)
                                    : index()
                            }
                        >
                            {t('content_library.form.view')}
                        </Link>
                    </Button>
                    <Button variant="outline" asChild>
                        <Link
                            href={create({
                                query:
                                    done.products.length === 1
                                        ? { product: done.products[0].id }
                                        : {},
                            })}
                        >
                            {t('content_library.form.upload_more')}
                        </Link>
                    </Button>
                </div>
            </div>
        </SectionCard>
    );
}

function Editor({
    release,
    products: chosen,
    types,
    limits,
    timezone,
    can,
}: Props) {
    const { t } = useTranslation();
    const [products, setProducts] = useState(chosen);
    const [searching, setSearching] = useState(false);
    // Opened from a product: it is for that one, and cannot be lost by a slip.
    const fixed = release === null && chosen.length > 0;
    const product = products[0] ?? null;
    const [tab, setTab] = useState<'write' | 'preview'>('write');
    const [when, setWhen] = useState<'now' | 'schedule'>(
        release?.status === 'scheduled' ? 'schedule' : 'now',
    );
    const [at, setAt] = useState(
        release?.scheduled_at ? clockAt(release.scheduled_at, timezone) : '',
    );
    const [notes, setNotes] = useState(release?.notes ?? '');
    const [internal, setInternal] = useState(release?.internal_notes ?? '');
    const [notify, setNotify] = useState(release?.notify_partners ?? true);
    const [saving, setSaving] = useState<string | null>(null);
    const [requestKey] = useState(uuid);
    const [initial] = useState(() => release?.items.map(toEntry) ?? []);

    const { entries, addBlock, putFiles, change, remove, retry, move } =
        useContentUploads({
            initial,
            product: product?.id ?? null,
            limits,
            types,
            failedMessage: t('content_library.form.upload_failed'),
        });

    // Each product counts for itself: with several, a number would be true of one.
    const last = products.length > 1 ? null : product?.last;
    const names = useMemo(
        () =>
            last === null
                ? entries.map((entry) =>
                      t(`content_library.types.${typeOf(entry)}`),
                  )
                : namesFor(entries.map(typeOf), last ?? {}, t),
        // `t` is new on every render and says the same.
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [entries, last],
    );

    const files = entries.filter((entry) => entry.size > 0);
    const bytes = files.reduce((sum, entry) => sum + entry.size, 0);
    const underway = entries.filter(
        (entry) => entry.state === 'uploading' || entry.state === 'waiting',
    );
    const failed = entries.filter((entry) => entry.state === 'failed');
    const sending = underway.reduce((sum, entry) => sum + entry.size, 0);
    const percent =
        sending === 0
            ? 100
            : Math.min(
                  99,
                  Math.floor(
                      (underway.reduce((sum, entry) => sum + entry.sent, 0) /
                          sending) *
                          100,
                  ),
              );

    useUploadsFinished(entries);

    const dirty =
        entries !== initial ||
        notes !== (release?.notes ?? '') ||
        internal !== (release?.internal_notes ?? '');
    useLeaveWarning(dirty && entries.length > 0 && saving === null);

    const blocker = (then: string): string | null => {
        if (product === null) {
            return t('content_library.form.need_product');
        }

        if (entries.length === 0) {
            return t('content_library.form.need_content');
        }

        if (!entries.every(isFilled)) {
            return t('content_library.form.need_blocks');
        }

        if (failed.length > 0) {
            return t('content_library.form.need_failed');
        }

        if (underway.length > 0) {
            return t('content_library.form.need_uploads');
        }

        return then === 'schedule' && at === ''
            ? t('content_library.form.need_time')
            : null;
    };

    const submit = (then: 'draft' | 'schedule' | 'publish') => {
        const why = blocker(then);

        if (why !== null || product === null) {
            toast.error(why ?? '');

            return;
        }

        const options = {
            preserveScroll: true,
            onStart: () => setSaving(then),
            onError: (errors: Record<string, string>) => {
                Object.values(errors)
                    .slice(0, 1)
                    .forEach((message) => toast.error(message));
            },
            onFinish: () => setSaving(null),
        };
        const data = {
            product_ids: products.map((one) => one.id),
            action: then,
            scheduled_at: then === 'schedule' ? at : null,
            notes,
            internal_notes: internal,
            notify_partners: notify,
            request_key: requestKey,
            items: entries.map(toPayload),
        };

        if (release === null) {
            router.post(store.url(), data, options);
        } else {
            router.patch(update.url(release.id), data, options);
        }
    };

    const add = (key: string, list: File[]) => {
        const left = putFiles(key, list);

        if (left.twice > 0) {
            toast.warning(
                left.twice === 1
                    ? t('content_library.form.duplicate')
                    : t('content_library.form.duplicates', {
                          count: left.twice,
                      }),
            );
        }

        left.format.forEach((name) =>
            toast.error(`${name}: ${t('content_library.errors.format')}`),
        );
        left.large.forEach((name) =>
            toast.error(
                `${name}: ${t('content_library.errors.too_large', {
                    size: Math.round(limits.max_bytes / 1024 / 1024),
                })}`,
            ),
        );
    };

    const confirm = useConfirm();
    // An empty block goes at once; one with something in it is asked about.
    const removeBlock = async (key: string) => {
        const place = entries.findIndex((entry) => entry.key === key);

        if (
            !isFilled(entries[place]) ||
            (await confirm({
                description: t('content_library.editor.remove_confirm', {
                    name: names[place],
                }),
                confirmLabel: t('content_library.editor.remove'),
            }))
        ) {
            remove([key]);
        }
    };

    const count = entries.length;
    const preview = tab === 'preview' ? toPreview(entries) : [];
    const kinds = {
        videos: files.filter((entry) => entry.kind === 'video').length,
        posters: files.filter((entry) => entry.type === 'product_poster')
            .length,
        images: files.filter(
            (entry) =>
                entry.kind === 'image' && entry.type !== 'product_poster',
        ).length,
    };

    return (
        <>
            <SectionCard
                title={t(
                    fixed || release !== null
                        ? 'content_library.form.product'
                        : 'content_library.form.products',
                )}
                actions={
                    fixed ? undefined : (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setSearching(true)}
                        >
                            {products.length === 0 ? (
                                <Plus aria-hidden="true" />
                            ) : (
                                <RefreshCw aria-hidden="true" />
                            )}
                            {t(
                                release !== null
                                    ? 'content_library.form.change_product'
                                    : products.length === 0
                                      ? 'content_library.form.select_products'
                                      : 'content_library.form.change_products',
                            )}
                        </Button>
                    )
                }
            >
                {products.length === 0 ? (
                    <p className="text-muted-foreground rounded-lg border p-6 text-center text-sm">
                        {t('content_library.form.no_products')}
                    </p>
                ) : (
                    <ul className="divide-border divide-y rounded-lg border">
                        {products.map((product) => (
                            <li
                                key={product.id}
                                className="flex items-center gap-3 px-3 py-2"
                            >
                                <span className="bg-muted size-11 shrink-0 overflow-hidden rounded-lg border">
                                    <ProductPhoto
                                        url={product.image_url}
                                        compact
                                        label=""
                                    />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="line-clamp-2 text-sm leading-5 font-medium">
                                        {product.name}
                                    </span>
                                    <span className="text-muted-foreground block font-mono text-xs leading-5">
                                        {product.bpc}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </SectionCard>

            <SectionCard title={t('content_library.form.content')}>
                <div className="space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div
                            role="tablist"
                            className="bg-muted inline-flex rounded-lg p-1"
                        >
                            {(
                                [
                                    ['write', PenLine],
                                    ['preview', Eye],
                                ] as const
                            ).map(([key, Icon]) => (
                                <button
                                    key={key}
                                    type="button"
                                    role="tab"
                                    aria-selected={tab === key}
                                    onClick={() => setTab(key)}
                                    className={cn(
                                        'inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm',
                                        tab === key
                                            ? 'bg-background font-medium shadow-sm'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    <Icon
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t(`content_library.tabs.${key}`)}
                                </button>
                            ))}
                        </div>
                        {files.length > 0 && (
                            <p
                                className="text-muted-foreground text-sm tabular-nums"
                                aria-live="polite"
                            >
                                {[
                                    ...Object.entries(kinds)
                                        .filter(([, many]) => many > 0)
                                        .map(([kind, many]) =>
                                            t(
                                                `content_library.counted.${kind}`,
                                                { count: many },
                                            ),
                                        ),
                                    formatBytes(bytes),
                                    ...(underway.length > 0
                                        ? [
                                              t(
                                                  'content_library.form.summary_uploading',
                                                  { percent },
                                              ),
                                          ]
                                        : []),
                                ].join(' · ')}
                            </p>
                        )}
                    </div>

                    {tab === 'write' ? (
                        <BlockEditor
                            entries={entries}
                            names={names}
                            types={types}
                            limits={limits}
                            onAdd={addBlock}
                            onChange={change}
                            onFiles={add}
                            onRemove={(key) => void removeBlock(key)}
                            onRetry={(key) => retry([key])}
                            onMove={move}
                        />
                    ) : (
                        <div className="space-y-4 rounded-lg border p-4">
                            {products.length > 0 && (
                                <p className="font-medium">
                                    {products.map((one) => one.name).join(', ')}
                                </p>
                            )}
                            {preview.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('content_library.preview_empty')}
                                </p>
                            ) : (
                                <BlockView blocks={preview} />
                            )}
                        </div>
                    )}
                </div>
            </SectionCard>

            <SectionCard title={t('content_library.form.release')}>
                <div className="space-y-4">
                    <div
                        role="radiogroup"
                        aria-label={t('content_library.form.release')}
                        className="flex flex-wrap gap-2"
                    >
                        {(['now', 'schedule'] as const).map((one) => (
                            <Button
                                key={one}
                                type="button"
                                role="radio"
                                aria-checked={when === one}
                                size="sm"
                                variant={when === one ? 'secondary' : 'outline'}
                                onClick={() => setWhen(one)}
                            >
                                {t(`content_library.form.${one}`)}
                            </Button>
                        ))}
                    </div>
                    {when === 'schedule' && (
                        <FormField
                            label={t('content_library.form.when')}
                            hint={t('content_library.form.when_hint')}
                            className="max-w-xs"
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    type="datetime-local"
                                    value={at}
                                    onChange={(event) =>
                                        setAt(event.target.value)
                                    }
                                />
                            )}
                        </FormField>
                    )}
                    <Collapsible>
                        <CollapsibleTrigger className="group focus-visible:ring-ring flex items-center gap-1.5 rounded text-sm font-medium outline-none focus-visible:ring-2">
                            <ChevronDown
                                className="size-4 transition-transform group-data-[state=closed]:-rotate-90"
                                aria-hidden="true"
                            />
                            {t('content_library.form.more')}
                        </CollapsibleTrigger>
                        <CollapsibleContent className="grid gap-4 pt-4 md:grid-cols-2">
                            <FormField
                                label={t('content_library.form.notes')}
                                hint={t('content_library.form.notes_hint')}
                            >
                                {(field) => (
                                    <Textarea
                                        {...field}
                                        maxLength={5000}
                                        value={notes}
                                        onChange={(event) =>
                                            setNotes(event.target.value)
                                        }
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t('content_library.form.internal_notes')}
                                hint={t(
                                    'content_library.form.internal_notes_hint',
                                )}
                            >
                                {(field) => (
                                    <Textarea
                                        {...field}
                                        maxLength={5000}
                                        value={internal}
                                        onChange={(event) =>
                                            setInternal(event.target.value)
                                        }
                                    />
                                )}
                            </FormField>
                            <div className="flex items-center gap-3">
                                <ToggleSwitch
                                    checked={notify}
                                    onCheckedChange={setNotify}
                                    label={t('content_library.form.notify')}
                                />
                                <span className="text-sm" aria-hidden="true">
                                    {t('content_library.form.notify')}
                                </span>
                            </div>
                        </CollapsibleContent>
                    </Collapsible>
                </div>
            </SectionCard>

            <div className="bg-background/95 sticky bottom-0 z-20 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t px-4 py-3 backdrop-blur sm:bottom-4 sm:mx-0 sm:rounded-xl sm:border sm:shadow-sm">
                {products.length > 1 && (
                    <p className="text-muted-foreground min-w-0 flex-1 text-sm max-sm:basis-full">
                        {t('content_library.form.goes_to', {
                            count: products.length,
                        })}
                    </p>
                )}
                <Button variant="ghost" asChild className="max-sm:flex-1">
                    <Link href={index()}>
                        {t('content_library.form.cancel')}
                    </Link>
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className="max-sm:flex-1"
                    disabled={saving !== null}
                    onClick={() => submit('draft')}
                >
                    {saving === 'draft' && <Spinner />}
                    {t('content_library.form.save_draft')}
                </Button>
                <Button
                    type="button"
                    className="max-sm:w-full"
                    disabled={
                        saving !== null ||
                        !can.publish ||
                        blocker('publish') !== null
                    }
                    title={blocker('publish') ?? undefined}
                    onClick={() =>
                        submit(when === 'schedule' ? 'schedule' : 'publish')
                    }
                >
                    {saving !== null && saving !== 'draft' ? (
                        <Spinner />
                    ) : (
                        <Send aria-hidden="true" />
                    )}
                    {t(
                        when === 'schedule'
                            ? 'content_library.form.schedule_items'
                            : 'content_library.form.publish',
                        { count },
                    )}
                </Button>
            </div>

            <ProductPickerSheet
                open={searching}
                onOpenChange={setSearching}
                selected={products}
                // What the panel hands back is what this address answered.
                onChange={(next) => setProducts(next as UploadProduct[])}
                searchUrl={findProducts.url()}
                // A draft is one product's already.
                single={release !== null}
            />
        </>
    );
}

/** Says how a batch of uploads went, once, when the last of it is done. */
function useUploadsFinished(entries: Entry[]) {
    const { t } = useTranslation();
    const batch = useRef(new Set<string>());

    useEffect(() => {
        const busy = entries.filter(
            (entry) => entry.state === 'uploading' || entry.state === 'waiting',
        );
        busy.forEach((entry) => batch.current.add(entry.key));

        if (busy.length > 0 || batch.current.size === 0) {
            return;
        }

        const sent = entries.filter((entry) => batch.current.has(entry.key));
        const good = sent.filter((entry) => entry.state === 'ready').length;
        const bad = sent.filter((entry) => entry.state === 'failed').length;
        batch.current.clear();

        if (good > 0) {
            toast.success(t('content_library.form.uploaded', { count: good }));
        }

        if (bad > 0) {
            toast.error(t('content_library.form.failed', { count: bad }));
        }
        // `t` is new on every render and says the same.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [entries]);
}

/** Asks before what was added is left behind, by a link or by closing the tab. */
function useLeaveWarning(active: boolean) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const now = useRef({ t, confirm });

    useEffect(() => {
        now.current = { t, confirm };
    });

    useEffect(() => {
        if (!active) {
            return;
        }

        let leaving = false;
        const closing = (event: BeforeUnloadEvent) => event.preventDefault();
        const off = router.on('before', (event) => {
            const { visit } = event.detail;

            if (leaving || visit.method !== 'get' || visit.prefetch) {
                return;
            }

            event.preventDefault();
            void now.current
                .confirm({
                    description: now.current.t('content_library.form.leave'),
                    confirmLabel: now.current.t(
                        'content_library.form.leave_label',
                    ),
                })
                .then((yes) => {
                    if (yes) {
                        leaving = true;
                        router.visit(visit.url);
                    }
                });
        });

        window.addEventListener('beforeunload', closing);

        return () => {
            off();
            window.removeEventListener('beforeunload', closing);
        };
    }, [active]);
}

ContentLibraryForm.layout = {
    breadcrumbs: [
        { title: 'nav.content_library', href: index() },
        { title: 'content_library.form.content' },
    ],
};
