import { CheckCircle2, ShieldCheck } from 'lucide-react';
import type { ReactNode } from 'react';
import SectionCard from '@/components/section-card';
import { useTranslation } from '@/hooks/use-translation';

/**
 * The parts a Partner's and a Vendor's KYC page share, so the two read as one
 * screen (the vendor panel looks as the partner panel does).
 */

/** Why the documents are safe to send: said once, quietly, under the heading. */
export function KycPrivacy() {
    const { t } = useTranslation();

    return (
        <p
            className="text-muted-foreground flex items-start gap-2 text-xs"
            data-test="kyc-privacy"
        >
            <ShieldCheck
                className="text-success mt-px size-4 shrink-0"
                aria-hidden="true"
            />
            <span>{t('kyc.submission.privacy')}</span>
        </p>
    );
}

/** In place of the form while the documents are with Banij's team. */
export function KycWithTeam({
    description,
    action,
}: {
    description: string;
    action?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard>
            <div
                className="mx-auto grid max-w-md justify-items-center gap-3 py-4 text-center"
                data-test="kyc-with-team"
            >
                <span className="bg-success-subtle text-success flex size-12 items-center justify-center rounded-full">
                    <CheckCircle2 className="size-6" aria-hidden="true" />
                </span>
                <h2 className="text-base font-semibold">
                    {t('kyc.submission.with_team_title')}
                </h2>
                <p className="text-muted-foreground text-sm">{description}</p>
                {action}
            </div>
        </SectionCard>
    );
}
