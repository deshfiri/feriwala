import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Building2, ImageUp, Trash2 } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { destroy, update } from '@/routes/profile/business-logo';

/**
 * The business's logo, shown beside its name in the partner panel, as the
 * business card on the profile page draws it: the picture at the start of the
 * card's title row and, for someone who may change the business (the owner by
 * default), Change and Remove at its end. The server checks that again, and
 * the file's type and size.
 */
export function useBusinessLogo({
    businessName,
    logoUrl,
    editable,
}: {
    businessName: string;
    logoUrl: string | null;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement>(null);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const upload = (file: File) => {
        setError(undefined);
        router.post(
            update().url,
            { logo: file },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => {
                    setProcessing(false);

                    if (input.current) {
                        input.current.value = '';
                    }
                },
                onError: (errors) => setError(errors.logo),
            },
        );
    };

    const tile = (
        <div className="bg-surface-subtle flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-xl border">
            {logoUrl ? (
                <img
                    src={logoUrl}
                    alt={businessName}
                    className="size-full object-cover"
                />
            ) : (
                <Building2
                    className="text-muted-foreground size-5"
                    aria-hidden
                />
            )}
        </div>
    );

    const actions = editable ? (
        <>
            <input
                ref={input}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="sr-only"
                tabIndex={-1}
                aria-hidden="true"
                onChange={(event) => {
                    const file = event.target.files?.[0];

                    if (file) {
                        upload(file);
                    }
                }}
            />
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={processing}
                title={t('common.settings.profile.logo_help')}
                onClick={() => input.current?.click()}
            >
                {processing ? <Spinner /> : <ImageUp />}
                {/* Only the picture on a phone, so the name keeps its row. */}
                <span className="max-sm:sr-only">
                    {logoUrl
                        ? t('common.settings.profile.logo_change')
                        : t('common.settings.profile.logo_upload')}
                </span>
            </Button>
            {logoUrl && (
                <ConfirmButton
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={processing}
                    aria-label={t('common.settings.profile.logo_remove_title')}
                    confirm={{
                        title: t('common.settings.profile.logo_remove_title'),
                        description: t(
                            'common.settings.profile.logo_remove_description',
                        ),
                        confirmLabel: t('common.settings.profile.photo_remove'),
                    }}
                    onClick={() =>
                        router.delete(destroy().url, {
                            preserveScroll: true,
                        })
                    }
                >
                    <Trash2 />
                </ConfirmButton>
            )}
        </>
    ) : null;

    const errorLine = error ? <InputError message={error} /> : null;

    return { tile, actions, errorLine };
}
