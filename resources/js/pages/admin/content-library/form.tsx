import { Head, Link, router } from '@inertiajs/react';
import {
    CheckCircle2,
    ChevronDown,
    Link2,
    Send,
    Type,
    UploadCloud,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import ContentPreviewDialog from '@/components/content-library/content-preview';
import ProductSelect, {
    ProductLine,
} from '@/components/content-library/product-select';
import UploadList from '@/components/content-library/upload-list';
import WrittenDialog, {
    nothingWritten,
    type Written,
} from '@/components/content-library/written-dialog';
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
import { forgetContentPages } from '@/hooks/use-content-page';
import { useConfirm } from '@/hooks/use-confirm';
import { useContentUploads, type Entry } from '@/hooks/use-content-uploads';
import { useTranslation } from '@/hooks/use-translation';
import { formatBytes, namesFor } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { create, index } from '@/routes/admin/content-library';
import { store, update } from '@/routes/admin/content-library/releases';
import type {
    ContentAbilities,
    ContentKind,
    ContentTypes,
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
    product: UploadProduct | null;
    /** What was just published or scheduled here. */
    done: { status: string; items: number; scheduled_at: string | null } | null;
    types: ContentTypes;
    limits: UploadLimits;
    timezone: string;
    can: ContentAbilities;
};

const toEntry = (item: SavedItem): Entry => ({
    key: item.id,
    id: item.id,
    kind: item.kind,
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
    state: 'ready',
    sent: 0,
});

const toPayload = (entry: Entry) => ({
    id: entry.id,
    type: entry.type,
    file_id: entry.file_id,
    thumbnail_id: entry.thumbnail_id,
    original_name: entry.name || undefined,
    body: entry.body,
    url: entry.link,
    label: entry.label,
    description: entry.description,
});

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
    const { release, done, product } = props;

    return (
        <>
            <Head
                title={t(
                    release === null
                        ? 'content_library.form.title'
                        : 'content_library.form.edit_title',
                )}
            />
            <PageContainer>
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
                {done !== null && product !== null ? (
                    <Done
                        done={done}
                        product={product}
                        timezone={props.timezone}
                    />
                ) : (
                    <Editor {...props} />
                )}
            </PageContainer>
        </>
    );
}

