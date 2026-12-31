import { Form, Head } from '@inertiajs/react';
import SubmitButton from '@/components/forms/submit-button';
import MoneyAmount from '@/components/money-amount';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PackageCard from '@/components/packages/package-card';
import { OfferPrice, RegularPrice } from '@/components/packages/package-offer';
import PackageComparison, {
    type ComparisonRow,
} from '@/components/packages/package-comparison';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Money } from '@/lib/money';
import type { PackageCardFace } from '@/types';

type PackageOption = {
    slug: string;
    name: string;
    short_description: string | null;
    description?: string | null;
    fee: Money;
    activation_total: Money;
    /** The offer already in `activation_total`, with the total without it (D156). */
    offer?: {
        regular_total: Money;
        percent_off: number;
        ends_label: string | null;
    } | null;
    /** Parts of today's total besides the package itself, when there are any. */
    registration_fee?: Money | null;
    wallet_deposit?: Money | null;
    validity_days: number | null;
    required_deposit: Money;
    /** What the card says, in the partner's language (D136). */
    card: PackageCardFace;
};

/**
 * Package selection and comparison (§8.2, D136).
 *
 * One card per package, the badged one outlined, each leading with the
 * **total payable today**, not the package fee alone: the registration fee is
 * charged alongside it (§5.1), and the card says so in a line of its own.
 * Under the cards, every package side by side.
 */
export default function Packages({
    packages,
    comparison = [],
    selected_slug,
}: {
    packages: PackageOption[];
    comparison?: ComparisonRow[];
    selected_slug: string | null;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('package.choose.page_title')} />

            <PageContainer>
                <div className="mx-auto w-full max-w-3xl space-y-4 sm:space-y-6">
                    <OnboardingSteps />
                    <PageHeader title={t('package.choose.title')} />
                </div>

                {packages.length === 0 ? (
                    <p className="text-muted-foreground py-10 text-center text-sm">
                        {t('package.choose.empty')}
                    </p>
                ) : (
                    <div className="mx-auto w-full max-w-6xl space-y-6 sm:space-y-8">
                        <div
                            className={cn(
                                'grid gap-4 sm:gap-5',
                                packages.length === 2 && 'md:grid-cols-2',
                                packages.length >= 3 &&
                                    'md:grid-cols-2 lg:grid-cols-3',
                            )}
                        >
                            {packages.map((option) => (
                                <Option
                                    key={option.slug}
                                    option={option}
                                    isSelected={option.slug === selected_slug}
                                    anySelected={selected_slug !== null}
                                />
                            ))}
                        </div>

                        {packages.length > 1 && (
                            <PackageComparison
                                rows={comparison}
                                columns={packages.map((option) => ({
                                    name: option.name,
                                    highlighted:
                                        selected_slug !== null
                                            ? option.slug === selected_slug
                                            : Boolean(option.card.badge),
                                    price: (
                                        <>
                                            <MoneyAmount
                                                amount={option.activation_total}
                                                size="inherit"
                                            />
                                            {option.offer && (
                                                <RegularPrice
                                                    amount={
                                                        option.offer
                                                            .regular_total
                                                    }
                                                    className="max-sm:text-2xs block text-sm"
                                                />
                                            )}
                                        </>
                                    ),
                                    term: option.card.is_lifetime
                                        ? t('package.compare.lifetime')
                                        : t('package.compare.days', {
                                              count:
                                                  option.card.validity_days ??
                                                  0,
                                          }),
                                    action: (
                                        <ChooseButton
                                            option={option}
                                            isSelected={
                                                option.slug === selected_slug
                                            }
                                            anySelected={selected_slug !== null}
                                            label={
                                                option.slug === selected_slug
                                                    ? t(
                                                          'package.choose.continue',
                                                      )
                                                    : t(
                                                          'package.compare.choose',
                                                      )
                                            }
                                            ariaLabel={t(
                                                'package.choose.choose_this',
                                                { name: option.name },
                                            )}
                                        />
                                    ),
                                }))}
                            />
                        )}
                    </div>
                )}
            </PageContainer>
        </>
    );
}

function Option({
    option,
    isSelected,
    anySelected,
}: {
    option: PackageOption;
    isSelected: boolean;
    anySelected: boolean;
}) {
    const { t } = useTranslation();

    return (
        <PackageCard
            className="h-full"
            name={option.name}
            face={option.card}
            selected={isSelected}
            anySelected={anySelected}
            data-test={`package-${option.slug}`}
            price={
                option.offer ? (
                    <OfferPrice
                        amount={option.activation_total}
                        regular={option.offer.regular_total}
                        percent={option.offer.percent_off}
                        ends={option.offer.ends_label}
                    />
                ) : (
                    <MoneyAmount
                        amount={option.activation_total}
                        size="inherit"
                    />
                )
            }
            priceNote={
                (option.registration_fee || option.wallet_deposit) && (
                    <>
                        {option.registration_fee && (
                            <p>
                                {t('package.card.includes_registration', {
                                    fee: option.registration_fee.formatted,
                                })}
                            </p>
                        )}
                        {option.wallet_deposit && (
                            <p>
                                {t('package.card.includes_deposit', {
                                    fee: option.wallet_deposit.formatted,
                                })}
                            </p>
                        )}
                    </>
                )
            }
            footer={
                // The terms, in the admin's own words (D39 step 2).
                option.description && (
                    <p className="text-muted-foreground border-border mt-5 border-t pt-4 text-sm whitespace-pre-line">
                        {option.description}
                    </p>
                )
            }
            action={
                <ChooseButton
                    option={option}
                    isSelected={isSelected}
                    anySelected={anySelected}
                    label={
                        isSelected
                            ? t('package.choose.continue')
                            : t('package.choose.choose_this', {
                                  name: option.name,
                              })
                    }
                />
            }
        />
    );
}

/** Choosing a package, from its card or from the bottom of its column. */
function ChooseButton({
    option,
    isSelected,
    anySelected,
    label,
    ariaLabel,
}: {
    option: PackageOption;
    isSelected: boolean;
    /** Once one is chosen, only its button is filled, badge or not. */
    anySelected: boolean;
    label: string;
    /** For a short label: the package it chooses, said in full. */
    ariaLabel?: string;
}) {
    const highlighted = Boolean(option.card.badge);

    return (
        <Form action={`/packages/${option.slug}/select`} method="post">
            {({ processing }) => (
                <SubmitButton
                    processing={processing}
                    variant={
                        isSelected || (highlighted && !anySelected)
                            ? 'default'
                            : 'outline'
                    }
                    className="w-full"
                    data-tall=""
                    aria-label={ariaLabel}
                >
                    {label}
                </SubmitButton>
            )}
        </Form>
    );
}
