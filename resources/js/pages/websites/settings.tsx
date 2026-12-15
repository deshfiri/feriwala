import EditCard, { EditForm } from '@/components/edit-card';
import type { SummaryItem } from '@/components/edit-card';
import RichTextEditor, { RICH_TEXT } from '@/components/forms/rich-text-editor';
import { Head, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import FormField from '@/components/forms/form-field';
import InputError from '@/components/input-error';
import PageHeader from '@/components/page-header';
import WebsiteImageCard from '@/components/website-image-card';
import WebsiteWorkspace from '@/components/website-workspace';
import WebsiteSlidesCard from '@/components/website-slides-card';
import WebsiteHomeSectionsCard from '@/components/website-home-sections-card';
import type {
    HomeProductChoice,
    HomeSettings,
} from '@/components/website-home-sections-card';
import WebsiteLabelsCard from '@/components/website-labels-card';
import WebsiteNotificationsCard from '@/components/messaging/website-notifications-card';
import type { ReactNode } from 'react';
import type { WebsiteNotifications } from '@/components/messaging/website-notifications-card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { Money } from '@/lib/money';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { SETTINGS_SECTIONS, useSection } from '@/lib/website-sections';
import AdminWebsiteHomeController from '@/actions/App/Http/Controllers/Admin/WebsiteHomeController';
import AdminWebsiteSettingsController from '@/actions/App/Http/Controllers/Admin/WebsiteSettingsController';
import WebsiteHomeController from '@/actions/App/Http/Controllers/Erp/WebsiteHomeController';
import WebsiteSettingsController from '@/actions/App/Http/Controllers/Erp/WebsiteSettingsController';
import { index as adminWebsitesIndex } from '@/routes/admin/websites';
import { go as manageWebsiteGo } from '@/routes/websites';
import type { WebsiteDetail } from '@/types/website';

type Props = {
    /**
     * Whose screen this is. A platform administrator editing a partner's
     * storefront gets the same page, posting to the admin routes; the default
     * is the partner's own.
     */
    scope?: 'partner' | 'admin';
    website: WebsiteDetail;
    themes: { value: string; label: string }[];
    /** The social networks a link can be given for, in display order. */
    social_networks?: string[];
    image_limits: { max_bytes: number; accepted: string[] };
    /** The home page's sections and the product labels (D52). */
    home?: HomeSettings;
    /** The last product search for a home page section, when there was one. */
    home_product_matches?: HomeProductChoice[];
    /** How many pictures the home page slider holds at most. */
    slide_limit?: number;
    slide_size?: { width: number; height: number };
    /** What the shop tells its customers by email and SMS (D42). */
    customer_notifications?: WebsiteNotifications;
    /** Online payment at this shop's checkout (D41). */
    online_payment?: {
        enabled: boolean;
        /** Banij can take an online payment at all right now. */
        available: boolean;
    };
    /** Who covers the payment gateway fee on online orders (D54), and its rate. */
    gateway_fee?: {
        customer_pays: boolean;
        percent: string;
        /** A ৳1,000 order both ways, worked out by the server at the current rate. */
        example: {
            amount: Money;
            partner_pays: { customer: Money; partner: Money };
            customer_pays: { customer: Money; partner: Money };
        };
    };
    sms_verification: {
        enabled: boolean;
        locked: boolean;
        effective: boolean;
        /** Banij has switched the code off for every storefront. */
        disabled_by_platform?: boolean;
    };
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Managing a storefront from the ERP (§16.3, P5-12).
 *
 * Information, branding, contact details and the theme — the list §16.3 gives —
 * in six small parts, one shown at a time (`?section=`).
 * There is deliberately **no way to create a product here**: products come from
 * the central catalogue and are selected, never authored by a partner (§12,
 * P5-14).
 */
export default function WebsiteSettings({
    scope = 'partner',
    website,
    themes,
    social_networks: socialNetworks = [],
    image_limits: imageLimits,
    slide_limit: slideLimit = 10,
    slide_size: slideSize = { width: 1280, height: 400 },
    customer_notifications: notifications,
    online_payment: onlinePayment,
    gateway_fee: gatewayFee,
    sms_verification: smsVerification,
    home,
    home_product_matches: homeProductMatches,
}: Props) {
    const { t } = useTranslation();
    const admin = scope === 'admin';
    const section = useSection(SETTINGS_SECTIONS);
    const settings = admin
        ? AdminWebsiteSettingsController
        : WebsiteSettingsController;
    const homeActions = admin
        ? AdminWebsiteHomeController
        : WebsiteHomeController;

    if (admin) {
        setLayoutProps({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: adminWebsitesIndex() },
            ],
        });
    }

    const imageCard = (
        asset: 'logo' | 'banner' | 'favicon',
        more?: ReactNode,
        summary?: SummaryItem[],
    ) => (
        <WebsiteImageCard
            key={asset}
            asset={asset}
            websiteName={website.name}
            summary={summary}
            url={
                asset === 'logo'
                    ? website.logo_url
                    : asset === 'banner'
                      ? website.banner_url
                      : (website.favicon_url ?? null)
            }
            limits={imageLimits}
            uploadForm={settings.updateImage.form({
                website: website.id,
                asset,
            })}
            removeForm={settings.destroyImage.form({
                website: website.id,
                asset,
            })}
        >
            {more}
        </WebsiteImageCard>
    );

    return (
        <>
            <Head title={t(`website.menu.${section}`)} />

            <WebsiteWorkspace website={website} scope={scope} current={section}>
                <PageHeader
                    title={t(`website.menu.${section}`)}
                    description={t(
                        section === 'design'
                            ? 'website.design.subtitle'
                            : `website.pages.${section}`,
                    )}
                />

                {section === 'design' && (
                    <>
                        <div className="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
                            {imageCard('logo')}
                            {imageCard('favicon')}
                        </div>

                        <EditCard
                            title={t('website.design.colours')}
                            summary={[
                                {
                                    label: t('website.settings.theme'),
                                    value: themes.find(
                                        (choice) =>
                                            choice.value === website.theme,
                                    )?.label,
                                },
                                {
                                    label: t('website.settings.primary'),
                                    value: (
                                        <Swatch
                                            colour={website.primary_color}
                                        />
                                    ),
                                },
                                {
                                    label: t('website.settings.secondary'),
                                    value: (
                                        <Swatch
                                            colour={website.secondary_color}
                                        />
                                    ),
                                },
                            ]}
                        >
                            <EditForm
                                {...settings.update.form(website.id)}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <KeepTheRest
                                            website={website}
                                            shown={[
                                                'theme',
                                                'primary_color',
                                                'secondary_color',
                                            ]}
                                            errors={errors}
                                        />
                                        <DesignFields
                                            key={`${website.theme}${website.primary_color}${website.secondary_color}`}
                                            website={website}
                                            themes={themes}
                                            errors={errors}
                                        />
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing && <Spinner />}
                                            {t('website.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                    </>
                )}

                {section === 'home' && (
                    <>
                        {home && (
                            <>
                                <WebsiteHomeSectionsCard
                                    home={home}
                                    matches={homeProductMatches}
                                    saveUrl={homeActions.updateSections.url(
                                        website.id,
                                    )}
                                />
                                <WebsiteLabelsCard
                                    labels={home.labels}
                                    most={home.label_limits.most}
                                    targets={{
                                        store: homeActions.storeLabel.url(
                                            website.id,
                                        ),
                                        update: (label) =>
                                            homeActions.updateLabel.url({
                                                website: website.id,
                                                label,
                                            }),
                                        destroy: (label) =>
                                            homeActions.destroyLabel.url({
                                                website: website.id,
                                                label,
                                            }),
                                    }}
                                />
                            </>
                        )}
                        <WebsiteSlidesCard
                            slides={website.slides ?? []}
                            limit={slideLimit}
                            frame={slideSize}
                            limits={imageLimits}
                            storeForm={settings.storeSlide.form(website.id)}
                            reorderForm={settings.reorderSlides.form(
                                website.id,
                            )}
                            updateForm={(slide) =>
                                settings.updateSlide.form({
                                    website: website.id,
                                    slide,
                                })
                            }
                            destroyForm={(slide) =>
                                settings.destroySlide.form({
                                    website: website.id,
                                    slide,
                                })
                            }
                        />

                        {imageCard(
                            'banner',
                            <EditForm
                                {...settings.update.form(website.id)}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <KeepTheRest
                                            website={website}
                                            shown={['banner_link_url']}
                                            errors={errors}
                                        />
                                        <div className="grid gap-2">
                                            <Label htmlFor="website-banner-link">
                                                {t(
                                                    'website.settings.banner_link',
                                                )}
                                            </Label>
                                            <Input
                                                id="website-banner-link"
                                                name="banner_link_url"
                                                maxLength={2048}
                                                placeholder="/products  ·  https://"
                                                defaultValue={
                                                    website.banner_link_url ??
                                                    ''
                                                }
                                            />
                                            <p className="text-muted-foreground text-xs">
                                                {t(
                                                    'website.settings.banner_link_hint',
                                                )}
                                            </p>
                                            <InputError
                                                message={errors.banner_link_url}
                                            />
                                        </div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing && <Spinner />}
                                            {t('website.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>,
                            [
                                {
                                    label: t('website.settings.banner_link'),
                                    value: website.banner_link_url,
                                    wide: true,
                                },
                            ],
                        )}
                    </>
                )}

                {section === 'details' && (
                    <>
                        <EditCard
                            title={t('website.pages.about_shop')}
                            summary={[
                                {
                                    label: t('website.create.name'),
                                    value: website.name,
                                },
                                {
                                    label: t('website.settings.tagline'),
                                    value: website.tagline,
                                },
                            ]}
                        >
                            <EditForm
                                {...settings.update.form(website.id)}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <KeepTheRest
                                            website={website}
                                            shown={['name', 'tagline']}
                                            errors={errors}
                                        />
                                        <FormField
                                            label={t('website.create.name')}
                                            error={errors.name}
                                            required
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="name"
                                                    defaultValue={website.name}
                                                    maxLength={120}
                                                    required
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            label={t(
                                                'website.settings.tagline',
                                            )}
                                            error={errors.tagline}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="tagline"
                                                    defaultValue={
                                                        website.tagline ?? ''
                                                    }
                                                    maxLength={160}
                                                />
                                            )}
                                        </FormField>

                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing && <Spinner />}
                                            {t('website.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                        <EditCard
                            title={t('website.settings.about')}
                            summary={[
                                {
                                    wide: true,
                                    value: website.about && (
                                        <div
                                            className={cn(
                                                RICH_TEXT,
                                                'max-h-40 overflow-y-auto font-normal',
                                            )}
                                            dangerouslySetInnerHTML={{
                                                __html: website.about,
                                            }}
                                        />
                                    ),
                                },
                            ]}
                        >
                            <EditForm
                                {...settings.update.form(website.id)}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <KeepTheRest
                                            website={website}
                                            shown={['about']}
                                            errors={errors}
                                        />
                                        <Label
                                            id="website-about-label"
                                            htmlFor="website-about"
                                            className="sr-only"
                                        >
                                            {t('website.settings.about')}
                                        </Label>
                                        <RichTextEditor
                                            id="website-about"
                                            name="about"
                                            maxLength={60000}
                                            aria-labelledby="website-about-label"
                                            defaultValue={website.about}
                                            invalid={Boolean(errors.about)}
                                        />
                                        <InputError message={errors.about} />
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing && <Spinner />}
                                            {t('website.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                        <EditCard
                            title={t('website.pages.contact')}
                            summary={[
                                {
                                    label: t('website.settings.contact_email'),
                                    value: website.contact.email,
                                },
                                {
                                    label: t('website.settings.contact_phone'),
                                    value: website.contact.phone,
                                },
                                {
                                    label: t(
                                        'website.settings.contact_address',
                                    ),
                                    value: website.contact.address,
                                    wide: true,
                                },
                            ]}
                        >
                            <EditForm
                                {...settings.update.form(website.id)}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <KeepTheRest
                                            website={website}
                                            shown={[
                                                'contact_email',
                                                'contact_phone',
                                                'contact_address',
                                            ]}
                                            errors={errors}
                                        />
                                        <FormField
                                            label={t(
                                                'website.settings.contact_email',
                                            )}
                                            error={errors.contact_email}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="contact_email"
                                                    type="email"
                                                    defaultValue={
                                                        website.contact.email ??
                                                        ''
                                                    }
                                                    maxLength={255}
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            label={t(
                                                'website.settings.contact_phone',
                                            )}
                                            error={errors.contact_phone}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="contact_phone"
                                                    defaultValue={
                                                        website.contact.phone ??
                                                        ''
                                                    }
                                                    maxLength={32}
                                                />
                                            )}
                                        </FormField>

                                        <div className="grid gap-2">
                                            <Label htmlFor="website-contact-address">
                                                {t(
                                                    'website.settings.contact_address',
                                                )}
                                            </Label>
                                            <textarea
                                                id="website-contact-address"
                                                name="contact_address"
                                                rows={3}
                                                maxLength={500}
                                                defaultValue={
                                                    website.contact.address ??
                                                    ''
                                                }
                                                className={controlClass}
                                            />
                                            <InputError
                                                message={errors.contact_address}
                                            />
                                        </div>

                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing && <Spinner />}
                                            {t('website.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                    </>
                )}

                {section === 'social' && (
                    <EditCard
                        summary={socialNetworks.map((network) => ({
                            label: t(
                                `website.settings.social_networks.${network}`,
                            ),
                            value: website.social_links?.[network],
                        }))}
                        title={t('website.settings.social_title')}
                        description={t('website.settings.social_hint')}
                    >
                        <EditForm
                            {...settings.updateSocial.form(website.id)}
                            options={{ preserveScroll: true }}
                            className="space-y-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {socialNetworks.map((network) => (
                                            <div
                                                key={network}
                                                className="grid gap-2"
                                            >
                                                <Label
                                                    htmlFor={`website-social-${network}`}
                                                >
                                                    {t(
                                                        `website.settings.social_networks.${network}`,
                                                    )}
                                                </Label>
                                                <Input
                                                    id={`website-social-${network}`}
                                                    name={`social_links[${network}]`}
                                                    maxLength={255}
                                                    inputMode={
                                                        network === 'whatsapp'
                                                            ? 'tel'
                                                            : 'url'
                                                    }
                                                    placeholder={
                                                        network === 'whatsapp'
                                                            ? '01XXXXXXXXX'
                                                            : 'https://'
                                                    }
                                                    defaultValue={
                                                        website.social_links?.[
                                                            network
                                                        ] ?? ''
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        errors[
                                                            `social_links.${network}`
                                                        ]
                                                    }
                                                />
                                            </div>
                                        ))}
                                    </div>

                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        className="w-full sm:w-auto"
                                    >
                                        {processing && <Spinner />}
                                        {t('website.settings.save')}
                                    </Button>
                                </>
                            )}
                        </EditForm>
                    </EditCard>
                )}

                {section === 'notifications' && notifications && (
                    <WebsiteNotificationsCard
                        notifications={notifications}
                        form={settings.updateNotifications.form(website.id)}
                    />
                )}

                {section === 'checkout' && (
                    <>
                        {onlinePayment && (
                            <EditCard
                                summary={[
                                    {
                                        label: t('payment_hub.website.enabled'),
                                        value: onlinePayment.enabled,
                                        wide: true,
                                    },
                                    onlinePayment.enabled &&
                                        !onlinePayment.available && {
                                            value: (
                                                <span
                                                    data-test="online-payment-unavailable"
                                                    className="text-warning"
                                                >
                                                    {t(
                                                        'payment_hub.website.unavailable',
                                                    )}
                                                </span>
                                            ),
                                            wide: true,
                                        },
                                ]}
                                title={t('payment_hub.website.title')}
                                description={t(
                                    'payment_hub.website.description',
                                )}
                            >
                                <EditForm
                                    {...settings.updateOnlinePayment.form(
                                        website.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    className="space-y-3"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="enabled"
                                                value="0"
                                            />
                                            <label className="flex items-center gap-2 text-sm">
                                                <input
                                                    type="checkbox"
                                                    name="enabled"
                                                    value="1"
                                                    defaultChecked={
                                                        onlinePayment.enabled
                                                    }
                                                />
                                                {t(
                                                    'payment_hub.website.enabled',
                                                )}
                                            </label>
                                            <InputError
                                                message={
                                                    errors.enabled ??
                                                    errors.website
                                                }
                                            />
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                                className="w-full sm:w-auto"
                                            >
                                                {processing && <Spinner />}
                                                {t('website.settings.save')}
                                            </Button>
                                        </>
                                    )}
                                </EditForm>
                            </EditCard>
                        )}

                        {gatewayFee && (
                            // The Partner's own choice (D54): an administrator sees it, never sets it.
                            <EditCard
                                canEdit={!admin}
                                summary={[
                                    {
                                        label: t(
                                            'payments.gateway_fee.website_label',
                                        ),
                                        value: t(
                                            gatewayFee.customer_pays
                                                ? 'payments.gateway_fee.website_on'
                                                : 'payments.gateway_fee.website_off',
                                            { percent: gatewayFee.percent },
                                        ),
                                        wide: true,
                                    },
                                ]}
                                title={t('payments.gateway_fee.website_title')}
                                description={t(
                                    'payments.gateway_fee.website_description',
                                    { percent: gatewayFee.percent },
                                )}
                            >
                                <EditForm
                                    {...WebsiteSettingsController.updateGatewayFee.form(
                                        website.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    className="space-y-3"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            {/* Two choices, each with what it means on a real order (D54). */}
                                            <fieldset className="grid gap-2 sm:grid-cols-2">
                                                <legend className="sr-only">
                                                    {t(
                                                        'payments.gateway_fee.website_label',
                                                    )}
                                                </legend>
                                                {(
                                                    [
                                                        ['0', 'partner_pays'],
                                                        ['1', 'customer_pays'],
                                                    ] as const
                                                ).map(([value, key]) => (
                                                    <label
                                                        key={value}
                                                        className="has-[:checked]:border-brand has-[:checked]:bg-brand-subtle flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2.5 text-sm transition-colors"
                                                    >
                                                        <input
                                                            type="radio"
                                                            name="customer_pays"
                                                            value={value}
                                                            defaultChecked={
                                                                (value ===
                                                                    '1') ===
                                                                gatewayFee.customer_pays
                                                            }
                                                            className="mt-0.5"
                                                        />
                                                        <span>
                                                            <span className="block font-medium">
                                                                {t(
                                                                    `payments.gateway_fee.website_${key}`,
                                                                )}
                                                            </span>
                                                            <span className="text-muted-foreground block text-xs">
                                                                {t(
                                                                    `payments.gateway_fee.website_${key}_help`,
                                                                    {
                                                                        percent:
                                                                            gatewayFee.percent,
                                                                        amount: gatewayFee
                                                                            .example
                                                                            .amount
                                                                            .formatted,
                                                                        customer:
                                                                            gatewayFee
                                                                                .example[
                                                                                key
                                                                            ]
                                                                                .customer
                                                                                .formatted,
                                                                        partner:
                                                                            gatewayFee
                                                                                .example[
                                                                                key
                                                                            ]
                                                                                .partner
                                                                                .formatted,
                                                                    },
                                                                )}
                                                            </span>
                                                        </span>
                                                    </label>
                                                ))}
                                            </fieldset>
                                            <InputError
                                                message={
                                                    errors.customer_pays ??
                                                    errors.website
                                                }
                                            />
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                                className="w-full sm:w-auto"
                                            >
                                                {processing && <Spinner />}
                                                {t('website.settings.save')}
                                            </Button>
                                        </>
                                    )}
                                </EditForm>
                            </EditCard>
                        )}

                        <EditCard
                            canEdit={!smsVerification.locked}
                            summary={[
                                {
                                    label: t('website.settings.sms_label'),
                                    value: smsVerification.effective,
                                    wide: true,
                                },
                                smsVerification.locked && {
                                    value: (
                                        <span
                                            data-test="sms-locked"
                                            className="text-muted-foreground font-normal"
                                        >
                                            {t(
                                                smsVerification.disabled_by_platform
                                                    ? 'website.settings.sms_disabled_by_platform'
                                                    : 'website.settings.sms_locked',
                                            )}
                                        </span>
                                    ),
                                    wide: true,
                                },
                            ]}
                            title={t('website.settings.sms_title')}
                            description={t('website.settings.sms_hint')}
                        >
                            <EditForm
                                {...settings.updateSmsVerification.form(
                                    website.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="space-y-3"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="enabled"
                                            value="0"
                                        />
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="checkbox"
                                                name="enabled"
                                                value="1"
                                                defaultChecked={
                                                    smsVerification.effective
                                                }
                                            />
                                            {t('website.settings.sms_label')}
                                        </label>
                                        <InputError
                                            message={
                                                errors.sms_verification_enabled
                                            }
                                        />
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing && <Spinner />}
                                            {t('website.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                    </>
                )}
            </WebsiteWorkspace>
        </>
    );
}

/** A colour with its code beside it. */
function Swatch({ colour }: { colour: string }) {
    return (
        <span className="inline-flex items-center gap-2">
            <span
                aria-hidden="true"
                className="size-5 rounded border"
                style={{ background: colour }}
            />
            {colour}
        </span>
    );
}

/** The fields of the one settings form, as they are saved now. */
function saved(website: WebsiteDetail): Record<string, string> {
    return {
        name: website.name,
        tagline: website.tagline ?? '',
        about: website.about ?? '',
        theme: website.theme,
        primary_color: website.primary_color,
        secondary_color: website.secondary_color,
        contact_email: website.contact.email ?? '',
        contact_phone: website.contact.phone ?? '',
        contact_address: website.contact.address ?? '',
        banner_link_url: website.banner_link_url ?? '',
    };
}

/**
 * The server saves name, colours and contact details as one form; each part of
 * this page shows a few of them and sends the others back unchanged.
 */
function KeepTheRest({
    website,
    shown,
    errors,
}: {
    website: WebsiteDetail;
    shown: string[];
    errors: Partial<Record<string, string>>;
}) {
    const rest = Object.entries(saved(website)).filter(
        ([name]) => !shown.includes(name),
    );

    return (
        <>
            {rest.map(([name, value]) => (
                <input key={name} type="hidden" name={name} value={value} />
            ))}
            {/* Anything wrong with a field that is on another part. */}
            <InputError
                message={rest
                    .map(([name]) => errors[name])
                    .find((message) => message !== undefined)}
            />
        </>
    );
}

/** The shop's style and its two colours, with a small shop drawn in them. */
function DesignFields({
    website,
    themes,
    errors,
}: {
    website: WebsiteDetail;
    themes: { value: string; label: string }[];
    errors: Partial<Record<string, string>>;
}) {
    const { t } = useTranslation();
    const [theme, setTheme] = useState(website.theme);
    const [primary, setPrimary] = useState(website.primary_color);
    const [secondary, setSecondary] = useState(website.secondary_color);

    return (
        <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-2">
            <div className="space-y-4">
                <fieldset>
                    <legend className="mb-2 text-sm font-medium">
                        {t('website.settings.theme')}
                    </legend>
                    <div className="grid grid-cols-3 gap-2">
                        {themes.map((choice) => (
                            <label
                                key={choice.value}
                                className={cn(
                                    'flex min-h-11 cursor-pointer items-center justify-center gap-2 rounded-lg border-[1.5px] p-2 text-center text-sm font-medium',
                                    theme === choice.value &&
                                        'border-primary bg-primary/5',
                                )}
                            >
                                <input
                                    type="radio"
                                    name="theme"
                                    value={choice.value}
                                    checked={theme === choice.value}
                                    onChange={() => setTheme(choice.value)}
                                    className="accent-primary"
                                />
                                {choice.label}
                            </label>
                        ))}
                    </div>
                    <InputError message={errors.theme} />
                </fieldset>

                <div className="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label={t('website.settings.primary')}
                        error={errors.primary_color}
                        required
                    >
                        {(field) => (
                            <Input
                                {...field}
                                name="primary_color"
                                type="color"
                                value={primary}
                                onChange={(event) =>
                                    setPrimary(event.target.value)
                                }
                                className="h-11 cursor-pointer p-1"
                                required
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('website.settings.secondary')}
                        error={errors.secondary_color}
                        required
                    >
                        {(field) => (
                            <Input
                                {...field}
                                name="secondary_color"
                                type="color"
                                value={secondary}
                                onChange={(event) =>
                                    setSecondary(event.target.value)
                                }
                                className="h-11 cursor-pointer p-1"
                                required
                            />
                        )}
                    </FormField>
                </div>
            </div>

            <div aria-hidden="true">
                <p className="text-muted-foreground mb-2 text-xs font-medium">
                    {t('website.design.preview')}
                </p>
                <div className="overflow-hidden rounded-xl border bg-white text-neutral-900 shadow-sm">
                    <div className="flex items-center gap-2 border-b p-3">
                        {website.logo_url ? (
                            <img
                                src={website.logo_url}
                                alt=""
                                className="h-7 max-w-28 object-contain"
                            />
                        ) : (
                            <span
                                className="grid size-7 place-items-center rounded-lg text-sm font-bold text-white"
                                style={{ background: primary }}
                            >
                                {website.name.slice(0, 1).toUpperCase()}
                            </span>
                        )}
                        <span className="truncate text-sm font-semibold">
                            {website.name}
                        </span>
                    </div>
                    <div className="flex items-center gap-3 p-4">
                        <span
                            className="size-16 shrink-0 rounded-lg opacity-20"
                            style={{ background: secondary }}
                        />
                        <span className="min-w-0 flex-1 space-y-2">
                            <span className="block h-2.5 w-3/4 rounded bg-neutral-200" />
                            <span className="block h-2.5 w-1/3 rounded bg-neutral-200" />
                            <span className="flex flex-wrap items-center gap-3 pt-1">
                                <span
                                    className="rounded-lg px-3 py-1.5 text-xs font-semibold text-white"
                                    style={{ background: primary }}
                                >
                                    {t('website.design.preview_button')}
                                </span>
                                <span
                                    className="text-xs font-semibold"
                                    style={{ color: secondary }}
                                >
                                    {t('website.design.preview_link')}
                                </span>
                            </span>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    );
}

WebsiteSettings.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
