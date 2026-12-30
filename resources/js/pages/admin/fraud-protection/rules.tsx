import EditCard, { EditForm } from '@/components/edit-card';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { update as updateRules } from '@/routes/admin/fraud-protection/rules';
import { update } from '@/routes/admin/fraud-protection/settings';
import type { ProtectionSettings, Rule, RuleKind } from './types';

const KINDS: RuleKind[] = ['refuse', 'add', 'reduce'];

/** What is checked, how strictly, and what happens then. */
export default function Rules({
    settings,
    rules,
    canEdit,
}: {
    settings: ProtectionSettings;
    rules: Rule[];
    canEdit: boolean;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-6">
            <div className="grid items-start gap-6 lg:grid-cols-2">
                <MainCard settings={settings} canEdit={canEdit} />
                <div className="space-y-6">
                    <SwitchesCard
                        title={t('fraud.settings.partners')}
                        names={[
                            'partner_history',
                            'partner_courier',
                            'partner_lists',
                            'partner_review',
                        ]}
                        settings={settings}
                        canEdit={canEdit}
                    />
                    <NumbersCard
                        title={t('fraud.settings.scores')}
                        hint={t('fraud.settings.scores_hint')}
                        fields={[
                            ['medium_at', 1, 99],
                            ['high_at', 2, 100],
                        ]}
                        settings={settings}
                        canEdit={canEdit}
                    />
                    <NumbersCard
                        title={t('fraud.settings.privacy')}
                        hint={t('fraud.settings.privacy_hint')}
                        fields={[
                            ['retention_days', 7, 365],
                            ['courier_cache_hours', 1, 168],
                        ]}
                        settings={settings}
                        canEdit={canEdit}
                    />
                </div>
            </div>

            {KINDS.map((kind) => (
                <RulesCard
                    key={kind}
                    kind={kind}
                    rules={rules.filter((rule) => rule.kind === kind)}
                    canEdit={canEdit}
                />
            ))}
        </div>
    );
}

/** A yes/no that is always sent, so switching one off is heard too. */
function Switch({
    name,
    label,
    checked,
}: {
    name: string;
    label: string;
    checked: boolean;
}) {
    return (
        <label className="flex items-start gap-2 text-sm">
            <input type="hidden" name={name} value="0" />
            <input
                type="checkbox"
                name={name}
                value="1"
                defaultChecked={checked}
                className="mt-0.5"
            />
            {label}
        </label>
    );
}

type CardProps = { settings: ProtectionSettings; canEdit: boolean };

