import { Form, Head } from '@inertiajs/react';
import { Wand2 } from 'lucide-react';
import { useState } from 'react';
import LearningVideoController from '@/actions/App/Http/Controllers/Admin/LearningVideoController';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import {
    durationOfFile,
    durationOfMedia,
    durationOfYoutube,
} from '@/components/learning/detect-duration';
import { formatDuration } from '@/components/learning/format';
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
    url: string | null;
    has_video_file: boolean;
    video_file_url: string | null;
    thumbnail: string | null;
    has_custom_thumbnail: boolean;
    duration_seconds: number | null;
    keywords: string;
    priority: number;
    published_at: string | null;
    is_featured: boolean;
    show_on_dashboard: boolean;
    notify_partners: boolean;
    notified_at: string | null;
    status: string;
    views: number;
};

type Source = 'youtube' | 'vimeo' | 'upload' | 'url';

type Props = {
    video: Video | null;
    categories: (Option & { enabled: boolean })[];
    sources: Option[];
    statuses: Option[];
    metadata_url: string;
    can: { create: boolean; edit: boolean; publish: boolean; delete: boolean };
};

type Metadata = {
    source: Source | null;
    provider_id: string | null;
    title: string | null;
    thumbnail_url: string | null;
    duration_seconds: number | null;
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
    const [removeThumbnail, setRemoveThumbnail] = useState(false);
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

            if (
                data.source &&
                data.source !== source &&
                data.source !== 'upload'
            ) {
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
            } else if (seconds === null && data.source === 'url') {
                seconds = await durationOfMedia(url);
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
                    className="space-y-6"
                >
                    {({ errors, processing }) => (
                        <>
                            <SectionCard
                                title={t('learning.admin.form.sections.video')}
                                description={t(
                                    'learning.admin.form.sections.video_description',
                                )}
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

                                    {source === 'upload' ? (
                                        <FormField
                                            label={t(
                                                'learning.admin.form.video_file',
                                            )}
                                            description={
                                                video?.has_video_file
                                                    ? t(
                                                          'learning.admin.form.current_file',
                                                      )
                                                    : t(
                                                          'learning.admin.form.video_file_help',
                                                      )
                                            }
                                            error={errors.video_file}
                                            required={!video?.has_video_file}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    type="file"
                                                    name="video_file"
                                                    accept="video/mp4,video/webm,video/ogg,video/quicktime"
                                                    onChange={async (event) => {
                                                        const file =
                                                            event.target
                                                                .files?.[0];

                                                        if (file) {
                                                            const seconds =
                                                                await durationOfFile(
                                                                    file,
                                                                );

                                                            if (seconds) {
                                                                setDuration(
                                                                    formatDuration(
                                                                        seconds,
                                                                    ) ?? '',
                                                                );
                                                            }
                                                        }
                                                    }}
                                                />
                                            )}
                                        </FormField>
                                    ) : (
                                        <FormField
                                            label={t('learning.admin.form.url')}
                                            description={t(
                                                `learning.admin.form.url_help.${source}`,
                                            )}
                                            error={errors.url}
                                            required
                                        >
                                            {(field) => (
                                                <div className="flex flex-col gap-2 sm:flex-row">
                                                    <Input
                                                        {...field}
                                                        type="url"
                                                        name="url"
                                                        inputMode="url"
                                                        value={url}
                                                        onChange={(event) =>
                                                            setUrl(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        placeholder="https://"
                                                    />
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
                                                </div>
                                            )}
                                        </FormField>
                                    )}

                                    {readNote && (
                                        <Notice tone={readNote.tone} inset>
                                            {readNote.text}
                                        </Notice>
                                    )}

                                    <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_12rem]">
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
                                                    name="thumbnail"
                                                    accept="image/jpeg,image/png,image/webp"
                                                    onChange={(event) => {
                                                        const file =
                                                            event.target
                                                                .files?.[0];

                                                        if (file) {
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
                                        <div className="bg-muted aspect-video overflow-hidden rounded-lg">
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
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'learning.admin.form.description',
                                        )}
                                        error={errors.description}
                                    >
                                        {(field) => (
                                            <Textarea
                                                {...field}
                                                name="description"
                                                defaultValue={
                                                    video?.description ?? ''
                                                }
                                                rows={5}
                                                maxLength={5000}
                                            />
                                        )}
                                    </FormField>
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
                                                <Input
                                                    {...field}
                                                    type="datetime-local"
                                                    value={publishedAt}
                                                    onChange={(event) =>
                                                        setPublishedAt(
                                                            event.target.value,
                                                        )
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
                                <Button type="submit" disabled={processing}>
                                    {t('learning.admin.form.save')}
                                </Button>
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
