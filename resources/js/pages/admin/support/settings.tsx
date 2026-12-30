import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Mail, MessageSquareText, PenLine, Shuffle } from '@/components/icons';
import InputError from '@/components/input-error';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import MemberPicker from '@/components/support/member-picker';
import { PersonAvatar } from '@/components/support/support-ui';
import SignatureForm, {
    SignaturePreview,
} from '@/components/support/signature-form';
import type {
    SignatureParts,
    SignatureProfile,
} from '@/components/support/signature-form';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import SupportSettingsController from '@/actions/App/Http/Controllers/Admin/SupportSettingsController';
import { index as supportIndex } from '@/routes/admin/support';
import type { SupportOption } from '@/types/support';

type Department = {
    id: string;
    name: string;
    description: string | null;
    is_active: boolean;
    members: SupportOption[];
};

type Category = {
    id: string;
    name: string;
    name_bn: string | null;
    department: string | null;
    related_kinds: string[];
    is_active: boolean;
};

type AgentSignature = {
    id: string;
    name: string;
    email: string;
    role: string | null;
    profile: SignatureProfile;
    preview: string;
};

type Props = {
    departments: Department[];
    categories: Category[];
    agents: SupportOption[];
    assignment: { automatic: boolean };
    relatedKinds: string[];
    partner_notifications: {
        sms: boolean;
        sms_provider_enabled: boolean;
        sms_event_enabled: boolean;
    };
    signatures: SignatureParts & {
        stored_company: string;
        built_in: string;
        agents: AgentSignature[];
    };
};

/**
 * Who works support, and where each kind of ticket goes. Departments and
 * categories are switched off rather than deleted, so old tickets keep
 * pointing at something real.
 */
