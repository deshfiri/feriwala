import { Form, Head } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Image as ImageIcon, Wand2 } from '@/components/icons';
import LearningVideoController from '@/actions/App/Http/Controllers/Admin/LearningVideoController';
import ChoiceGroup from '@/components/forms/choice-group';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import RichTextEditor from '@/components/forms/rich-text-editor';
import SubmitButton from '@/components/forms/submit-button';
import {
    captureFrame,
    durationOfMedia,
    durationOfYoutube,
} from '@/components/learning/detect-duration';
import { formatDuration } from '@/components/learning/format';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { toInstant, toLocalInput } from '@/lib/datetime-local';
import { index } from '@/routes/admin/learning-center/videos';

type Option = { value: string; label: string };

type Video = {
    id: string;
    title: string;
    description: string | null;
    category: string;
    source: Source;
    url: string;
    thumbnail: string | null;
    has_custom_thumbnail: boolean;
    duration_seconds: number | null;
    keywords: string;
    priority: number;
    published_at: string | null;
    is_featured: boolean;
    show_on_dashboard: boolean;
    notify_partners: boolean;
    /** Who it is for (D112). */
    audience: Audience;
    notified_at: string | null;
    status: string;
    views: number;
};

/** Who sees a learning video in their Learning Center (D112). */
type Audience = 'partners' | 'vendors' | 'everyone';

/** Where a learning video plays from (decided 2026-12-15); never an upload. */
type Source =
    | 'youtube'
    | 'vimeo'
    | 'bunny'
    | 'cloudflare_stream'
    | 'r2'
    | 'url';

const PLACEHOLDERS: Record<Source, string> = {
    youtube: 'https://www.youtube.com/watch?v=…',
    vimeo: 'https://vimeo.com/…',
    bunny: 'https://iframe.mediadelivery.net/embed/…',
    cloudflare_stream: '0123456789abcdef0123456789abcdef',
    r2: 'https://…/lesson.mp4',
    url: 'https://…/lesson.mp4',
};

type Props = {
    video: Video | null;
    categories: (Option & { enabled: boolean })[];
    sources: Option[];
    statuses: Option[];
    audiences: Option[];
    metadata_url: string;
    can: { create: boolean; edit: boolean; publish: boolean; delete: boolean };
};

type Metadata = {
    source: Source | null;
    provider_id: string | null;
    title: string | null;
    thumbnail_url: string | null;
    duration_seconds: number | null;
    /** For a file link: where the form may read the file itself (signed, for a private R2 one). */
    read_url?: string | null;
};

/**
 * Add or edit a learning video (decided 2026-12-14). The link is read for its
 * title, thumbnail and length where the provider tells them; everything can be
 * overridden by hand.
 */
