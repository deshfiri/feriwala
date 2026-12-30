import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Pencil, X } from '@/components/icons';
import SteadfastSettingsController from '@/actions/App/Http/Controllers/Admin/SteadfastSettingsController';
import {
    CallbackLink,
    MakeSecretButton,
} from '@/components/courier/callback-setup';
import CourierStep from '@/components/courier/courier-step';
import SteadfastAccountForm, {
    type SteadfastDetails,
} from '@/components/courier/steadfast-account-form';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import courierRoutes from '@/routes/admin/courier';
import { test, update, webhookSecret } from '@/routes/admin/courier/accounts';

type Field = {
    name: string;
    saved: boolean;
    value: string | null;
    secret: boolean;
    optional: boolean;
};

type Courier = {
    code: 'steadfast' | 'pathao' | 'redx' | 'carrybee';
    name: string;
    /** The courier's own logo, or null. */
    logo: string | null;
    enabled: boolean;
    configured: boolean;
    ready: boolean;
    missing: string[];
    sandbox: boolean;
    fields: Field[];
    last_test_at: string | null;
    last_test_ok: boolean;
    /** Where the courier sends status updates; Steadfast's comes with its details. */
    callback: {
        url: string;
        has_secret: boolean;
        last_seen_at: string | null;
    } | null;
};

/** The parts of a courier's card that differ between Steadfast and the rest. */
type Setup = {
    configured: boolean;
    enabled: boolean;
    callbackUrl: string;
    hasSecret: boolean;
    /** When the courier last sent an update with the right secret. */
    seenAt: string | null;
    rotateUrl: string;
    lastTestAt: string | null;
    lastTestOk: boolean;
    summary: { label: string; value: ReactNode }[];
    form: (close: () => void) => ReactNode;
    testForm: ReactNode;
};

/**
 * Settings → Couriers: the default courier every "Book courier" uses, then one
 * card per courier holding everything about it, in three steps: connect the
 * account, switch on automatic status updates, test. A saved key is never
 * shown again: an empty box keeps it.
 */
export default function Couriers({
    default: chosen,
    steadfast,
    couriers,
}: {
    default: Courier['code'];
    steadfast: SteadfastDetails;
    couriers: Courier[];
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('courier.accounts.title')} />

            <PageContainer width="narrow">
                <PageHeader title={t('courier.accounts.title')} />

                <DefaultCourier chosen={chosen} couriers={couriers} />

                {couriers.map((courier) => (
                    <CourierCard
                        key={courier.code}
                        courier={courier}
                        steadfast={steadfast}
                        isDefault={courier.code === chosen}
                    />
                ))}
            </PageContainer>
        </>
    );
}

function DefaultCourier({
    chosen,
    couriers,
}: {
    chosen: Courier['code'];
    couriers: Courier[];
}) {
    const { t } = useTranslation();

    return (
        <SectionCard title={t('courier.accounts.default_title')}>
            <p className="text-muted-foreground mb-4 text-sm">
                {t('courier.accounts.default_hint')}
            </p>
            <Form
                {...courierRoutes.default.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <div
                            role="radiogroup"
                            aria-label={t('courier.accounts.default_title')}
                            className="grid gap-2 sm:grid-cols-2"
                        >
                            {couriers.map((courier) => (
                                <label
                                    key={courier.code}
                                    className={
                                        'has-[:checked]:border-primary has-[:checked]:bg-primary/5 flex items-center gap-3 rounded-lg border p-3 text-sm ' +
                                        (courier.ready
                                            ? 'cursor-pointer'
                                            : 'cursor-not-allowed opacity-60')
                                    }
                                >
                                    <input
                                        type="radio"
                                        name="courier"
                                        value={courier.code}
                                        defaultChecked={courier.code === chosen}
                                        disabled={!courier.ready}
                                    />
                                    <span className="flex flex-1 items-center gap-2 font-medium">
                                        <CourierLogo courier={courier} />
                                    </span>
                                    {!courier.ready && (
                                        <span className="text-muted-foreground text-xs">
                                            {t(
                                                courier.configured
                                                    ? 'courier.accounts.state.off'
                                                    : 'courier.accounts.state.needs_keys',
                                            )}
                                        </span>
                                    )}
                                </label>
                            ))}
                        </div>
                        <InputError message={errors.courier} />
                        <SubmitButton size="sm" processing={processing}>
                            {t('courier.accounts.default_save')}
                        </SubmitButton>
                    </>
                )}
            </Form>
        </SectionCard>
    );
}

