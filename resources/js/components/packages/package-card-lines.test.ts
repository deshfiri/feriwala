import { describe, expect, it } from 'vitest';
import { translatorOf } from '@/hooks/use-translation';
import { automaticCardLines } from './package-card-lines';

/*
 * The editor's preview works a card's lines out the way the server does
 * (App\Domain\Package\PackageCard, D136): the same lines, from the same
 * settings, as PackageBuilderTest expects of the server.
 */
const t = translatorOf({
    package: {
        card: {
            auto: {
                wholesale:
                    'Wholesale Buying: buy from Banij at wholesale prices',
                partner_selling:
                    'Partner Selling: Banij packs and delivers every order',
                websites:
                    '{1} Your own website, set up by Banij|[2,*] :count websites, set up by Banij',
                websites_unlimited: 'Unlimited websites, set up by Banij',
                domain_hosting: 'Domain and hosting free for :length',
                domain_hosting_forever:
                    'Domain and hosting free, with no end date',
                domain: 'Domain free for :length',
                domain_forever: 'Domain free, with no end date',
                hosting: 'Hosting free for :length',
                hosting_forever: 'Hosting free, with no end date',
                products: '{1} Sell 1 product|[2,*] Sell up to :count products',
                products_unlimited: 'Sell unlimited products',
                logins: '{1} 1 staff login|[2,*] :count staff logins',
                logins_unlimited: 'Unlimited staff logins',
                content_library:
                    'Free product content: promotional photos and videos',
                premium_support: 'Premium support',
                one_to_one_support: 'One-to-one support',
                dedicated_consultant: 'A dedicated business consultant',
                ad_budget: ':amount ad budget to promote your business',
                years: '{1} 1 year|[2,*] :count years',
                months: '{1} 1 month|[2,*] :count months',
            },
        },
    },
});

describe('automaticCardLines', () => {
    it('says what Banij does for them, the ad budget in dollars', () => {
        expect(
            automaticCardLines(
                {
                    wholesale_enabled: '0',
                    staff_limit: '0',
                    content_library: '1',
                    premium_support: '1',
                    one_to_one_support: '1',
                    dedicated_consultant: '1',
                    ad_budget_usd: '1500',
                },
                t,
            ),
        ).toEqual([
            'Free product content: promotional photos and videos',
            'Premium support',
            'One-to-one support',
            'A dedicated business consultant',
            '$1,500 ad budget to promote your business',
        ]);
    });

    it('gives the lines the server gives for the same settings', () => {
        expect(
            automaticCardLines(
                {
                    wholesale_enabled: '1',
                    partner_selling_enabled: '1',
                    dedicated_website: '1',
                    website_limit: '2',
                    domain_included: '1',
                    domain_validity_months: '24',
                    hosting_included: '1',
                    hosting_validity_months: '24',
                    product_publish_limit: 'unlimited',
                    staff_limit: '2',
                },
                t,
            ),
        ).toEqual([
            'Wholesale Buying: buy from Banij at wholesale prices',
            '2 websites, set up by Banij',
            'Domain and hosting free for 2 years',
            'Partner Selling: Banij packs and delivers every order',
            'Sell unlimited products',
            '2 staff logins',
        ]);
    });

    it('says nothing about staff for a package with none, nor about a website it lacks', () => {
        expect(
            automaticCardLines(
                {
                    wholesale_enabled: '1',
                    partner_selling_enabled: '0',
                    dedicated_website: '0',
                    staff_limit: '0',
                },
                t,
            ),
        ).toEqual(['Wholesale Buying: buy from Banij at wholesale prices']);
    });

    it('splits domain and hosting when they run for different times', () => {
        expect(
            automaticCardLines(
                {
                    dedicated_website: '1',
                    website_limit: '1',
                    domain_included: '1',
                    domain_validity_months: '12',
                    hosting_included: '1',
                    hosting_validity_months: '6',
                    staff_limit: 'unlimited',
                },
                t,
            ),
        ).toEqual([
            'Your own website, set up by Banij',
            'Domain free for 1 year',
            'Hosting free for 6 months',
            'Unlimited staff logins',
        ]);
    });
});
