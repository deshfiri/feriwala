/**
 * The lines a card shows when none are written (D136), worked out from what
 * the package allows, for the editor's preview while it is being changed.
 *
 * The same rules and the same lines as `App\Domain\Package\PackageCard`, which
 * is what partners are shown; `package-card-lines.test.ts` holds the two to
 * the same answers.
 */

/** A setting as the editor holds it: '1'/'0', a whole number, '' or 'unlimited'. */
export type EditorFeatures = Record<string, string>;

type Translate = (
    key: string,
    replace?: Record<string, string | number>,
) => string;

const on = (features: EditorFeatures, key: string) => features[key] === '1';

/** Null when unlimited; otherwise the whole number, blank reading as 0. */
const limit = (features: EditorFeatures, key: string): number | null =>
    features[key] === 'unlimited' ? null : Number(features[key] || 0);

export function automaticCardLines(
    features: EditorFeatures,
    t: Translate,
): string[] {
    const lines: string[] = [];

    if (on(features, 'wholesale_enabled')) {
        lines.push(t('package.card.auto.wholesale'));
    }

    if (on(features, 'dedicated_website')) {
        const websites = limit(features, 'website_limit');

        lines.push(
            websites === null
                ? t('package.card.auto.websites_unlimited')
                : t('package.card.auto.websites', { count: websites }),
        );

        const domain = on(features, 'domain_included');
        const hosting = on(features, 'hosting_included');
        const domainMonths = limit(features, 'domain_validity_months');
        const hostingMonths = limit(features, 'hosting_validity_months');

        if (domain && hosting && domainMonths === hostingMonths) {
            lines.push(
                freeFor('package.card.auto.domain_hosting', domainMonths, t),
            );
        } else {
            if (domain) {
                lines.push(
                    freeFor('package.card.auto.domain', domainMonths, t),
                );
            }

            if (hosting) {
                lines.push(
                    freeFor('package.card.auto.hosting', hostingMonths, t),
                );
            }
        }
    }

    if (on(features, 'partner_selling_enabled')) {
        lines.push(t('package.card.auto.partner_selling'));

        const products = limit(features, 'product_publish_limit');

        if (products === null) {
            lines.push(t('package.card.auto.products_unlimited'));
        } else if (products > 0) {
            lines.push(t('package.card.auto.products', { count: products }));
        }
    }

    // Staff logins, the owner's own not counted: the owner always has one,
    // so a package with no staff says nothing.
    const staff = limit(features, 'staff_limit');

    if (staff === null) {
        lines.push(t('package.card.auto.logins_unlimited'));
    } else if (staff > 0) {
        lines.push(t('package.card.auto.logins', { count: staff }));
    }

    if (on(features, 'content_library')) {
        lines.push(t('package.card.auto.content_library'));
    }

    for (const key of [
        'premium_support',
        'one_to_one_support',
        'dedicated_consultant',
    ]) {
        if (on(features, key)) {
            lines.push(t(`package.card.auto.${key}`));
        }
    }

    const budget = limit(features, 'ad_budget_usd') ?? 0;

    if (budget > 0) {
        lines.push(
            t('package.card.auto.ad_budget', { amount: dollars(budget) }),
        );
    }

    return lines;
}

/** Whole US dollars with their thousands marked: "$200", "$1,500". */
function dollars(whole: number): string {
    return `$${String(Math.trunc(whole)).replace(/\B(?=(\d{3})+(?!\d))/g, ',')}`;
}

function freeFor(key: string, months: number | null, t: Translate): string {
    if (months === null) {
        return t(`${key}_forever`);
    }

    const length =
        months % 12 === 0
            ? t('package.card.auto.years', { count: months / 12 })
            : t('package.card.auto.months', { count: months });

    return t(key, { length });
}
