import { ImagePlus } from '@/components/icons';
import EditCard, { EditForm } from '@/components/edit-card';
import type { SummaryItem } from '@/components/edit-card';
import { Form } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

type Props = {
    asset: 'logo' | 'banner' | 'favicon';
    websiteName: string;
    url: string | null;
    limits: { max_bytes: number; accepted: string[] };
    /** Where the file is posted. Partner and admin each have their own route. */
    uploadForm: FormTarget;
    removeForm: FormTarget;
    /** More about this picture, under it. */
    children?: ReactNode;
    /** What `children` saves, shown with the picture. */
    summary?: SummaryItem[];
};

/**
 * A storefront's logo or banner: the current image, an upload, and a remove.
 *
 * Shared by the partner's Website settings and the admin's website page, so both
 * show the same thing; each supplies its own routes and the server authorises
 * them separately (§16.3).
 */
export default function WebsiteImageCard({
    asset,
    websiteName,
    url,
    limits,
    uploadForm,
    removeForm,
    children,
    summary = [],
}: Props) {
    const { t } = useTranslation();
    // What was just chosen, shown before it is uploaded.
    const [chosen, setChosen] = useState<string | null>(null);

    useEffect(
        () => () => void (chosen && URL.revokeObjectURL(chosen)),
        [chosen],
    );

    const shown = chosen ?? url;

    const preview = (
        <div className="bg-surface-subtle grid h-36 place-items-center overflow-hidden rounded-lg border border-dashed p-3">
            {shown ? (
                <img
                    src={shown}
                    alt={t(`website.settings.${asset}_alt`, {
                        website: websiteName,
                    })}
                    className="max-h-28 max-w-full object-contain"
                />
            ) : (
                <span className="text-muted-foreground flex flex-col items-center gap-1.5 text-sm">
                    <ImagePlus aria-hidden="true" className="size-7" />
                    {t('website.design.no_picture')}
                </span>
            )}
        </div>
    );

    return (
        <EditCard
            title={t(`website.settings.${asset}`)}
            summary={[{ value: preview, wide: true }, ...summary]}
            description={t('website.settings.image_hint', {
                size: String(Math.round(limits.max_bytes / 1024 / 1024)),
            })}
        >
            <div className="mb-4">{preview}</div>

            <EditForm
                {...uploadForm}
                options={{ preserveScroll: true }}
                resetOnSuccess
                onSuccess={() => setChosen(null)}
                className="space-y-2"
            >
                {({ processing, errors }) => (
                    <>
                        <Label htmlFor={`website-${asset}`}>
                            {t('website.settings.choose_file')}
                        </Label>
                        <div className="flex flex-wrap gap-2">
                            <Input
                                id={`website-${asset}`}
                                name="image"
                                type="file"
                                accept={limits.accepted.join(',')}
                                required
                                className="min-w-0 flex-1 basis-48"
                                onChange={(event) => {
                                    const file = event.target.files?.[0];
                                    setChosen(
                                        file ? URL.createObjectURL(file) : null,
                                    );
                                }}
                            />
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                {t('website.settings.upload')}
                            </Button>
                        </div>
                        <InputError message={errors.image ?? errors.website} />
                    </>
                )}
            </EditForm>

            {url && (
                <Form
                    {...removeForm}
                    options={{ preserveScroll: true }}
                    className="mt-3"
                >
                    {({ processing }) => (
                        <ConfirmButton
                            type="submit"
                            size="sm"
                            variant="outline"
                            disabled={processing}
                        >
                            {t('website.settings.remove')}
                        </ConfirmButton>
                    )}
                </Form>
            )}

            {children && <div className="mt-5 border-t pt-5">{children}</div>}
        </EditCard>
    );
}
