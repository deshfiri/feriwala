import { Link } from '@inertiajs/react';
import { Lock } from '@/components/icons';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { index as changePackage } from '@/routes/subscription/change';

/**
 * A part of Banij the account's package does not include (D136): locked, in
 * the same place and look as a restricted section, with the way to a bigger
 * package instead of the feature.
 */
export default function PackageNotIncluded({
    feature,
    className,
}: {
    /** What is not included, as a key of package.not_included.names. */
    feature: string;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <div data-test="package-not-included" data-feature={feature}>
            <EmptyState
                icon={Lock}
                title={t('package.not_included.title')}
                description={t('package.not_included.body', {
                    feature: t(`package.not_included.names.${feature}`),
                })}
                action={
                    <Button asChild>
                        <Link href={changePackage()}>
                            {t('package.not_included.action')}
                        </Link>
                    </Button>
                }
                className={className ?? 'bg-card rounded-xl border shadow-sm'}
            />
        </div>
    );
}
