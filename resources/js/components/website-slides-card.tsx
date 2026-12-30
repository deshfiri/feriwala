import { Form } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { ArrowDown, ArrowUp, Eye, EyeOff } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { WebsiteSlide } from '@/types/website';

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

type SlideFrame = { width: number; height: number };

type Props = {
    slides: WebsiteSlide[];
    /** How many pictures the slider holds at most. */
    limit: number;
    /** The frame the storefront shows a slide in, in pixels. */
    frame: SlideFrame;
    limits: { max_bytes: number; accepted: string[] };
    /** Partner and admin each post to their own routes. */
    storeForm: FormTarget;
    reorderForm: FormTarget;
    updateForm: (slide: string) => FormTarget;
    destroyForm: (slide: string) => FormTarget;
};

/**
 * The storefront's home page slider: its pictures in order, each with a
 * caption and a link, shown or hidden, moved up or
 * down, changed or removed — and a form to add one more.
 *
 * Every change is a plain form post, so it works the same for the partner and
 * for staff on the partner's behalf; the server checks the files again
 * (type from the bytes, size) and authorises each route on its own.
 */
export default function WebsiteSlidesCard({
    slides,
    limit,
    frame,
    limits,
    storeForm,
    reorderForm,
    updateForm,
    destroyForm,
}: Props) {
    const { t } = useTranslation();
    const accept = limits.accepted.join(',');
    const size = String(Math.round(limits.max_bytes / 1024 / 1024));

    const moved = (from: number, to: number): string[] => {
        const order = slides.map((slide) => slide.id);
        const [picked] = order.splice(from, 1);
        order.splice(to, 0, picked);

        return order;
    };

    return (
        <SectionCard
            title={t('website.slides.title')}
            description={t('website.slides.hint', {
                size,
                limit: String(limit),
                width: String(frame.width),
                height: String(frame.height),
            })}
        >
            {slides.length === 0 ? (
                <p className="text-muted-foreground mb-4 text-sm">
                    {t('website.slides.empty')}
                </p>
            ) : (
                <ol
                    className="mb-6 space-y-3"
                    aria-label={t('website.slides.list')}
                >
                    {slides.map((slide, index) => (
                        <li
                            key={slide.id}
                            className="border-border rounded-lg border p-3"
                        >
                            <div className="flex flex-wrap items-start gap-3">
                                <img
                                    src={slide.image_url ?? ''}
                                    alt={
                                        slide.title ??
                                        t('website.slides.number', {
                                            n: String(index + 1),
                                        })
                                    }
                                    style={frameStyle(frame)}
                                    className={`border-border w-52 max-w-full rounded-md border object-cover ${slide.is_active ? '' : 'opacity-50'}`}
                                />
                                <div className="min-w-0 flex-1 text-sm">
                                    <p className="font-medium">
                                        {t('website.slides.number', {
                                            n: String(index + 1),
                                        })}
                                        {slide.title ? ` · ${slide.title}` : ''}
                                    </p>
                                    {slide.link_url && (
                                        <p className="text-muted-foreground truncate">
                                            {slide.link_url}
                                        </p>
                                    )}
                                    {!slide.is_active && (
                                        <Badge
                                            variant="secondary"
                                            className="mt-1"
                                        >
                                            {t('website.slides.hidden')}
                                        </Badge>
                                    )}
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    <Form
                                        {...reorderForm}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <>
                                                {moved(index, index - 1).map(
                                                    (id) => (
                                                        <input
                                                            key={id}
                                                            type="hidden"
                                                            name="slides[]"
                                                            value={id}
                                                        />
                                                    ),
                                                )}
                                                <Button
                                                    type="submit"
                                                    size="icon"
                                                    variant="outline"
                                                    disabled={
                                                        processing ||
                                                        index === 0
                                                    }
                                                    aria-label={t(
                                                        'website.slides.move_up',
                                                    )}
                                                    title={t(
                                                        'website.slides.move_up',
                                                    )}
                                                >
                                                    <ArrowUp aria-hidden="true" />
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                    <Form
                                        {...reorderForm}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <>
                                                {moved(index, index + 1).map(
                                                    (id) => (
                                                        <input
                                                            key={id}
                                                            type="hidden"
                                                            name="slides[]"
                                                            value={id}
                                                        />
                                                    ),
                                                )}
                                                <Button
                                                    type="submit"
                                                    size="icon"
                                                    variant="outline"
                                                    disabled={
                                                        processing ||
                                                        index ===
                                                            slides.length - 1
                                                    }
                                                    aria-label={t(
                                                        'website.slides.move_down',
                                                    )}
                                                    title={t(
                                                        'website.slides.move_down',
                                                    )}
                                                >
                                                    <ArrowDown aria-hidden="true" />
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                    <Form
                                        {...updateForm(slide.id)}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="is_active"
                                                    value={
                                                        slide.is_active
                                                            ? '0'
                                                            : '1'
                                                    }
                                                />
                                                <Button
                                                    type="submit"
                                                    size="icon"
                                                    variant="outline"
                                                    disabled={processing}
                                                    aria-label={t(
                                                        slide.is_active
                                                            ? 'website.slides.hide'
                                                            : 'website.slides.show',
                                                    )}
                                                    title={t(
                                                        slide.is_active
                                                            ? 'website.slides.hide'
                                                            : 'website.slides.show',
                                                    )}
                                                >
                                                    {slide.is_active ? (
                                                        <EyeOff aria-hidden="true" />
                                                    ) : (
                                                        <Eye aria-hidden="true" />
                                                    )}
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                    <Form
                                        {...destroyForm(slide.id)}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <ConfirmButton
                                                type="submit"
                                                size="sm"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                {t('website.slides.remove')}
                                            </ConfirmButton>
                                        )}
                                    </Form>
                                </div>
                            </div>

                            <details className="mt-3">
                                <summary className="text-primary cursor-pointer text-sm font-medium">
                                    {t('website.slides.edit')}
                                </summary>
                                <Form
                                    {...updateForm(slide.id)}
                                    options={{ preserveScroll: true }}
                                    resetOnSuccess
                                    className="mt-3 space-y-3"
                                >
                                    {({ processing, errors }) => (
                                        <SlideFields
                                            prefix={`slide-${slide.id}`}
                                            accept={accept}
                                            frame={frame}
                                            errors={errors}
                                            slide={slide}
                                        >
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                {processing && <Spinner />}
                                                {t('website.slides.save')}
                                            </Button>
                                        </SlideFields>
                                    )}
                                </Form>
                            </details>
                        </li>
                    ))}
                </ol>
            )}

            {slides.length < limit ? (
                <Form
                    {...storeForm}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="space-y-3"
                >
                    {({ processing, errors }) => (
                        <details className="rounded-lg border border-dashed p-4">
                            <summary className="cursor-pointer text-sm font-semibold">
                                {t('website.slides.add_title')}
                            </summary>
                            <div className="mt-3 space-y-3">
                                <SlideFields
                                    prefix="slide-new"
                                    accept={accept}
                                    frame={frame}
                                    errors={errors}
                                >
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        {t('website.slides.add')}
                                    </Button>
                                </SlideFields>
                            </div>
                        </details>
                    )}
                </Form>
            ) : (
                <p className="text-muted-foreground text-sm">
                    {t('website.slides.full', { limit: String(limit) })}
                </p>
            )}
        </SectionCard>
    );
}