export default function LearningVideoForm({
    video,
    categories,
    sources,
    statuses,
    audiences,
    metadata_url,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const [source, setSource] = useState<Source>(video?.source ?? 'youtube');
    const [url, setUrl] = useState(video?.url ?? '');
    const [title, setTitle] = useState(video?.title ?? '');
    const [duration, setDuration] = useState(
        formatDuration(video?.duration_seconds) ?? '',
    );
    const [thumbnail, setThumbnail] = useState<string | null>(
        video?.thumbnail ?? null,
    );
    const [publishedAt, setPublishedAt] = useState(
        toLocalInput(video?.published_at),
    );
    const [status, setStatus] = useState(video?.status ?? 'draft');
    const [featured, setFeatured] = useState(video?.is_featured ?? false);
    const [dashboard, setDashboard] = useState(
        video?.show_on_dashboard ?? true,
    );
    const [notify, setNotify] = useState(video?.notify_partners ?? false);
    const [audience, setAudience] = useState<Audience>(
        video?.audience ?? 'partners',
    );
    const [removeThumbnail, setRemoveThumbnail] = useState(false);
    // A picture staff chose themselves is never replaced by one read from the link.
    const [pickedThumbnail, setPickedThumbnail] = useState(false);
    const thumbnailInput = useRef<HTMLInputElement>(null);
    const [reading, setReading] = useState(false);
    const [readNote, setReadNote] = useState<{
        tone: 'success' | 'warning';
        text: string;
    } | null>(null);

    // Without the right to publish, only a draft (or the status it has) can be saved.
    const statusChoices = can.publish
        ? statuses
        : statuses.filter(
              (option) =>
                  option.value === 'draft' || option.value === video?.status,
          );

    const readLink = async () => {
        if (!url) {
            return;
        }

        setReading(true);
        setReadNote(null);

        try {
            const response = await fetch(
                `${metadata_url}?url=${encodeURIComponent(url)}`,
                { headers: { Accept: 'application/json' } },
            );

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const data = ((await response.json()) as { data: Metadata }).data;

            if (data.source && data.source !== source) {
                setSource(data.source);
            }

            if (data.title && !title) {
                setTitle(data.title);
            }

            if (data.thumbnail_url && !video?.has_custom_thumbnail) {
                setThumbnail(data.thumbnail_url);
            }

            let seconds = data.duration_seconds;

            if (
                seconds === null &&
                data.source === 'youtube' &&
                data.provider_id
            ) {
                seconds = await durationOfYoutube(data.provider_id);
            }

            // A file link: its length, and a picture from it to use as the thumbnail.
            if (data.read_url) {
                seconds ??= await durationOfMedia(data.read_url);

                if (!pickedThumbnail && !video?.has_custom_thumbnail) {
                    const frame = await captureFrame(data.read_url);

                    if (frame && thumbnailInput.current) {
                        const files = new DataTransfer();
                        files.items.add(
                            new File([frame], 'thumbnail.jpg', {
                                type: 'image/jpeg',
                            }),
                        );
                        thumbnailInput.current.files = files.files;
                        setThumbnail(URL.createObjectURL(frame));
                        setRemoveThumbnail(false);
                    }
                }
            }

            if (seconds) {
                setDuration(formatDuration(seconds) ?? '');
            }

            setReadNote(
                data.source
                    ? {
                          tone: 'success',
                          text: t('learning.admin.form.fetched', {
                              provider:
                                  sources.find(
                                      (option) => option.value === data.source,
                                  )?.label ?? data.source,
                          }),
                      }
                    : {
                          tone: 'warning',
                          text: t('learning.admin.form.fetch_failed'),
                      },
            );
        } catch {
            setReadNote({
                tone: 'warning',
                text: t('learning.admin.form.fetch_failed'),
            });
        } finally {
            setReading(false);
        }
    };

    const action = video
        ? LearningVideoController.update.form(video.id)
        : LearningVideoController.store.form();

    return (
        <>
            <Head
                title={
                    video
                        ? t('learning.admin.form.edit_title')
                        : t('learning.admin.form.create_title')
                }
            />

            <PageContainer width="narrow">
                <PageHeader
                    title={
                        video
                            ? t('learning.admin.form.edit_title')
                            : t('learning.admin.form.create_title')
                    }
                    back={{
                        href: index().url,
                        label: t('learning.admin.form.back'),
                    }}
                />

                <Form
                    {...action}
                    options={{ preserveScroll: true }}
                    className="space-y-4 sm:space-y-6"
                >
                    {({ errors, processing }) => (
                        <>
                            <SectionCard
                                title={t('learning.admin.form.sections.video')}
                            >
                                <div className="grid gap-4">
                                    <FormField
                                        label={t('learning.admin.form.source')}
                                        error={errors.source}
                                        required
                                    >
                                        {(field) => (
                                            <NativeSelect
                                                {...field}
                                                name="source"
                                                value={source}
                                                onChange={(event) =>
                                                    setSource(
                                                        event.target
                                                            .value as Source,
                                                    )
                                                }
                                            >
                                                {sources.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </NativeSelect>
                                        )}
                                    </FormField>

                                    <FormField
                                        label={t(
                                            `learning.admin.form.url.${source}`,
                                        )}
                                        info={t(
                                            `learning.admin.form.url_help.${source}`,
                                        )}
                                        error={errors.url}
                                        required
                                    >
                                        {(field) => (
                                            <div className="flex flex-col gap-2 sm:flex-row">
                                                <Input
                                                    {...field}
                                                    // A Cloudflare Stream video may be given by its bare id.
                                                    type={
                                                        source ===
                                                        'cloudflare_stream'
                                                            ? 'text'
                                                            : 'url'
                                                    }
                                                    name="url"
                                                    inputMode="url"
                                                    value={url}
                                                    onChange={(event) =>
                                                        setUrl(
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={
                                                        PLACEHOLDERS[source]
                                                    }
                                                />
                                                {/* Bunny Stream says nothing about a video without its API key. */}
                                                {source !== 'bunny' && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        onClick={() =>
                                                            void readLink()
                                                        }
                                                        disabled={
                                                            reading || !url
                                                        }
                                                    >
                                                        <Wand2 aria-hidden="true" />
                                                        {reading
                                                            ? t(
                                                                  'learning.admin.form.fetching',
                                                              )
                                                            : t(
                                                                  'learning.admin.form.fetch',
                                                              )}
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </FormField>

                                    {readNote && (
                                        <Notice tone={readNote.tone} inset>
                                            {readNote.text}
                                        </Notice>
                                    )}

                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-[minmax(0,1fr)_12rem]">
                                        <FormField
                                            label={t(
                                                'learning.admin.form.thumbnail',
                                            )}
                                            description={t(
                                                'learning.admin.form.thumbnail_help',
                                            )}
                                            error={errors.thumbnail}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    type="file"
                                                    ref={thumbnailInput}
                                                    name="thumbnail"
                                                    accept="image/jpeg,image/png,image/webp"
                                                    onChange={(event) => {
                                                        const file =
                                                            event.target
                                                                .files?.[0];

                                                        if (file) {
                                                            setPickedThumbnail(
                                                                true,
                                                            );
                                                            setThumbnail(
                                                                URL.createObjectURL(
                                                                    file,
                                                                ),
                                                            );
                                                            setRemoveThumbnail(
                                                                false,
                                                            );
                                                        }
                                                    }}
                                                />
                                            )}
                                        </FormField>
                                        <div className="bg-muted flex aspect-video items-center justify-center overflow-hidden rounded-lg">
                                            {(!thumbnail ||
                                                removeThumbnail) && (
                                                <ImageIcon
                                                    className="text-muted-foreground size-8 xl:hidden"
                                                    aria-hidden="true"
                                                />
                                            )}
                                            {thumbnail && !removeThumbnail && (
                                                <img
                                                    src={thumbnail}
                                                    alt={t(
                                                        'learning.admin.form.preview',
                                                    )}
                                                    className="size-full object-cover"
                                                />
                                            )}
                                        </div>
                                    </div>
                                    {video?.has_custom_thumbnail && (
                                        <label className="flex items-center gap-2 text-sm">
                                            <Checkbox
                                                checked={removeThumbnail}
                                                onCheckedChange={(checked) =>
                                                    setRemoveThumbnail(
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            {t(
                                                'learning.admin.form.remove_thumbnail',
                                            )}
                                        </label>
                                    )}
                                    <input
                                        type="hidden"
                                        name="remove_thumbnail"
                                        value={removeThumbnail ? '1' : '0'}
                                    />

                                    <FormField
                                        label={t(
                                            'learning.admin.form.duration',
                                        )}
                                        description={t(
                                            'learning.admin.form.duration_help',
                                        )}
                                        error={errors.duration}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="duration"
                                                value={duration}
                                                onChange={(event) =>
                                                    setDuration(
                                                        event.target.value,
                                                    )
                                                }
                                                placeholder="4:05"
                                                className="w-40"
                                            />
                                        )}
                                    </FormField>
                                </div>
                            </SectionCard>

                            <SectionCard
                                title={t(
                                    'learning.admin.form.sections.details',
                                )}
                            >
                                <div className="grid gap-4">
                                    <FormField
                                        label={t('learning.admin.form.title')}
                                        error={errors.title}
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="title"
                                                value={title}
                                                onChange={(event) =>
                                                    setTitle(event.target.value)
                                                }
                                                maxLength={200}
                                                placeholder={t(
                                                    'placeholder.video',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                    <div className="grid gap-2">
                                        <Label id="learning-notes-label">
                                            {t(
                                                'learning.admin.form.description',
                                            )}
                                        </Label>
                                        <RichTextEditor
                                            id="learning-notes"
                                            name="description"
                                            aria-labelledby="learning-notes-label"
                                            defaultValue={video?.description}
                                            maxLength={20000}
                                            invalid={Boolean(
                                                errors.description,
                                            )}
                                            placeholder={t(
                                                'placeholder.lesson_notes',
                                            )}
                                        />
                                        <InputError
                                            message={errors.description}
                                        />
                                    </div>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label={t(
                                                'learning.admin.form.category',
                                            )}
                                            error={errors.category}
                                            required
                                        >
                                            {(field) => (
                                                <NativeSelect
                                                    {...field}
                                                    name="category"
                                                    defaultValue={
                                                        video?.category ??
                                                        categories[0]?.value
                                                    }
                                                >
                                                    {categories.map(
                                                        (option) => (
                                                            <option
                                                                key={
                                                                    option.value
                                                                }
                                                                value={
                                                                    option.value
                                                                }
                                                            >
                                                                {option.enabled
                                                                    ? option.label
                                                                    : t(
                                                                          'learning.admin.form.category_off',
                                                                          {
                                                                              name: option.label,
                                                                          },
                                                                      )}
                                                            </option>
                                                        ),
                                                    )}
                                                </NativeSelect>
                                            )}
                                        </FormField>
                                        <FormField
                                            label={t(
                                                'learning.admin.form.priority',
                                            )}
                                            description={t(
                                                'learning.admin.form.priority_help',
                                            )}
                                            error={errors.priority}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    type="number"
                                                    name="priority"
                                                    defaultValue={
                                                        video?.priority ?? 0
                                                    }
                                                    min={-1000}
                                                    max={1000}
                                                    placeholder="0"
                                                />
                                            )}
                                        </FormField>
                                    </div>
                                    <FormField
                                        label={t(
                                            'learning.admin.form.keywords',
                                        )}
                                        description={t(
                                            'learning.admin.form.keywords_help',
                                        )}
                                        error={errors.keywords}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="keywords"
                                                defaultValue={
                                                    video?.keywords ?? ''
                                                }
                                                maxLength={500}
                                                placeholder={t(
                                                    'placeholder.video_keywords',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                </div>
                            </SectionCard>

                            <SectionCard
                                title={t(
                                    'learning.admin.form.sections.publishing',
                                )}
                            >
                                <div className="grid gap-4">
                                    <div className="grid gap-1">
                                        <ChoiceGroup<Audience>
                                            name="audience"
                                            label={t(
                                                'learning.admin.form.audience',
                                            )}
                                            columns={3}
                                            value={audience}
                                            onChange={setAudience}
                                            choices={audiences.map(
                                                (option) => ({
                                                    value: option.value as Audience,
                                                    label: option.label,
                                                }),
                                            )}
                                        />
                                        <InputError message={errors.audience} />
                                    </div>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label={t(
                                                'learning.admin.form.status',
                                            )}
                                            error={errors.status}
                                            required
                                        >
                                            {(field) => (
                                                <NativeSelect
                                                    {...field}
                                                    name="status"
                                                    value={status}
                                                    onChange={(event) =>
                                                        setStatus(
                                                            event.target.value,
                                                        )
                                                    }
                                                >
                                                    {statusChoices.map(
                                                        (option) => (
                                                            <option
                                                                key={
                                                                    option.value
                                                                }
                                                                value={
                                                                    option.value
                                                                }
                                                            >
                                                                {option.label}
                                                            </option>
                                                        ),
                                                    )}
                                                </NativeSelect>
                                            )}
                                        </FormField>
                                        <FormField
                                            label={t(
                                                'learning.admin.form.published_at',
                                            )}
                                            description={t(
                                                'learning.admin.form.published_at_help',
                                            )}
                                            error={errors.published_at}
                                        >
                                            {(field) => (
                                                <DateField
                                                    {...field}
                                                    time
                                                    value={publishedAt}
                                                    onChange={(value) =>
                                                        setPublishedAt(value)
                                                    }
                                                />
                                            )}
                                        </FormField>
                                        <input
                                            type="hidden"
                                            name="published_at"
                                            value={toInstant(publishedAt) ?? ''}
                                        />
                                    </div>

                                    {[
                                        {
                                            name: 'is_featured',
                                            checked: featured,
                                            set: setFeatured,
                                            label: 'featured',
                                        },
                                        {
                                            name: 'show_on_dashboard',
                                            checked: dashboard,
                                            set: setDashboard,
                                            label: 'dashboard',
                                        },
                                        {
                                            name: 'notify_partners',
                                            checked: notify,
                                            set: setNotify,
                                            label: 'notify',
                                        },
                                    ].map((toggle) => (
                                        <div
                                            key={toggle.name}
                                            className="flex items-start gap-3"
                                        >
                                            <Checkbox
                                                id={toggle.name}
                                                checked={toggle.checked}
                                                onCheckedChange={(checked) =>
                                                    toggle.set(checked === true)
                                                }
                                                className="mt-0.5"
                                            />
                                            <input
                                                type="hidden"
                                                name={toggle.name}
                                                value={
                                                    toggle.checked ? '1' : '0'
                                                }
                                            />
                                            <div className="grid gap-0.5">
                                                <Label htmlFor={toggle.name}>
                                                    {t(
                                                        `learning.admin.form.${toggle.label}`,
                                                    )}
                                                </Label>
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        `learning.admin.form.${toggle.label}_help`,
                                                    )}
                                                </p>
                                            </div>
                                        </div>
                                    ))}

                                    {video?.notified_at && (
                                        <p className="text-muted-foreground text-xs">
                                            {t('learning.admin.form.notified', {
                                                when: new Date(
                                                    video.notified_at,
                                                ).toLocaleString(locale, {
                                                    dateStyle: 'medium',
                                                    timeStyle: 'short',
                                                }),
                                            })}
                                        </p>
                                    )}
                                </div>
                            </SectionCard>

                            <div className="flex justify-end">
                                <SubmitButton processing={processing}>
                                    {t('learning.admin.form.save')}
                                </SubmitButton>
                            </div>
                        </>
                    )}
                </Form>
            </PageContainer>
        </>
    );
}

LearningVideoForm.layout = {
    breadcrumbs: [{ title: 'nav.learning_videos', href: index() }],
};