/** A courier's logo on a white tile, its name read out; the name alone without one. */
function CourierLogo({
    courier,
    size = 'sm',
}: {
    courier: Courier;
    size?: 'sm' | 'lg';
}) {
    if (!courier.logo) {
        return <span>{courier.name}</span>;
    }

    return (
        <span
            className={
                'flex items-center justify-center rounded-md border bg-white px-2 ' +
                (size === 'lg' ? 'h-11 w-28' : 'h-8 w-24')
            }
        >
            <img
                src={courier.logo}
                alt={courier.name}
                className="max-h-full max-w-full object-contain py-1"
            />
        </span>
    );
}

/** What is saved, shown as small label/value pairs. */
function Summary({ items }: { items: Setup['summary'] }) {
    return (
        <dl className="bg-muted/30 grid gap-x-6 gap-y-3 rounded-lg border px-4 py-3 text-sm sm:grid-cols-2">
            {items.map((item) => (
                <div key={item.label} className="min-w-0">
                    <dt className="text-muted-foreground text-xs">
                        {item.label}
                    </dt>
                    <dd className="font-medium break-words">{item.value}</dd>
                </div>
            ))}
        </dl>
    );
}

function CourierCard({
    courier,
    steadfast,
    isDefault,
}: {
    courier: Courier;
    steadfast: SteadfastDetails;
    isDefault: boolean;
}) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState(false);
    const setup =
        courier.code === 'steadfast'
            ? steadfastSetup(steadfast, t)
            : otherSetup(courier, t);

    const state = courier.ready
        ? { tone: 'success' as const, label: 'courier.accounts.state.on' }
        : setup.configured
          ? { tone: 'neutral' as const, label: 'courier.accounts.state.off' }
          : {
                tone: 'warning' as const,
                label: 'courier.accounts.state.needs_keys',
            };

    const tested = setup.lastTestAt
        ? t(
              setup.lastTestOk
                  ? 'courier.accounts.steps.test_ok'
                  : 'courier.accounts.steps.test_failed',
              { time: new Date(setup.lastTestAt).toLocaleString() },
          )
        : t(
              setup.configured
                  ? 'courier.accounts.steps.test_never'
                  : 'courier.accounts.steps.test_needs_keys',
          );

    return (
        <SectionCard
            title={courier.name}
            leading={<CourierLogo courier={courier} size="lg" />}
            contentClassName="p-0"
            actions={
                <div className="flex flex-wrap gap-1.5">
                    {isDefault && (
                        <StatusPill
                            tone="info"
                            label={t('courier.accounts.state.default')}
                        />
                    )}
                    <StatusPill tone={state.tone} label={t(state.label)} />
                    {courier.sandbox && (
                        <StatusPill
                            tone="warning"
                            label={t('courier.accounts.state.sandbox')}
                        />
                    )}
                </div>
            }
        >
            <ol className="divide-y">
                <CourierStep
                    number={1}
                    done={setup.configured}
                    title={t('courier.accounts.steps.account')}
                    status={
                        setup.configured
                            ? t(
                                  setup.enabled
                                      ? 'courier.accounts.steps.account_done'
                                      : 'courier.accounts.steps.account_off',
                              )
                            : t('courier.accounts.steps.account_todo', {
                                  courier: courier.name,
                              })
                    }
                    action={
                        <Button
                            type="button"
                            size="sm"
                            variant={
                                editing || setup.configured
                                    ? 'outline'
                                    : 'default'
                            }
                            aria-expanded={editing}
                            onClick={() => setEditing(!editing)}
                        >
                            {editing ? (
                                <X aria-hidden="true" />
                            ) : (
                                <Pencil aria-hidden="true" />
                            )}
                            {editing
                                ? t('common.actions.cancel')
                                : t(
                                      setup.configured
                                          ? 'courier.accounts.steps.edit_keys'
                                          : 'courier.accounts.steps.add_keys',
                                  )}
                        </Button>
                    }
                >
                    {editing ? (
                        <div className="space-y-4">
                            <p className="text-muted-foreground text-sm">
                                {t(`courier.accounts.hints.${courier.code}`)}
                            </p>
                            {setup.form(() => setEditing(false))}
                        </div>
                    ) : (
                        <Summary items={setup.summary} />
                    )}
                </CourierStep>

                <CourierStep
                    number={2}
                    done={setup.hasSecret && setup.seenAt !== null}
                    title={t('courier.accounts.steps.updates')}
                    status={
                        !setup.hasSecret
                            ? t('courier.accounts.steps.updates_todo')
                            : setup.seenAt === null
                              ? t('courier.accounts.steps.updates_waiting', {
                                    courier: courier.name,
                                })
                              : t('courier.accounts.steps.updates_done', {
                                    courier: courier.name,
                                    time: new Date(
                                        setup.seenAt,
                                    ).toLocaleString(),
                                })
                    }
                    action={
                        <MakeSecretButton
                            hasSecret={setup.hasSecret}
                            rotateUrl={setup.rotateUrl}
                            showLink={courier.code === 'redx'}
                        />
                    }
                >
                    <CallbackLink
                        courier={courier.code}
                        url={setup.callbackUrl}
                    />
                </CourierStep>

                <CourierStep
                    number={3}
                    done={Boolean(setup.lastTestAt) && setup.lastTestOk}
                    title={t('courier.accounts.steps.test')}
                    status={tested}
                    action={setup.testForm}
                />
            </ol>
        </SectionCard>
    );
}