/**
 * The fields of one slide: the picture (required for a new slide), the caption
 * and the link.
 */
function SlideFields({
    prefix,
    accept,
    frame,
    errors,
    slide,
    children,
}: {
    prefix: string;
    accept: string;
    frame: SlideFrame;
    errors: Record<string, string | undefined>;
    slide?: WebsiteSlide;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    // What was just chosen, shown as customers will see it.
    const [chosen, setChosen] = useState<string | null>(null);
    const [found, setFound] = useState<SlideFrame | null>(null);
    const size = { width: String(frame.width), height: String(frame.height) };

    useEffect(
        () => () => void (chosen && URL.revokeObjectURL(chosen)),
        [chosen],
    );

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-image`}>
                    {t(
                        slide
                            ? 'website.slides.replace_image'
                            : 'website.slides.image',
                        size,
                    )}
                </Label>
                {chosen && (
                    <img
                        src={chosen}
                        alt=""
                        style={frameStyle(frame)}
                        className="w-full rounded-lg border object-cover"
                        onLoad={(event) => {
                            const { naturalWidth, naturalHeight } =
                                event.currentTarget;

                            setFound({
                                width: naturalWidth,
                                height: naturalHeight,
                            });
                        }}
                    />
                )}
                <Input
                    id={`${prefix}-image`}
                    name="image"
                    type="file"
                    accept={accept}
                    required={!slide}
                    onChange={(event) => {
                        const file = event.target.files?.[0];
                        setFound(null);
                        setChosen(file ? URL.createObjectURL(file) : null);
                    }}
                />
                {found && !fits(found, frame) && (
                    <p className="text-warning text-sm" role="status">
                        {t('website.slides.wrong_size', {
                            width: String(found.width),
                            height: String(found.height),
                            want_width: size.width,
                            want_height: size.height,
                        })}
                    </p>
                )}
                <InputError message={errors.image ?? errors.website} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-title`}>
                    {t('website.slides.caption')}
                </Label>
                <Input
                    id={`${prefix}-title`}
                    name="title"
                    maxLength={160}
                    defaultValue={slide?.title ?? ''}
                    placeholder={t('placeholder.headline')}
                />
                <p className="text-muted-foreground text-xs">
                    {t('website.slides.caption_hint')}
                </p>
                <InputError message={errors.title} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor={`${prefix}-link`}>
                    {t('website.slides.link')}
                </Label>
                <Input
                    id={`${prefix}-link`}
                    name="link_url"
                    maxLength={2048}
                    defaultValue={slide?.link_url ?? ''}
                    placeholder="/category/eid"
                />
                <p className="text-muted-foreground text-xs">
                    {t('website.slides.link_hint')}
                </p>
                <InputError message={errors.link_url} />
            </div>
            {children}
        </>
    );
}

const frameStyle = (frame: SlideFrame) => ({
    aspectRatio: `${frame.width} / ${frame.height}`,
});

/** The same shape, give or take a rounding. */
const fits = (found: SlideFrame, frame: SlideFrame) =>
    Math.abs(found.width / found.height / (frame.width / frame.height) - 1) <
        0.02 && found.width >= frame.width;
