import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Pencil, Trash2 } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import ProductLabelPill from '@/components/product-label-pill';
import type { ProductLabel } from '@/components/product-label-pill';
import SectionCard from '@/components/section-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

type Draft = { name: string; background: string; color: string };

type Targets = {
    store: string;
    update: (label: string) => string;
    destroy: (label: string) => string;
};

const fresh: Draft = { name: '', background: '#0f766e', color: '#ffffff' };

/**
 * The shop's product labels (D52): the built-in ones, which can be renamed and
 * recoloured but never deleted, and the partner's own. Each is shown as the
 * storefront will draw it, with a live preview while it is edited.
 */
export default function WebsiteLabelsCard({
    labels,
    most,
    targets,
}: {
    labels: ProductLabel[];
    /** Most labels one shop may have. */
    most: number;
    targets: Targets;
}) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState<string | null>(null);

    return (
        <SectionCard
            title={t('website_home.ui.labels.title')}
            info={t('website_home.ui.labels.description')}
        >
            <ul className="divide-border divide-y rounded-lg border">
                {labels.map((label) => (
                    <li key={label.id} className="p-3">
                        {editing === label.id ? (
                            <LabelForm
                                initial={label}
                                submitLabel={t('website_home.ui.labels.save')}
                                url={targets.update(label.id)}
                                method="put"
                                onDone={() => setEditing(null)}
                                onCancel={() => setEditing(null)}
                            />
                        ) : (
                            <div className="flex flex-wrap items-center gap-3">
                                <ProductLabelPill
                                    name={label.name}
                                    background={label.background}
                                    color={label.color}
                                />
                                {label.built_in && (
                                    <Badge variant="secondary">
                                        {t('website_home.ui.labels.built_in')}
                                    </Badge>
                                )}
                                <span className="text-muted-foreground flex-1 text-xs">
                                    {t(
                                        'website_home.ui.labels.products_count',
                                        {
                                            count: String(label.products_count),
                                        },
                                    )}
                                </span>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    className="size-8"
                                    onClick={() => setEditing(label.id)}
                                    aria-label={t(
                                        'website_home.ui.labels.edit',
                                        {
                                            name: label.name,
                                        },
                                    )}
                                >
                                    <Pencil className="size-4" />
                                </Button>
                                {!label.built_in && (
                                    <ConfirmButton
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        className="size-8"
                                        aria-label={t(
                                            'website_home.ui.labels.delete',
                                            { name: label.name },
                                        )}
                                        confirm={{
                                            title: t(
                                                'website_home.ui.labels.confirm_delete_title',
                                            ),
                                            description: t(
                                                'website_home.ui.labels.confirm_delete',
                                                { name: label.name },
                                            ),
                                        }}
                                        onClick={() =>
                                            router.delete(
                                                targets.destroy(label.id),
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <Trash2 className="size-4" />
                                    </ConfirmButton>
                                )}
                            </div>
                        )}
                    </li>
                ))}
            </ul>

            <div className="mt-5 space-y-3">
                <p className="text-sm font-medium">
                    {t('website_home.ui.labels.add_title')}
                </p>
                {labels.length >= most ? (
                    <p className="text-muted-foreground text-sm">
                        {t('website_home.ui.labels.full', {
                            most: String(most),
                        })}
                    </p>
                ) : (
                    <LabelForm
                        initial={fresh}
                        submitLabel={t('website_home.ui.labels.add')}
                        url={targets.store}
                        method="post"
                        resetOnDone
                    />
                )}
            </div>
        </SectionCard>
    );
}

function LabelForm({
    initial,
    submitLabel,
    url,
    method,
    onDone,
    onCancel,
    resetOnDone = false,
}: {
    initial: Draft;
    submitLabel: string;
    url: string;
    method: 'post' | 'put';
    onDone?: () => void;
    onCancel?: () => void;
    resetOnDone?: boolean;
}) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState<Draft>({
        name: initial.name,
        background: initial.background,
        color: initial.color,
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const submit = () =>
        router[method](url, draft, {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onError: (failed) => setErrors(failed),
            onSuccess: () => {
                setErrors({});

                if (resetOnDone) {
                    setDraft(fresh);
                }

                onDone?.();
            },
        });

    const colour = (field: 'background' | 'color') => (
        <div className="space-y-1.5">
            <Label htmlFor={`label-${field}-${url}`}>
                {t(`website_home.ui.labels.${field}`)}
            </Label>
            <div className="flex items-center gap-2">
                <input
                    id={`label-${field}-${url}`}
                    type="color"
                    value={draft[field]}
                    onChange={(event) =>
                        setDraft({ ...draft, [field]: event.target.value })
                    }
                    className="border-input h-9 w-12 cursor-pointer rounded-md border bg-transparent p-1"
                />
                <Input
                    value={draft[field]}
                    maxLength={7}
                    className="w-28 font-mono"
                    aria-label={t(`website_home.ui.labels.${field}`)}
                    onChange={(event) =>
                        setDraft({ ...draft, [field]: event.target.value })
                    }
                    placeholder="#ca6330"
                />
            </div>
            <InputError message={errors[field]} />
        </div>
    );

    return (
        <form
            className="space-y-3"
            onSubmit={(event) => {
                event.preventDefault();
                submit();
            }}
        >
            <div className="flex flex-wrap items-start gap-4">
                <div className="min-w-48 flex-1 space-y-1.5">
                    <Label htmlFor={`label-name-${url}`}>
                        {t('website_home.ui.labels.name')}
                    </Label>
                    <Input
                        id={`label-name-${url}`}
                        value={draft.name}
                        maxLength={40}
                        required
                        onChange={(event) =>
                            setDraft({ ...draft, name: event.target.value })
                        }
                        placeholder={t('placeholder.label')}
                    />
                    <InputError message={errors.name} />
                </div>
                {colour('background')}
                {colour('color')}
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <span className="text-muted-foreground text-xs">
                    {t('website_home.ui.labels.preview')}
                </span>
                <ProductLabelPill
                    name={draft.name || t('website_home.ui.labels.name')}
                    background={draft.background}
                    color={draft.color}
                />
                <div className="ml-auto flex gap-2">
                    {onCancel && (
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onCancel}
                        >
                            {t('website_home.ui.labels.cancel')}
                        </Button>
                    )}
                    <Button type="submit" disabled={saving}>
                        {saving && <Spinner />}
                        {submitLabel}
                    </Button>
                </div>
            </div>
            <InputError message={errors.label} />
        </form>
    );
}