type Translate = ReturnType<typeof useTranslation>['t'];

const savedOrNot = (saved: boolean, t: Translate) =>
    saved ? (
        t('common.saved.set')
    ) : (
        <span className="text-muted-foreground font-normal">
            {t('common.saved.not_set')}
        </span>
    );

function steadfastSetup(settings: SteadfastDetails, t: Translate): Setup {
    return {
        configured: settings.configured,
        enabled: settings.enabled,
        callbackUrl: settings.callback_url,
        hasSecret: settings.has_webhook_token,
        seenAt: settings.webhook_seen_at,
        rotateUrl: SteadfastSettingsController.rotateWebhookToken.url(),
        lastTestAt: settings.last_test_at,
        lastTestOk: settings.last_test_ok,
        summary: [
            {
                label: t('steadfast.ui.api_key'),
                value: savedOrNot(settings.has_api_key, t),
            },
            {
                label: t('steadfast.ui.secret_key'),
                value: savedOrNot(settings.has_secret_key, t),
            },
            {
                label: t('courier.accounts.enabled'),
                value: t(
                    settings.enabled ? 'common.saved.on' : 'common.saved.off',
                ),
            },
        ],
        form: (close) => (
            <SteadfastAccountForm settings={settings} onSaved={close} />
        ),
        testForm: (
            <Form
                {...SteadfastSettingsController.test.form()}
                options={{ preserveScroll: true }}
            >
                {({ processing }) => (
                    <SubmitButton
                        variant="outline"
                        size="sm"
                        processing={processing}
                        disabled={!settings.configured}
                    >
                        {t('courier.accounts.test')}
                    </SubmitButton>
                )}
            </Form>
        ),
    };
}

