import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';

/**
 * A sign-in email or mobile, with Verified after it once it is. On a card the
 * mark goes under a long one; in a form's box both keep to the one line, the
 * long one cut short, so every box stays the same height.
 */
export default function VerifiedValue({
    value,
    verified = true,
}: {
    value: string;
    verified?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <span className="inline-flex max-w-full min-w-0 flex-wrap items-center gap-x-2 in-data-[slot=locked-value]:flex-nowrap">
            <span
                title={value}
                className="min-w-0 in-data-[slot=locked-value]:truncate"
            >
                {value}
            </span>
            {verified && (
                <StatusPill
                    tone="success"
                    label={t('common.settings.profile.email_verified')}
                />
            )}
        </span>
    );
}
