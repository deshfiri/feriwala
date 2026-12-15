import { router, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Building2,
    Camera,
    CalendarDays,
    Mail,
    ShieldCheck,
    Trash2,
} from 'lucide-react';
import { useRef, useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useInitials } from '@/hooks/use-initials';
import { useTranslation } from '@/hooks/use-translation';
import { destroy, update } from '@/routes/profile/photo';
import type { AccountContext } from '@/types';

export type ProfileIdentity = {
    platform_role: string | null;
    member_since: string | null;
    email_verified: boolean;
};

/**
 * The top of the profile page: who this is, at a glance. The photo (or
 * initials) with a camera button to change it, the name and email, and the
 * facts that place them — their role, their business, whether their email is
 * confirmed, how long they have been here. A new photo is sent as soon as it
 * is picked; the server checks its type and size.
 */
export default function ProfilePhotoCard({
    name,
    email,
    avatar,
    identity,
}: {
    name: string;
    email: string;
    avatar?: string | null;
    identity: ProfileIdentity;
}) {
    const { t, locale } = useTranslation();
    const { account } = usePage<{ account: AccountContext | null }>().props;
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

    const facts = [
        identity.platform_role && {
            icon: ShieldCheck,
            text: identity.platform_role,
        },
        account && {
            icon: Building2,
            text: `${account.name} · ${account.roleLabel}`,
        },
        identity.member_since && {
            icon: CalendarDays,
            text: t('common.settings.profile.member_since', {
                date: new Date(identity.member_since).toLocaleDateString(
                    locale,
                    {
                        month: 'long',
                        year: 'numeric',
                    },
                ),
            }),
        },
    ].filter(Boolean) as { icon: typeof Mail; text: string }[];

    return (
        <section
            aria-label={t('common.settings.profile.photo_title')}
            className="bg-card text-card-foreground overflow-hidden rounded-xl border shadow-sm"
        >
            {/* A quiet band in the brand tint, so the photo sits on something. */}
            <div aria-hidden="true" className="bg-brand-subtle h-20" />

            <div className="flex flex-col gap-4 px-4 pb-4 sm:flex-row sm:items-end sm:gap-5 sm:px-6 sm:pb-6">
                <div className="relative -mt-12 w-fit shrink-0">
                    <Avatar className="ring-card size-24 overflow-hidden rounded-full ring-4">
                        {avatar && (
                            <AvatarImage
                                src={avatar}
                                alt={name}
                                className="object-cover"
                            />
                        )}
                        <AvatarFallback className="bg-brand text-brand-foreground rounded-full text-2xl font-semibold">
                            {getInitials(name)}
                        </AvatarFallback>
                    </Avatar>
                    <button
                        type="button"
                        onClick={choose}
                        disabled={processing}
                        className="bg-background text-foreground hover:bg-accent focus-visible:ring-ring absolute end-0 bottom-0 flex size-8 items-center justify-center rounded-full border shadow-sm transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:opacity-60"
                        aria-label={
                            avatar
                                ? t('common.settings.profile.photo_change')
                                : t('common.settings.profile.photo_upload')
                        }
                        title={
                            avatar
                                ? t('common.settings.profile.photo_change')
                                : t('common.settings.profile.photo_upload')
                        }
                    >
                        {processing ? (
                            <Spinner className="size-4" />
                        ) : (
                            <Camera className="size-4" aria-hidden />
                        )}
                    </button>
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
                </div>

                <div className="min-w-0 flex-1 space-y-2">
                    <div>
                        <h2 className="truncate text-xl font-semibold tracking-tight">
                            {name}
                        </h2>
                        <p className="text-muted-foreground flex items-center gap-1.5 text-sm">
                            <Mail className="size-3.5 shrink-0" aria-hidden />
                            <span className="truncate">{email}</span>
                            {identity.email_verified && (
                                <span
                                    className="text-success inline-flex items-center gap-1 text-xs font-medium"
                                    title={t(
                                        'common.settings.profile.email_verified',
                                    )}
                                >
                                    <BadgeCheck
                                        className="size-3.5"
                                        aria-hidden
                                    />
                                    {t(
                                        'common.settings.profile.email_verified',
                                    )}
                                </span>
                            )}
                        </p>
                    </div>

                    {facts.length > 0 && (
                        <ul className="text-muted-foreground flex flex-wrap gap-x-4 gap-y-1 text-xs">
                            {facts.map((fact) => (
                                <li
                                    key={fact.text}
                                    className="inline-flex items-center gap-1.5"
                                >
                                    <fact.icon
                                        className="size-3.5"
                                        aria-hidden
                                    />
                                    {fact.text}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>

                <div className="flex flex-wrap gap-2 max-sm:*:flex-1 sm:justify-end">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={choose}
                        disabled={processing}
                    >
                        <Camera />
                        {avatar
                            ? t('common.settings.profile.photo_change')
                            : t('common.settings.profile.photo_upload')}
                    </Button>
                    {avatar && (
                        <ConfirmButton
                            type="button"
                            variant="ghost"
                            size="sm"
                            disabled={processing}
                            confirm={{
                                title: t(
                                    'common.settings.profile.photo_remove_title',
                                ),
                                description: t(
                                    'common.settings.profile.photo_remove_description',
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
            </div>

            <div className="border-t px-4 py-3 sm:px-6">
                <p className="text-muted-foreground text-xs">
                    {t('common.settings.profile.photo_help')}
                </p>
                <InputError message={error} />
            </div>
        </section>
    );
}