function Done({
    done,
    product,
    timezone,
}: {
    done: NonNullable<Props['done']>;
    product: UploadProduct;
    timezone: string;
}) {
    const { t, locale } = useTranslation();

    // The library has more than it had when its rows were last looked at.
    useEffect(forgetContentPages, []);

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
                <p className="text-muted-foreground text-sm">{product.name}</p>
                <div className="flex flex-wrap justify-center gap-2">
                    <Button asChild>
                        <Link href={index({ query: { open: product.id } })}>
                            {t('content_library.form.view')}
                        </Link>
                    </Button>
                    <Button variant="outline" asChild>
                        <Link href={create({ query: { product: product.id } })}>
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
    product: chosen,
    types,
    limits,
    timezone,
    can,
}: Props) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [product, setProduct] = useState(chosen);
    const [choosing, setChoosing] = useState(false);
    const [previewing, setPreviewing] = useState<string | null>(null);
    const [writing, setWriting] = useState<{
        key: string | null;
        value: Written;
    } | null>(null);
    const [over, setOver] = useState(false);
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
    const input = useRef<HTMLInputElement>(null);
    const deep = useRef(0);

    const {
        entries,
        addFiles,
        addWritten,
        change,
        remove,
        retry,
        setType,
        move,
    } = useContentUploads({
        initial,
        product: product?.id ?? null,
        limits,
        types,
        failedMessage: t('content_library.form.upload_failed'),
    });

    const last = product?.last;
    const names = useMemo(
        () =>
            namesFor(
                entries.map((entry) => entry.type),
                last ?? {},
                t,
            ),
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
            product_id: product.id,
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

    const add = (list: FileList | File[]) => {
        const left = addFiles(Array.from(list));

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

    const choose = async (next: UploadProduct) => {
        if (
            product !== null &&
            next.id !== product.id &&
            entries.length > 0 &&
            !(await confirm({
                description: t('content_library.form.change_confirm', {
                    count: entries.length,
                }),
                confirmLabel: t('content_library.form.change_confirm_label'),
                destructive: false,
            }))
        ) {
            return;
        }

        setProduct(next);
        setChoosing(false);
    };

    const saveWritten = (written: Written) => {
        const values = {
            kind: written.kind,
            type: written.type,
            body: written.kind === 'text' ? written.body.trim() : undefined,
            link: written.kind === 'link' ? written.url.trim() : undefined,
            label: written.label.trim() || undefined,
            description: written.description.trim() || undefined,
        };

        if (writing?.key == null) {
            addWritten(values);
        } else {
            change(writing.key, values);
        }

        setWriting(null);
    };

    /** A drag of files, not of a row of the list. */
    const hasFiles = (event: React.DragEvent) =>
        event.dataTransfer.types.includes('Files');

    const count = entries.length;
    const kinds = {
        videos: files.filter((entry) => entry.kind === 'video').length,
        posters: files.filter((entry) => entry.type === 'product_poster')
            .length,
        images: files.filter(
            (entry) =>
                entry.kind === 'image' && entry.type !== 'product_poster',
        ).length,
        documents: files.filter((entry) => entry.kind === 'document').length,
    };

    return (
        <>
            <SectionCard title={t('content_library.form.select_product')}>
                {product === null || choosing ? (
                    <ProductSelect
                        onSelect={(next) => void choose(next)}
                        onCancel={() => setChoosing(false)}
                        autoFocus={choosing}
                    />
                ) : (
                    <div className="flex flex-wrap items-center gap-3">
                        <ProductLine product={product} />
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setChoosing(true)}
                        >
                            {t('content_library.form.change_product')}
                        </Button>
                    </div>
                )}
            </SectionCard>

            <SectionCard
                title={t('content_library.form.content')}
                actions={
                    <>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                setWriting({
                                    key: null,
                                    value: nothingWritten(
                                        'text',
                                        types.text[0],
                                    ),
                                })
                            }
                        >
                            <Type aria-hidden="true" />
                            {t('content_library.form.add_text')}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                setWriting({
                                    key: null,
                                    value: nothingWritten(
                                        'link',
                                        types.link[0],
                                    ),
                                })
                            }
                        >
                            <Link2 aria-hidden="true" />
                            {t('content_library.form.add_link')}
                        </Button>
                    </>
                }
            >
                <div className="space-y-4">
                    <div
                        data-test="drop-zone"
                        onDragEnter={(event) => {
                            if (hasFiles(event)) {
                                deep.current++;
                                setOver(true);
                            }
                        }}
                        onDragOver={(event) =>
                            hasFiles(event) && event.preventDefault()
                        }
                        onDragLeave={(event) => {
                            if (hasFiles(event) && --deep.current <= 0) {
                                deep.current = 0;
                                setOver(false);
                            }
                        }}
                        onDrop={(event) => {
                            if (hasFiles(event)) {
                                event.preventDefault();
                                deep.current = 0;
                                setOver(false);
                                add(event.dataTransfer.files);
                            }
                        }}
                        className={cn(
                            'flex flex-col items-center gap-2 rounded-lg border border-dashed px-4 py-6 text-center',
                            over && 'border-primary bg-primary/5',
                        )}
                    >
                        <UploadCloud
                            className="text-muted-foreground size-6"
                            aria-hidden="true"
                        />
                        <p className="text-sm font-medium">
                            {t(
                                over
                                    ? 'content_library.form.drop_now'
                                    : 'content_library.form.drop',
                            )}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {t('content_library.form.supports', {
                                size: formatBytes(limits.max_bytes),
                            })}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => input.current?.click()}
                        >
                            {t('content_library.form.browse')}
                        </Button>
                        <input
                            ref={input}
                            type="file"
                            multiple
                            accept={limits.accepts.join(',')}
                            className="sr-only"
                            tabIndex={-1}
                            aria-label={t('content_library.form.browse')}
                            onChange={(event) => {
                                add(event.target.files ?? []);
                                // So the same file can be chosen again.
                                event.target.value = '';
                            }}
                        />
                    </div>

                    {count > 0 && (
                        <>
                            <p
                                className="text-sm tabular-nums"
                                aria-live="polite"
                            >
                                {[
                                    t('content_library.counted.items', {
                                        count,
                                    }),
                                    ...Object.entries(kinds)
                                        .filter(([, many]) => many > 0)
                                        .map(([kind, many]) =>
                                            t(
                                                `content_library.counted.${kind}`,
                                                { count: many },
                                            ),
                                        ),
                                    ...(bytes > 0 ? [formatBytes(bytes)] : []),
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
                            <UploadList
                                entries={entries}
                                names={names}
                                types={types}
                                onType={setType}
                                onRemove={remove}
                                onRetry={retry}
                                onMove={move}
                                onPreview={setPreviewing}
                                onEdit={(entry) =>
                                    setWriting({
                                        key: entry.key,
                                        value: {
                                            kind: entry.kind as Written['kind'],
                                            type: entry.type,
                                            body: entry.body ?? '',
                                            url: entry.link ?? '',
                                            label: entry.label ?? '',
                                            description:
                                                entry.description ?? '',
                                        },
                                    })
                                }
                            />
                        </>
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

            <WrittenDialog
                value={writing?.value ?? null}
                types={writing === null ? [] : types[writing.value.kind]}
                editing={writing?.key != null}
                nameOf={(type) => namesFor([type], last ?? {}, t)[0]}
                onSave={saveWritten}
                onClose={() => setWriting(null)}
            />
            <ContentPreviewDialog
                ids={entries.map((entry) => entry.key)}
                open={previewing}
                onOpen={setPreviewing}
                load={(key) => {
                    const place = entries.findIndex(
                        (entry) => entry.key === key,
                    );
                    const entry = entries[place];

                    return entry === undefined
                        ? Promise.reject(new Error('Removed'))
                        : Promise.resolve({
                              id: key,
                              name: names[place],
                              product: product?.name ?? '',
                              kind: entry.kind,
                              label: entry.label ?? null,
                              format:
                                  entry.name.split('.').pop()?.toUpperCase() ||
                                  null,
                              size: entry.size || null,
                              mime: entry.mime,
                              url: entry.source ?? entry.link ?? null,
                              embed_url: null,
                              text: entry.body ?? null,
                              description: entry.description ?? null,
                              filename: null,
                          });
                }}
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
        { title: 'content_library.form.title' },
    ],
};
