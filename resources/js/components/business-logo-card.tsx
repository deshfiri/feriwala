import { router } from '@inertiajs/react';
import { Building2, ImageUp, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { destroy, update } from '@/routes/profile/business-logo';

/**
 * The business's logo, shown beside its name in the partner panel. Offered
 * only to someone who may change the business (the owner by default); the
 * server checks that again, and the file's type and size.
 */
export default function BusinessLogoCard({
    businessName,
    logoUrl,
}: {
    businessName: string;
    logoUrl: string | null;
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

    return (
        <SectionCard
            title={t('common.settings.profile.logo_title')}
            description={t('common.settings.profile.logo_description', {
                business: businessName,
            })}
        >
            <div className="flex flex-wrap items-center gap-4 sm:gap-5">
                <div className="bg-surface-subtle flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-xl border">
                    {logoUrl ? (
                        <img
                            src={logoUrl}
                            alt={businessName}
                            className="size-full object-cover"
                        />
                    ) : (
                        <Building2
                            className="text-muted-foreground size-8"
                            aria-hidden
                        />
                    )}
                </div>

                <div className="grid gap-2 max-sm:min-w-0 max-sm:flex-1 max-sm:basis-40">
                    <div className="flex flex-wrap gap-2">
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
                            onClick={() => input.current?.click()}
                        >
                            {processing ? <Spinner /> : <ImageUp />}
                            {logoUrl
                                ? t('common.settings.profile.logo_change')
                                : t('common.settings.profile.logo_upload')}
                        </Button>
                        {logoUrl && (
                            <ConfirmButton
                                type="button"
                                variant="ghost"
                                size="sm"
                                disabled={processing}
                                confirm={{
                                    title: t(
                                        'common.settings.profile.logo_remove_title',
                                    ),
                                    description: t(
                                        'common.settings.profile.logo_remove_description',
                                    ),
                                    confirmLabel: t(
                                        'common.settings.profile.photo_remove',
                                    ),
                                }}
                                onClick={() =>
                                    router.delete(destroy().url, {
                                        preserveScroll: true,
                                    })
                                }
                            >
                                <Trash2 />
                                {t('common.settings.profile.photo_remove')}
                            </ConfirmButton>
                        )}
                    </div>
                    <p className="text-muted-foreground text-xs">
                        {t('common.settings.profile.logo_help')}
                    </p>
                    <InputError message={error} />
                </div>
            </div>
        </SectionCard>
    );
}