export default function SupportSettings({
    departments,
    categories,
    agents,
    assignment,
    relatedKinds,
    partner_notifications: notifications,
    signatures,
}: Props) {
    const { t } = useTranslation();
    const [savingSms, setSavingSms] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);

    const toggleSms = (sms: boolean) => {
        setSavingSms(true);
        router.put(
            SupportSettingsController.updateNotifications.url(),
            { sms },
            {
                preserveScroll: true,
                onFinish: () => setSavingSms(false),
            },
        );
    };

    return (
        <>
            <Head title={t('nav.support_settings')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('nav.support_settings')}
                    back={{
                        href: supportIndex(),
                        label: t('support.back_queue'),
                    }}
                />

                <AutomaticAssignment
                    automatic={assignment.automatic}
                    agents={agents}
                />

                <SectionCard title={t('support.notifications.title')}>
                    <ul className="divide-y rounded-lg border">
                        {/* On a phone the words keep the row's width and the status goes under them. */}
                        <li className="flex items-start gap-3 p-4 max-sm:grid max-sm:grid-cols-[auto_minmax(0,1fr)] max-sm:gap-y-2 sm:gap-4">
                            <span className="bg-brand/10 text-brand mt-0.5 rounded-md p-2">
                                <Mail className="size-4" aria-hidden />
                            </span>
                            <div className="grid flex-1 gap-1">
                                <p className="text-sm font-medium">
                                    {t('support.notifications.email')}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {t('support.notifications.email_help')}
                                </p>
                            </div>
                            <StatusPill
                                tone="success"
                                label={t('support.notifications.always_on')}
                                className="max-sm:col-start-2"
                            />
                        </li>
                        <li className="flex items-start gap-3 p-4 sm:gap-4">
                            <span className="bg-brand/10 text-brand mt-0.5 rounded-md p-2">
                                <MessageSquareText
                                    className="size-4"
                                    aria-hidden
                                />
                            </span>
                            <div className="grid flex-1 gap-1">
                                <p className="text-sm font-medium">
                                    {t('support.notifications.sms')}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {t('support.notifications.sms_help')}
                                </p>
                                {notifications.sms &&
                                    !notifications.sms_provider_enabled && (
                                        <p className="text-warning text-xs font-medium">
                                            {t(
                                                'support.notifications.sms_provider_off',
                                            )}
                                        </p>
                                    )}
                                {notifications.sms &&
                                    notifications.sms_provider_enabled &&
                                    !notifications.sms_event_enabled && (
                                        <p className="text-warning text-xs font-medium">
                                            {t(
                                                'support.notifications.sms_event_off',
                                            )}
                                        </p>
                                    )}
                            </div>
                            <ToggleSwitch
                                checked={notifications.sms}
                                onCheckedChange={toggleSms}
                                label={t('support.notifications.sms_on')}
                                busy={savingSms}
                            />
                        </li>
                    </ul>
                </SectionCard>

                <SectionCard
                    title={t('support.signatures.title')}
                    info={t('support.signatures.help')}
                >
                    <div className="grid gap-4 sm:gap-6">
                        <Form
                            {...SupportSettingsController.updateCompanySignature.form()}
                            options={{ preserveScroll: true }}
                            className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,18rem)]"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="company-signature">
                                            {t('support.signatures.company')}
                                        </Label>
                                        <Textarea
                                            id="company-signature"
                                            name="signature"
                                            rows={4}
                                            maxLength={1000}
                                            defaultValue={
                                                signatures.stored_company
                                            }
                                            placeholder={signatures.built_in}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'support.signatures.company_help',
                                            )}
                                        </p>
                                        <InputError
                                            message={errors.signature}
                                        />
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                            className="mt-1 w-fit"
                                        >
                                            {processing && <Spinner />}
                                            {t('support.signatures.save')}
                                        </Button>
                                    </div>
                                    <SignaturePreview
                                        label={t('support.signatures.preview')}
                                        signature={signatures.company}
                                    />
                                </>
                            )}
                        </Form>

                        <div className="grid gap-2">
                            <div>
                                <h3 className="text-sm font-medium">
                                    {t('support.signatures.agents')}
                                </h3>
                            </div>
                            <ul className="divide-y rounded-lg border">
                                {signatures.agents.map((agent) => {
                                    const own =
                                        agent.preview !== signatures.company;

                                    return (
                                        <li
                                            key={agent.id}
                                            className="grid gap-4 p-4"
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="grid min-w-0 gap-0.5">
                                                    <p className="truncate text-sm font-medium">
                                                        {agent.name}
                                                    </p>
                                                    <p className="text-muted-foreground truncate text-xs">
                                                        {[
                                                            agent.role,
                                                            agent.email,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </p>
                                                    {editing !== agent.id && (
                                                        <p className="text-muted-foreground mt-1 text-xs whitespace-pre-line">
                                                            {own
                                                                ? agent.preview
                                                                : t(
                                                                      'support.signatures.uses_company',
                                                                  )}
                                                        </p>
                                                    )}
                                                </div>
                                                {editing !== agent.id && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEditing(agent.id)
                                                        }
                                                    >
                                                        <PenLine aria-hidden />
                                                        {t(
                                                            'support.signatures.edit',
                                                        )}
                                                    </Button>
                                                )}
                                            </div>
                                            {editing === agent.id && (
                                                <SignatureForm
                                                    form={SupportSettingsController.updateAgentSignature.form(
                                                        agent.id,
                                                    )}
                                                    profile={agent.profile}
                                                    parts={signatures}
                                                    accountName={agent.name}
                                                    onSaved={() =>
                                                        setEditing(null)
                                                    }
                                                    onCancel={() =>
                                                        setEditing(null)
                                                    }
                                                />
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    </div>
                </SectionCard>

                <SectionCard
                    title={t('support.settings.departments')}
                    info={t('support.settings.departments_help')}
                >
                    <div className="grid gap-4 sm:gap-6">
                        {departments.map((department) => (
                            <Form
                                key={department.id}
                                {...SupportSettingsController.updateDepartment.form(
                                    department.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="grid gap-3 rounded-lg border p-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="flex items-center justify-between gap-3">
                                            <Input
                                                name="name"
                                                defaultValue={department.name}
                                                aria-label={t(
                                                    'support.settings.name',
                                                )}
                                                maxLength={120}
                                                required
                                                placeholder={t(
                                                    'support.signatures.department_placeholder',
                                                )}
                                            />
                                            {!department.is_active && (
                                                <StatusPill
                                                    tone="neutral"
                                                    label={t(
                                                        'support.settings.off',
                                                    )}
                                                />
                                            )}
                                        </div>
                                        <InputError message={errors.name} />
                                        <Input
                                            name="description"
                                            defaultValue={
                                                department.description ?? ''
                                            }
                                            placeholder={t(
                                                'support.settings.description_placeholder',
                                            )}
                                            maxLength={1000}
                                        />
                                        <div className="grid gap-1">
                                            <span className="text-xs font-medium">
                                                {t('support.settings.members')}
                                            </span>
                                            <MemberPicker
                                                people={agents}
                                                initial={department.members.map(
                                                    (member) => member.value,
                                                )}
                                            />
                                            <InputError
                                                message={errors.members}
                                            />
                                        </div>
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="hidden"
                                                name="is_active"
                                                value="0"
                                            />
                                            <input
                                                type="checkbox"
                                                name="is_active"
                                                value="1"
                                                defaultChecked={
                                                    department.is_active
                                                }
                                                className="accent-brand"
                                            />
                                            {t('support.settings.active')}
                                        </label>
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                            className="w-fit"
                                        >
                                            {processing && <Spinner />}
                                            {t('support.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ))}

                        <Form
                            {...SupportSettingsController.storeDepartment.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="grid gap-2"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <Label htmlFor="new-department">
                                        {t('support.settings.add_department')}
                                    </Label>
                                    <div className="flex gap-2">
                                        <Input
                                            id="new-department"
                                            name="name"
                                            maxLength={120}
                                            required
                                            placeholder={t(
                                                'support.signatures.department_placeholder',
                                            )}
                                        />
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('support.settings.add')}
                                        </Button>
                                    </div>
                                    <InputError message={errors.name} />
                                </>
                            )}
                        </Form>
                    </div>
                </SectionCard>

                <SectionCard
                    title={t('support.settings.categories')}
                    info={t('support.settings.categories_help')}
                >
                    <div className="grid gap-4">
                        {categories.map((category) => (
                            <Form
                                key={category.id}
                                {...SupportSettingsController.updateCategory.form(
                                    category.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="grid gap-3 rounded-lg border p-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <div className="grid gap-2 sm:grid-cols-2">
                                            <Input
                                                name="name"
                                                defaultValue={category.name}
                                                aria-label={t(
                                                    'support.settings.name',
                                                )}
                                                maxLength={120}
                                                required
                                                placeholder={t(
                                                    'placeholder.support_category',
                                                )}
                                            />
                                            <Input
                                                name="name_bn"
                                                defaultValue={
                                                    category.name_bn ?? ''
                                                }
                                                aria-label={t(
                                                    'support.settings.name_bn',
                                                )}
                                                placeholder={t(
                                                    'support.settings.name_bn',
                                                )}
                                                maxLength={120}
                                            />
                                        </div>
                                        <InputError message={errors.name} />
                                        <NativeSelect
                                            name="department"
                                            aria-label={t(
                                                'support.fields.department',
                                            )}
                                            defaultValue={
                                                category.department ?? ''
                                            }
                                        >
                                            <option value="">
                                                {t('support.settings.unrouted')}
                                            </option>
                                            {departments.map((department) => (
                                                <option
                                                    key={department.id}
                                                    value={department.id}
                                                >
                                                    {department.name}
                                                </option>
                                            ))}
                                        </NativeSelect>
                                        <fieldset className="flex flex-wrap gap-3">
                                            <legend className="mb-1 text-xs font-medium">
                                                {t('support.settings.related')}
                                            </legend>
                                            {relatedKinds.map((kind) => (
                                                <label
                                                    key={kind}
                                                    className="flex items-center gap-2 text-sm"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        name="related_kinds[]"
                                                        value={kind}
                                                        defaultChecked={category.related_kinds.includes(
                                                            kind,
                                                        )}
                                                        className="accent-brand"
                                                    />
                                                    {t(
                                                        `support.related.${kind}`,
                                                    )}
                                                </label>
                                            ))}
                                        </fieldset>
                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="hidden"
                                                name="is_active"
                                                value="0"
                                            />
                                            <input
                                                type="checkbox"
                                                name="is_active"
                                                value="1"
                                                defaultChecked={
                                                    category.is_active
                                                }
                                                className="accent-brand"
                                            />
                                            {t('support.settings.active')}
                                        </label>
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                            className="w-fit"
                                        >
                                            {processing && <Spinner />}
                                            {t('support.settings.save')}
                                        </Button>
                                    </>
                                )}
                            </Form>
                        ))}
                    </div>
                </SectionCard>
            </PageContainer>
        </>
    );
}

SupportSettings.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: supportIndex() }],
};

/**
 * New tickets straight to the least busy agent, and which agents are taking
 * them. Each switch saves at once; an agent switched off (on leave, off shift)
 * keeps their tickets but gets no new ones.
 */
function AutomaticAssignment({
    automatic,
    agents,
}: {
    automatic: boolean;
    agents: SupportOption[];
}) {
    const { t } = useTranslation();
    const [saving, setSaving] = useState<string | null>(null);
    const answering = agents.filter(
        (agent) => agent.answers !== false && agent.pool,
    );
    // Everyone not away stays "taking", including people outside this list.
    const taking = agents
        .filter((agent) => !agent.away)
        .map((agent) => agent.value);

    const save = (
        key: string,
        next: { automatic: boolean; taking: string[] },
    ) => {
        setSaving(key);
        router.put(SupportSettingsController.updateAssignment.url(), next, {
            preserveScroll: true,
            onFinish: () => setSaving(null),
        });
    };

    return (
        <SectionCard
            title={t('support.assignment.settings_title')}
            info={t('support.assignment.settings_help')}
        >
            <div className="grid gap-4">
                <div className="flex items-start gap-3 rounded-lg border p-4 sm:gap-4">
                    <span className="bg-brand/10 text-brand mt-0.5 rounded-md p-2">
                        <Shuffle className="size-4" aria-hidden />
                    </span>
                    <div className="grid flex-1 gap-1">
                        <p className="text-sm font-medium">
                            {t('support.assignment.automatic')}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {t('support.assignment.automatic_help')}
                        </p>
                    </div>
                    <ToggleSwitch
                        checked={automatic}
                        onCheckedChange={(checked) =>
                            save('automatic', { automatic: checked, taking })
                        }
                        label={t('support.assignment.automatic')}
                        busy={saving === 'automatic'}
                    />
                </div>

                {answering.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('support.assignment.no_agents')}
                    </p>
                ) : (
                    <ul
                        className={
                            automatic
                                ? 'divide-y rounded-lg border'
                                : 'divide-y rounded-lg border opacity-60'
                        }
                    >
                        {answering.map((agent) => (
                            <li
                                key={agent.value}
                                // On a phone the name keeps the row's width:
                                // the status sits under it, the switch at the
                                // end.
                                className="flex items-center gap-3 px-4 py-3 max-sm:grid max-sm:grid-cols-[auto_minmax(0,1fr)_auto] max-sm:gap-y-1.5"
                            >
                                <PersonAvatar
                                    name={agent.label}
                                    staff
                                    className="max-sm:row-span-2"
                                />
                                <div className="grid min-w-0 flex-1">
                                    <span className="truncate text-sm font-medium">
                                        {agent.label}
                                    </span>
                                    <span className="text-muted-foreground truncate text-xs">
                                        {[
                                            agent.note,
                                            t('support.assignment.open_count', {
                                                count: String(agent.load ?? 0),
                                            }),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </div>
                                <StatusPill
                                    tone={agent.away ? 'neutral' : 'success'}
                                    label={
                                        agent.away
                                            ? t('support.assignment.away')
                                            : t('support.assignment.taking')
                                    }
                                    className="max-sm:col-start-2 max-sm:row-start-2"
                                />
                                <ToggleSwitch
                                    className="max-sm:col-start-3 max-sm:row-span-2 max-sm:row-start-1"
                                    checked={!agent.away}
                                    disabled={!automatic}
                                    onCheckedChange={(checked) =>
                                        save(agent.value, {
                                            automatic,
                                            taking: checked
                                                ? [...taking, agent.value]
                                                : taking.filter(
                                                      (id) =>
                                                          id !== agent.value,
                                                  ),
                                        })
                                    }
                                    label={t('support.assignment.taking_for', {
                                        name: agent.label,
                                    })}
                                    busy={saving === agent.value}
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </SectionCard>
    );
}
