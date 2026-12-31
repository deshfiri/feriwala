import { Form, Head, router, usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import {
    Archive,
    CalendarClock,
    HardDrive,
    ShieldCheck,
} from '@/components/icons';
import BackupController from '@/actions/App/Http/Controllers/Admin/BackupController';
import ConfirmButton from '@/components/confirm/confirm-button';
import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { ago } from '@/components/store-update-progress';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/backups';

type Status = 'waiting' | 'running' | 'done' | 'failed';

type Props = {
    settings: {
        enabled: boolean;
        is_configured: boolean;
        endpoint: string | null;
        bucket: string | null;
        has_keys: boolean;
        has_password: boolean;
        keep_days: number;
    };
    status: {
        late: boolean;
        newest_at: string | null;
        kept: number;
        kept_bytes: number;
        next_at: string | null;
    };
    backups: {
        id: string;
        status: Status;
        at: string;
        bytes: number | null;
        by: string | null;
        error: string | null;
        removed: boolean;
    }[];
    limits: { min_days: number; max_days: number; always_keep: number };
    can: { manage: boolean };
};

const tones = {
    waiting: 'neutral',
    running: 'info',
    done: 'success',
    failed: 'danger',
} as const;

/**
 * Admin → Backups (D97): whether the database was copied last night, where the
 * copies go and how long they stay there. The keys and the password are never
 * sent here; the page only knows whether each is saved.
 */
export default function Backups({
    settings,
    status,
    backups,
    limits,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const underWay = backups.some(
        ({ status }) => status === 'waiting' || status === 'running',
    );
    const ready = settings.enabled && settings.is_configured;

    // Watched only while one is being made.
    const { start, stop } = usePoll(
        5_000,
        { only: ['status', 'backups'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (underWay) {
            start();
        } else {
            stop();
        }

        return stop;
        // The poll's own functions are new on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [underWay]);

    const size = (bytes: number | null) =>
        bytes === null
            ? '–'
            : new Intl.NumberFormat(locale, {
                  style: 'unit',
                  unit: bytes >= 1e9 ? 'gigabyte' : 'megabyte',
                  maximumFractionDigits: 1,
              }).format(bytes / (bytes >= 1e9 ? 1e9 : 1e6));

    const at = (iso: string) =>
        new Date(iso).toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
        });

    const notice = !settings.is_configured
        ? 'not_set_up'
        : !settings.enabled
          ? 'off'
          : status.late
            ? 'late'
            : null;

    return (
        <>
            <Head title={t('backups.title')} />

            <PageContainer>
                <PageHeader
                    title={t('backups.title')}
                    actions={
                        can.manage &&
                        ready && (
                            <Button
                                disabled={underWay}
                                onClick={() =>
                                    router.post(
                                        BackupController.store().url,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {underWay && <Spinner className="size-3.5" />}
                                {t(
                                    underWay
                                        ? 'backups.under_way'
                                        : 'backups.back_up_now',
                                )}
                            </Button>
                        )
                    }
                />

                {notice && (
                    <Notice
                        tone={notice === 'late' ? 'danger' : 'warning'}
                        title={t(`backups.notice.${notice}`)}
                    >
                        {t(`backups.notice.${notice}_hint`)}
                    </Notice>
                )}

                <StatCardGrid className="lg:grid-cols-4">
                    <StatCard
                        icon={ShieldCheck}
                        tone={status.late ? 'danger' : 'neutral'}
                        label={t('backups.stats.newest')}
                        value={
                            status.newest_at
                                ? ago(status.newest_at, locale)
                                : t('backups.stats.never')
                        }
                    />
                    <StatCard
                        icon={CalendarClock}
                        label={t('backups.stats.next')}
                        value={
                            status.next_at
                                ? at(status.next_at)
                                : t('backups.stats.not_planned')
                        }
                    />
                    <StatCard
                        icon={Archive}
                        label={t('backups.stats.kept')}
                        value={status.kept.toLocaleString(locale)}
                    />
                    <StatCard
                        icon={HardDrive}
                        label={t('backups.stats.space')}
                        value={size(status.kept_bytes)}
                    />
                </StatCardGrid>

                <EditCard
                    title={t('backups.where.title')}
                    info={t('backups.where.hint')}
                    canEdit={can.manage}
                    badge={
                        settings.is_configured && (
                            <StatusPill
                                tone={settings.enabled ? 'success' : 'neutral'}
                                label={t(
                                    settings.enabled
                                        ? 'common.saved.on'
                                        : 'common.saved.off',
                                )}
                            />
                        )
                    }
                    summary={[
                        {
                            label: t('backups.where.bucket'),
                            value: settings.bucket,
                        },
                        {
                            label: t('backups.where.endpoint'),
                            value: settings.endpoint,
                        },
                        {
                            label: t('backups.where.keys'),
                            value: settings.has_keys
                                ? t('backups.where.set')
                                : null,
                        },
                        {
                            label: t('backups.where.password'),
                            value: settings.has_password
                                ? t('backups.where.set')
                                : null,
                        },
                        {
                            label: t('backups.where.keeps'),
                            value: t('backups.where.days', {
                                count: settings.keep_days.toLocaleString(
                                    locale,
                                ),
                            }),
                        },
                    ]}
                    after={
                        can.manage &&
                        settings.is_configured && (
                            <Form
                                {...BackupController.toggle.form()}
                                options={{ preserveScroll: true }}
                                className="border-t pt-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="enabled"
                                            value={settings.enabled ? 0 : 1}
                                        />
                                        {settings.enabled ? (
                                            <ConfirmButton
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                                confirm={{
                                                    title: t(
                                                        'backups.turn_off_confirm',
                                                    ),
                                                    description: t(
                                                        'backups.turn_off_hint',
                                                    ),
                                                    confirmLabel:
                                                        t('backups.turn_off'),
                                                }}
                                            >
                                                {t('backups.turn_off')}
                                            </ConfirmButton>
                                        ) : (
                                            <SubmitButton
                                                processing={processing}
                                            >
                                                {t('backups.turn_on')}
                                            </SubmitButton>
                                        )}
                                        {errors.enabled && (
                                            <p
                                                role="alert"
                                                className="text-danger mt-2 text-sm"
                                            >
                                                {errors.enabled}
                                            </p>
                                        )}
                                    </>
                                )}
                            </Form>
                        )
                    }
                >
                    <EditForm
                        {...BackupController.update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <FormField
                                        label={t('backups.where.bucket')}
                                        error={errors.bucket}
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="bucket"
                                                autoComplete="off"
                                                defaultValue={
                                                    settings.bucket ?? ''
                                                }
                                                placeholder="banij-backups"
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('backups.where.endpoint')}
                                        error={errors.endpoint}
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="endpoint"
                                                autoComplete="off"
                                                placeholder="https://<account>.r2.cloudflarestorage.com"
                                                defaultValue={
                                                    settings.endpoint ?? ''
                                                }
                                            />
                                        )}
                                    </FormField>
                                    {(
                                        [
                                            'access_key_id',
                                            'secret_access_key',
                                        ] as const
                                    ).map((name) => (
                                        <FormField
                                            key={name}
                                            label={t(`backups.where.${name}`)}
                                            hint={
                                                settings.has_keys
                                                    ? t(
                                                          'backups.where.blank_keeps',
                                                      )
                                                    : undefined
                                            }
                                            error={errors[name]}
                                            required={!settings.has_keys}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name={name}
                                                    type="password"
                                                    autoComplete="new-password"
                                                    placeholder={
                                                        settings.has_keys
                                                            ? '••••••••'
                                                            : t(
                                                                  'placeholder.cloudflare',
                                                              )
                                                    }
                                                />
                                            )}
                                        </FormField>
                                    ))}
                                    <FormField
                                        label={t('backups.where.password')}
                                        hint={[
                                            settings.has_password &&
                                                t('backups.where.blank_keeps'),
                                            t('backups.where.password_hint'),
                                        ]
                                            .filter(Boolean)
                                            .join(' ')}
                                        error={errors.password}
                                        required={!settings.has_password}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="password"
                                                type="password"
                                                autoComplete="new-password"
                                                placeholder={
                                                    settings.has_password
                                                        ? '••••••••'
                                                        : t(
                                                              'placeholder.password_new',
                                                          )
                                                }
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t(
                                            'backups.where.password_again',
                                        )}
                                        error={errors.password_confirmation}
                                        required={!settings.has_password}
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="password_confirmation"
                                                type="password"
                                                autoComplete="new-password"
                                                placeholder={t(
                                                    'placeholder.password_again',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('backups.where.keep_days')}
                                        hint={t('backups.where.keep_hint', {
                                            min: limits.min_days,
                                            max: limits.max_days,
                                            always: limits.always_keep,
                                        })}
                                        error={errors.keep_days}
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="keep_days"
                                                type="number"
                                                min={limits.min_days}
                                                max={limits.max_days}
                                                defaultValue={
                                                    settings.keep_days
                                                }
                                                placeholder="30"
                                            />
                                        )}
                                    </FormField>
                                </div>
                                <SubmitButton processing={processing}>
                                    {t('backups.where.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>

                <SectionCard title={t('backups.recent.title')}>
                    {backups.length === 0 ? (
                        <EmptyState title={t('backups.recent.empty')} />
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="text-muted-foreground text-left">
                                    <tr>
                                        <th className="py-2 pr-4 font-medium">
                                            {t('backups.recent.when')}
                                        </th>
                                        <th className="py-2 pr-4 font-medium">
                                            {t('backups.recent.status')}
                                        </th>
                                        <th className="py-2 pr-4 font-medium max-sm:hidden">
                                            {t('backups.recent.by')}
                                        </th>
                                        <th className="py-2 text-right font-medium">
                                            {t('backups.recent.size')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {backups.map((backup) => (
                                        <tr
                                            key={backup.id}
                                            className="border-t align-top"
                                        >
                                            <td className="py-2 pr-4 whitespace-nowrap">
                                                {at(backup.at)}
                                            </td>
                                            <td className="py-2 pr-4">
                                                <StatusPill
                                                    tone={
                                                        backup.removed
                                                            ? 'neutral'
                                                            : tones[
                                                                  backup.status
                                                              ]
                                                    }
                                                    label={t(
                                                        backup.removed
                                                            ? 'backups.recent.removed'
                                                            : `backups.status.${backup.status}`,
                                                    )}
                                                />
                                                {backup.error && (
                                                    <p className="text-muted-foreground mt-1 break-words">
                                                        {backup.error}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="py-2 pr-4 max-sm:hidden">
                                                {backup.by ??
                                                    t('backups.recent.nightly')}
                                            </td>
                                            <td className="py-2 text-right whitespace-nowrap tabular-nums">
                                                {size(backup.bytes)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </SectionCard>
            </PageContainer>
        </>
    );
}

Backups.layout = {
    breadcrumbs: [{ title: 'nav.backups', href: index() }],
};
