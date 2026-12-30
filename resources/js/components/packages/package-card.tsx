import type { ReactNode } from 'react';
import { Check, Sparkles } from '@/components/icons';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { PackageCardFace } from '@/types';

/**
 * One package's card, the same wherever a partner chooses one (D136): on the
 * package step of setting up, on Change your package, and as the preview in
 * the editor.
 *
 * Banij's own panel (SectionCard): the name in its title bar with the badge
 * ("Best value") as a tag beside it and the short line under it; then the
 * price with how long it lasts said in words ("One-time payment · yours for
 * life"), the button, and what the package gives, one plain line each. A
 * badged card is outlined in the brand colour.
 *
 * Nothing is worked out here: the price arrives rendered and the lines arrive
 * written, in the partner's language.
 */
export default function PackageCard({
    name,
    face,
    price,
    priceNote,
    action,
    footer,
    selected = false,
    anySelected = false,
    className,
    'data-test': dataTest,
}: {
    name: string;
    face: PackageCardFace;
    /** The figure, already rendered (a MoneyAmount). */
    price: ReactNode;
    /** What the figure is made of, under "One-time payment". */
    priceNote?: ReactNode;
    /** The button. */
    action?: ReactNode;
    /** Anything after the lines, such as the package's terms. */
    footer?: ReactNode;
    /** The package this partner has already chosen. */
    selected?: boolean;
    /**
     * Whether any package is chosen: then only the chosen card is outlined,
     * so two cards never look picked at once. The badge stays.
     */
    anySelected?: boolean;
    className?: string;
    'data-test'?: string;
}) {
    const { t } = useTranslation();
    const highlighted = face.badge !== null && face.badge !== '';

    return (
        <div
            data-test={dataTest}
            data-highlighted={highlighted || undefined}
            className={cn('flex min-w-0 flex-col', className)}
        >
            <SectionCard
                title={name}
                badge={
                    highlighted || selected ? (
                        <span className="inline-flex flex-wrap gap-1.5">
                            {highlighted && (
                                <StatusPill
                                    tone="info"
                                    icon={Sparkles}
                                    label={face.badge ?? ''}
                                    className="border-brand/25 bg-brand-subtle text-brand"
                                />
                            )}
                            {selected && (
                                <StatusPill
                                    tone="success"
                                    label={t('package.choose.chosen')}
                                />
                            )}
                        </span>
                    ) : undefined
                }
                className={cn(
                    'flex-1',
                    (selected || (highlighted && !anySelected)) &&
                        'border-brand ring-brand ring-1',
                )}
                contentClassName="flex flex-1 flex-col"
            >
                {face.short_description && (
                    // Two lines' room beside other cards, so prices line up.
                    <p className="text-muted-foreground mb-4 text-sm md:min-h-[2lh]">
                        {face.short_description}
                    </p>
                )}

                <div>
                    <div className="text-3xl font-semibold tracking-tight tabular-nums">
                        {price}
                    </div>
                    <p className="mt-1 text-sm font-medium">
                        {face.is_lifetime
                            ? t('package.card.lifetime')
                            : t('package.card.term', {
                                  days: face.validity_days ?? 0,
                              })}
                    </p>
                    {priceNote && (
                        <div className="text-muted-foreground mt-1 space-y-0.5 text-sm">
                            {priceNote}
                        </div>
                    )}
                </div>

                {action && <div className="mt-4">{action}</div>}

                {face.lines.length > 0 && (
                    <div className="border-border mt-5 flex-1 border-t pt-4">
                        <p className="text-sm font-semibold">
                            {face.builds_on
                                ? t('package.card.everything_in', {
                                      name: face.builds_on,
                                  })
                                : t('package.card.what_you_get')}
                        </p>
                        <ul
                            className="mt-3 space-y-2"
                            data-test="package-lines"
                        >
                            {face.lines.map((line, index) => (
                                <li
                                    key={index}
                                    className="flex items-start gap-2 text-sm"
                                >
                                    <Check
                                        aria-hidden="true"
                                        className="text-brand mt-0.5 size-4 shrink-0"
                                        strokeWidth={2.5}
                                    />
                                    <span>{line}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {footer}
            </SectionCard>
        </div>
    );
}