function otherSetup(courier: Courier, t: Translate): Setup {
    return {
        configured: courier.configured,
        enabled: courier.enabled,
        callbackUrl: courier.callback?.url ?? '',
        hasSecret: courier.callback?.has_secret ?? false,
        seenAt: courier.callback?.last_seen_at ?? null,
        rotateUrl: webhookSecret.url(courier.code),
        lastTestAt: courier.last_test_at,
        lastTestOk: courier.last_test_ok,
        summary: [
            ...courier.fields
                .filter((field) => !field.optional || field.value)
                .map((field) => ({
                    label: t(`courier.accounts.fields.${field.name}`),
                    value: field.secret
                        ? savedOrNot(field.saved, t)
                        : (field.value ?? savedOrNot(false, t)),
                })),
            {
                label: t('courier.accounts.enabled'),
                value: t(
                    courier.enabled ? 'common.saved.on' : 'common.saved.off',
                ),
            },
        ],
        form: (close) => <AccountForm courier={courier} onSaved={close} />,
        testForm: (
            <Form
                {...test.form(courier.code)}
                options={{ preserveScroll: true }}
            >
                {({ processing }) => (
                    <SubmitButton
                        variant="outline"
                        size="sm"
                        processing={processing}
                        disabled={!courier.configured}
                    >
                        {t('courier.accounts.test')}
                    </SubmitButton>
                )}
            </Form>
        ),
    };
}

/** Pathao's, RedX's or Carrybee's keys, test system and on/off switch. */
function AccountForm({
    courier,
    onSaved,
}: {
    courier: Courier;
    onSaved: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...update.form(courier.code)}
            options={{ preserveScroll: true }}
            onSuccess={onSaved}
            className="space-y-4"
        >
            {({ errors, processing }) => (
                <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {courier.fields.map((field) => (
                            <FormField
                                key={field.name}
                                label={
                                    t(`courier.accounts.fields.${field.name}`) +
                                    (field.optional
                                        ? ` (${t('courier.accounts.optional')})`
                                        : '')
                                }
                                error={errors[field.name]}
                                hint={
                                    field.secret && field.saved
                                        ? t('courier.accounts.saved_value')
                                        : undefined
                                }
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        name={field.name}
                                        type={
                                            field.secret ? 'password' : 'text'
                                        }
                                        defaultValue={
                                            field.secret
                                                ? undefined
                                                : (field.value ?? '')
                                        }
                                        autoComplete="off"
                                        data-1p-ignore
                                        placeholder={
                                            field.secret && field.saved
                                                ? '••••••••'
                                                : t('placeholder.courier_panel')
                                        }
                                    />
                                )}
                            </FormField>
                        ))}
                    </div>

                    <label className="flex items-start gap-2 text-sm">
                        <input type="hidden" name="sandbox" value="0" />
                        <input
                            type="checkbox"
                            name="sandbox"
                            value="1"
                            defaultChecked={courier.sandbox}
                            className="mt-0.5"
                        />
                        <span>
                            {t('courier.accounts.sandbox')}
                            <span className="text-muted-foreground block text-xs">
                                {t('courier.accounts.sandbox_hint')}
                            </span>
                        </span>
                    </label>

                    <label className="flex items-center gap-2 text-sm">
                        <input type="hidden" name="enabled" value="0" />
                        <input
                            type="checkbox"
                            name="enabled"
                            value="1"
                            defaultChecked={courier.enabled}
                        />
                        {t('courier.accounts.enabled')}
                    </label>
                    <InputError message={errors.enabled} />

                    <SubmitButton size="sm" processing={processing}>
                        {t('common.actions.save')}
                    </SubmitButton>
                </>
            )}
        </Form>
    );
}

Couriers.layout = {
    breadcrumbs: [{ title: 'nav.couriers', href: courierRoutes.index() }],
};
