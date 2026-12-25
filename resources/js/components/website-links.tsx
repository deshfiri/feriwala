import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from '@/hooks/use-translation';

export type WebsiteLink = {
    /** The address it is reached at, as shown. */
    address: string;
    /** Where it opens: its page in the panel, or the site itself; null for text only. */
    url: string | null;
    /** A site outside Banij (a vendor's own), opened in a new tab. */
    external?: boolean;
};

/**
 * A business's websites (D130): the first as a link, the rest behind
 * "+N more", opened in place. A partner's open their page in the panel.
 */
export default function WebsiteLinks({
    websites,
}: {
    websites: WebsiteLink[];
}) {
    const { t } = useTranslation();
    const [all, setAll] = useState(false);

    if (websites.length === 0) {
        return (
            <span className="text-muted-foreground">
                {t('account.profile_edit.not_provided')}
            </span>
        );
    }

    const className = 'text-brand break-all underline-offset-4 hover:underline';
    const link = (website: WebsiteLink) =>
        website.url === null ? (
            <span key={website.address} className="break-all">
                {website.address}
            </span>
        ) : website.external ? (
            <a
                key={website.address}
                href={website.url}
                target="_blank"
                rel="noopener noreferrer"
                className={className}
            >
                {website.address}
            </a>
        ) : (
            <Link
                key={website.address}
                href={website.url}
                className={className}
            >
                {website.address}
            </Link>
        );
    const shown = all ? websites : websites.slice(0, 1);
    const more = websites.length - 1;

    return (
        <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
            {shown.map(link)}
            {!all && more > 0 && (
                <button
                    type="button"
                    onClick={() => setAll(true)}
                    className="text-muted-foreground hover:text-foreground text-sm font-medium"
                    data-test="website-more"
                >
                    {t('account.profile_edit.more', { count: more })}
                </button>
            )}
        </span>
    );
}