function MainCard({ settings, canEdit }: CardProps) {
    const { t } = useTranslation();
    const names = [
        'enabled',
        'hold',
        'hold_online',
        'auto_courier_check',
    ] as const;

    return (
        <EditCard
            canEdit={canEdit}
            title={t('fraud.settings.main')}
            summary={[
                ...names.map((name) => ({
                    label: t(`fraud.settings.${name}`),
                    value: settings[name],
                    wide: true,
                })),
                {
                    label: t('fraud.settings.blocked_action'),
                    value: t(
                        `fraud.settings.blocked_${settings.blocked_action}`,
                    ),
                    wide: true,
                },
            ]}
        >
            <EditForm
                {...update.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="space-y-3">
                            {names.map((name) => (
                                <Switch
                                    key={name}
                                    name={name}
                                    label={t(`fraud.settings.${name}`)}
                                    checked={settings[name]}
                                />
                            ))}
                        </div>
                        <FormField
                            label={t('fraud.settings.blocked_action')}
                            error={errors.blocked_action}
                        >
                            {(field) => (
                                <NativeSelect
                                    {...field}
                                    name="blocked_action"
                                    defaultValue={settings.blocked_action}
                                >
                                    <option value="refuse">
                                        {t('fraud.settings.blocked_refuse')}
                                    </option>
                                    <option value="hold">
                                        {t('fraud.settings.blocked_hold')}
                                    </option>
                                </NativeSelect>
                            )}
                        </FormField>
                        <InputError message={Object.values(errors)[0]} />
                        <SubmitButton size="sm" processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}

function SwitchesCard({
    title,
    names,
    settings,
    canEdit,
}: CardProps & {
    title: string;
    names: (
        | 'partner_history'
        | 'partner_courier'
        | 'partner_lists'
        | 'partner_review'
    )[];
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            canEdit={canEdit}
            title={title}
            summary={names.map((name) => ({
                label: t(`fraud.settings.${name}`),
                value: settings[name],
                wide: true,
            }))}
        >
            <EditForm
                {...update.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="space-y-3">
                            {names.map((name) => (
                                <Switch
                                    key={name}
                                    name={name}
                                    label={t(`fraud.settings.${name}`)}
                                    checked={settings[name]}
                                />
                            ))}
                        </div>
                        <InputError message={Object.values(errors)[0]} />
                        <SubmitButton size="sm" processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}

function NumbersCard({
    title,
    hint,
    fields,
    settings,
    canEdit,
}: CardProps & {
    title: string;
    hint: string;
    fields: [
        name:
            | 'medium_at'
            | 'high_at'
            | 'retention_days'
            | 'courier_cache_hours',
        min: number,
        max: number,
    ][];
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            canEdit={canEdit}
            title={title}
            info={hint}
            summary={fields.map(([name]) => ({
                label: t(`fraud.settings.${name}`),
                value: String(settings[name]),
            }))}
        >
            <EditForm
                {...update.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {fields.map(([name, min, max]) => (
                                <FormField
                                    key={name}
                                    label={t(`fraud.settings.${name}`)}
                                    error={errors[name]}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name={name}
                                            type="number"
                                            min={min}
                                            max={max}
                                            defaultValue={settings[name]}
                                            placeholder={`${min}–${max}`}
                                        />
                                    )}
                                </FormField>
                            ))}
                        </div>
                        <SubmitButton size="sm" processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}

function RulesCard({
    kind,
    rules,
    canEdit,
}: {
    kind: RuleKind;
    rules: Rule[];
    canEdit: boolean;
}) {
    const { t } = useTranslation();
    const unit = (name: string | null) =>
        name ? t(`fraud.units.${name}`) : '';
    const figure = (value: number, name: string | null) =>
        name === 'percent' ? `${value}%` : `${value} ${unit(name)}`.trim();

    const reads = (rule: Rule) =>
        [
            rule.limit !== null && figure(rule.limit, rule.limit_unit),
            rule.window !== null && figure(rule.window, rule.window_unit),
            rule.points !== null &&
                `${kind === 'reduce' ? '−' : '+'}${rule.points}`,
        ]
            .filter(Boolean)
            .join(' · ');

    return (
        <EditCard
            canEdit={canEdit}
            title={t(`fraud.groups.${kind}`)}
            description={t(`fraud.groups.${kind}_hint`)}
            summary={rules.map((rule) => ({
                label: t(`fraud.rules.${rule.code}.label`),
                value: rule.enabled ? reads(rule) || true : false,
            }))}
        >
            <EditForm
                {...updateRules.form()}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <input type="hidden" name="kind" value={kind} />
                        <ul className="divide-y">
                            {rules.map((rule) => (
                                <RuleFields
                                    key={rule.code}
                                    rule={rule}
                                    errors={errors}
                                />
                            ))}
                        </ul>
                        <SubmitButton size="sm" processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}

function RuleFields({
    rule,
    errors,
}: {
    rule: Rule;
    errors: Record<string, string | undefined>;
}) {
    const { t } = useTranslation();
    const at = (field: string) => `rules[${rule.code}][${field}]`;

    const figures = (
        [
            ['limit', rule.limit, rule.limit_unit, rule.max_limit],
            [
                'window',
                rule.window,
                rule.window_unit,
                rule.window_unit === 'minutes' ? 1440 : 2160,
            ],
            ['points', rule.points, null, 100],
        ] as const
    ).filter(([, value]) => value !== null);

    return (
        <li className="grid gap-3 py-3 first:pt-0 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
            <div>
                <Switch
                    name={at('enabled')}
                    label={t(`fraud.rules.${rule.code}.label`)}
                    checked={rule.enabled}
                />
                <p className="text-muted-foreground mt-0.5 ps-5 text-xs">
                    {t(`fraud.rules.${rule.code}.hint`)}
                </p>
            </div>
            <div className="flex flex-wrap gap-3 ps-5 lg:ps-0">
                {figures.map(([name, value, unit, max]) => (
                    <label key={name} className="block w-28 text-xs">
                        <span className="text-muted-foreground">
                            {t(`fraud.groups.columns.${name}`)}
                            {unit && ` (${t(`fraud.units.${unit}`)})`}
                        </span>
                        <Input
                            name={at(name)}
                            type="number"
                            min={1}
                            max={max}
                            required
                            defaultValue={value ?? undefined}
                            aria-invalid={
                                errors[`rules.${rule.code}.${name}`]
                                    ? true
                                    : undefined
                            }
                            className="mt-1 h-8"
                            placeholder={`1–${max}`}
                        />
                    </label>
                ))}
            </div>
            <InputError
                message={figures
                    .map(([name]) => errors[`rules.${rule.code}.${name}`])
                    .find(Boolean)}
                className="lg:col-span-2"
            />
        </li>
    );
}
