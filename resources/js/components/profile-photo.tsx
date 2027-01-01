import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Camera, Trash2 } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useInitials } from '@/hooks/use-initials';
import { useTranslation } from '@/hooks/use-translation';
import { destroy, update } from '@/routes/profile/photo';

export type ProfileIdentity = {
    platform_role: string | null;
    member_since: string | null;
    email_verified: boolean;
    /** The mobile they sign in with. */
    mobile: string | null;
    mobile_verified: boolean;
};

/**
 * The signed-in person's photo as the Your details card draws it (Settings,
 * 2026-12-27): the picture (or initials) at the start of the card's title
 * row, and Upload or Change, with Remove, at its end, beside Edit. A new
 * photo is sent as soon as it is picked; the server checks its type and size
 * and says so if the picture will not do.
 */
export function useProfilePhoto({
    name,
    avatar,
}: {
    name: string;
    avatar?: string | null;
}) {
    const { t } = useTranslation();
    const getInitials = useInitials();
    const input = useRef<HTMLInputElement>(null);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const choose = () => input.current?.click();

    const upload = (file: File) => {
        setError(undefined);
        router.post(
            update().url,
            { photo: file },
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
                onError: (errors) => setError(errors.photo),
            },
        );
    };

    const label = avatar
        ? t('common.settings.profile.photo_change')
        : t('common.settings.profile.photo_upload');

    const tile = (
        <Avatar className="size-12 overflow-hidden rounded-full">
            {avatar && (
                <AvatarImage src={avatar} alt={name} className="object-cover" />
            )}
            <AvatarFallback className="bg-brand text-brand-foreground rounded-full text-base font-semibold">
                {getInitials(name)}
            </AvatarFallback>
        </Avatar>
    );

    const actions = (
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
                onClick={choose}
                disabled={processing}
                title={t('common.settings.profile.photo_help')}
                aria-label={label}
                data-test="change-photo"
            >
                {processing ? <Spinner /> : <Camera />}
                {/* Only the picture on a phone, so the title keeps its row. */}
                <span className="max-sm:sr-only">{label}</span>
            </Button>
            {avatar && (
                <ConfirmButton
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={processing}
                    aria-label={t('common.settings.profile.photo_remove')}
                    confirm={{
                        title: t('common.settings.profile.photo_remove_title'),
                        description: t(
                            'common.settings.profile.photo_remove_description',
                        ),
                        confirmLabel: t('common.settings.profile.photo_remove'),
                    }}
                    onClick={() =>
                        router.delete(destroy().url, { preserveScroll: true })
                    }
                >
                    <Trash2 />
                </ConfirmButton>
            )}
        </>
    );

    const errorLine = error ? <InputError message={error} /> : null;

    return { tile, actions, errorLine };
}
