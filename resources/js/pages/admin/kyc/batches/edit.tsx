import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useId, useState } from 'react';
import type { ReactNode } from 'react';
import {
    ArrowDown,
    ArrowUp,
    Copy,
    Eye,
    Plus,
    Power,
    Star,
    Trash2,
    Upload,
} from '@/components/icons';
import NativeSelect from '@/components/forms/native-select';
import InfoTip from '@/components/info-tip';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import StructureOutline from '@/components/kyc/structure-outline';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import {
    active,
    clone,
    defaultMethod,
    index,
    preview,
    publish,
    structure,
    update,
} from '@/routes/admin/kyc/batch-builder';
import { settings as settingsHub } from '@/routes/admin';
import type {
    KycBatchRule,
    KycBuilderBatch,
    KycOutline,
    KycBuilderGroup,
    KycBuilderRequirement,
    KycBuilderSlot,
    SelectOption,
} from '@/types';

type Options = {
    audiences: SelectOption[];
    selfie_modes: SelectOption[];
    rules: SelectOption[];
    evidence_types: SelectOption[];
    packages: SelectOption[];
    countries: SelectOption[];
    /** Supplier business types: how a batch for Suppliers is targeted. */
    business_types?: SelectOption[];
    /** A document's usual details, added in one click (2026-12-23). */
    slot_presets?: {
        key: string;
        label: string;
        label_bn: string;
        format: 'text' | 'date';
        sensitive: boolean;
    }[];
};

/** The formats a slot of each kind may be limited to. */
/** Kinds of evidence that are a file: their instructions are not shown (2026-12-18). */
const FILE_EVIDENCE: KycBuilderSlot['evidence'][] = ['file', 'image', 'pdf'];

const FORMATS: Record<string, { value: string; label: string }[]> = {
    image: [
        { value: 'image/jpeg', label: 'JPEG' },
        { value: 'image/png', label: 'PNG' },
    ],
    pdf: [{ value: 'application/pdf', label: 'PDF' }],
    file: [
        { value: 'image/jpeg', label: 'JPEG' },
        { value: 'image/png', label: 'PNG' },
        { value: 'application/pdf', label: 'PDF' },
    ],
};

const newSlot = (): KycBuilderSlot => ({
    id: null,
    label: '',
    label_bn: null,
    instructions: null,
    instructions_bn: null,
    required: true,
    evidence: 'image',
    mimes: [],
    max_kb: null,
    value_label: null,
    value_label_bn: null,
    format: 'text',
    sensitive: false,
});

const newRequirement = (): KycBuilderRequirement => ({
    id: null,
    name: '',
    name_bn: null,
    instructions: null,
    instructions_bn: null,
    required: true,
    enabled: true,
    slots: [newSlot()],
});

/**
 * A requirement's place in its group, as one choice: owed, offered, or kept
 * configured but left out of what applicants are asked for.
 */
type RequirementStatus = 'required' | 'optional' | 'off';

function statusOf(requirement: KycBuilderRequirement): RequirementStatus {
    if (requirement.enabled === false) {
        return 'off';
    }

    return requirement.required ? 'required' : 'optional';
}

const newGroup = (): KycBuilderGroup => ({
    id: null,
    name: '',
    name_bn: null,
    description: null,
    description_bn: null,
    selector_label: null,
    selector_label_bn: null,
    rule: 'all',
    minimum: null,
    required: true,
    requirements: [newRequirement()],
});

function move<T>(list: T[], from: number, to: number): T[] {
    if (to < 0 || to >= list.length) {
        return list;
    }

    const next = [...list];
    const [item] = next.splice(from, 1);
    next.splice(to, 0, item);

    return next;
}

function Field({
    label,
    hint,
    info,
    children,
    className,
}: {
    label: string;
    hint?: string;
    /** A rule of this field, behind a mark beside its label. */
    info?: string;
    children: (id: string) => ReactNode;
    className?: string;
}) {
    const id = useId();

    return (
        <div className={className ?? 'space-y-1.5'}>
            <div className="flex items-center gap-1.5">
                <Label htmlFor={id}>{label}</Label>
                {info && <InfoTip text={info} />}
            </div>
            {children(id)}
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
        </div>
    );
}

function Check({
    checked,
    onChange,
    children,
    disabled,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    children: ReactNode;
    disabled?: boolean;
}) {
    return (
        <label className="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                checked={checked}
                disabled={disabled}
                onChange={(event) => onChange(event.target.checked)}
                className="accent-brand size-4"
            />
            {children}
        </label>
    );
}

/**
 * The KYC batch builder (D30): a batch's details, then its groups, the
 * requirements in each, and the evidence slots of each requirement.
 *
 * Everything is edited on the *live* structure and saved with one button; nothing
 * an applicant sees changes until the batch is published, and a round already open
 * keeps the version it was opened on. The page says plainly when the two differ,
 * and lists — in one place — whatever would stop the batch being published.
 *
 * Whether a batch can be completed is decided by the server when it is published.
 * This page only sends what the administrator built.
 */
export default function KycBatchBuilder({
    batch,
    groups: savedGroups,
    problems,
    options,
    can,
    outline,
}: {
    batch: KycBuilderBatch;
    groups: KycBuilderGroup[];
    problems: string[];
    options: Options;
    /** The saved structure drawn as a tree: groups, options, evidence slots. */
    outline: KycOutline;
    /** What this viewer may do with this batch. */
    can: { create: boolean; update: boolean; activate: boolean };
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [groups, setGroups] = useState<KycBuilderGroup[]>(savedGroups);
    const [details, setDetails] = useState({
        name: batch.name,
        name_bn: batch.name_bn ?? '',
        description: batch.description ?? '',
        description_bn: batch.description_bn ?? '',
        audience: batch.audience,
        selfie_mode: batch.selfie_mode,
        selfie_allows_upload: batch.selfie_allows_upload,
        rules: batch.rules,
    });
    const [busy, setBusy] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    // What the server saved replaces what is on screen: new items get their ids.
    useEffect(() => setGroups(savedGroups), [savedGroups]);
    useEffect(
        () =>
            setDetails({
                name: batch.name,
                name_bn: batch.name_bn ?? '',
                description: batch.description ?? '',
                description_bn: batch.description_bn ?? '',
                audience: batch.audience,
                selfie_mode: batch.selfie_mode,
                selfie_allows_upload: batch.selfie_allows_upload,
                rules: batch.rules,
            }),
        [batch],
    );

    const dirty = JSON.stringify(groups) !== JSON.stringify(savedGroups);

    const request = (
        key: string,
        run: (callbacks: {
            preserveScroll: boolean;
            onStart: () => void;
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
        }) => void,
    ) =>
        run({
            preserveScroll: true,
            onStart: () => {
                setBusy(key);
                setErrors({});
            },
            onError: (failed) => setErrors(failed),
            onFinish: () => setBusy(null),
        });

    const mutate = (change: (draft: KycBuilderGroup[]) => void) =>
        setGroups((current) => {
            const draft = structuredClone(current);
            change(draft);

            return draft;
        });

    const errorLines = Object.entries(errors).flatMap(([, message]) =>
        Array.isArray(message) ? message : [message],
    );

    const isPublishable = problems.length === 0;

    return (
        <>
            <Head title={t('kyc.builder.title_edit')} />

            <PageContainer>
                <PageHeader
                    back={{
                        href: index(),
                        label: t('kyc.builder.back_to_list'),
                    }}
                    title={batch.name}
                    description={t('kyc.builder.title_edit')}
                    meta={
                        <>
                            <StatusPill
                                tone={batch.is_active ? 'success' : 'neutral'}
                                label={t(
                                    batch.is_active
                                        ? 'kyc.builder.status_active'
                                        : 'kyc.builder.status_off',
                                )}
                            />
                            {batch.is_default && (
                                <StatusPill
                                    tone="info"
                                    icon={Star}
                                    label={t('kyc.builder.default_badge')}
                                />
                            )}
                            <StatusPill
                                tone={
                                    batch.published_version === 0
                                        ? 'neutral'
                                        : batch.has_unpublished_changes
                                          ? 'warning'
                                          : 'success'
                                }
                                label={
                                    batch.published_version === 0
                                        ? t('kyc.builder.not_published')
                                        : batch.has_unpublished_changes
                                          ? t('kyc.builder.unpublished_changes')
                                          : t('kyc.builder.version', {
                                                version:
                                                    batch.published_version,
                                            })
                                }
                            />
                        </>
                    }
                />

                {/* On a phone the batch's actions are one row that scrolls
                    sideways to the screen's edges, rather than a ragged pile;
                    the wrapper keeps the page's spacing round it. */}
                <div>
                    <div className="flex flex-wrap gap-2 max-sm:-mx-4 max-sm:-my-1 max-sm:scrollbar-none max-sm:flex-nowrap max-sm:overflow-x-auto max-sm:px-4 max-sm:py-1 max-sm:*:shrink-0">
                        <Button variant="outline" size="sm" asChild>
                            <Link href={preview(batch.id)}>
                                <Eye className="size-4" aria-hidden="true" />
                                {t('kyc.builder.preview')}
                            </Link>
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={busy !== null || !can.create}
                            onClick={() =>
                                request('clone', (callbacks) =>
                                    router.post(
                                        clone.url(batch.id),
                                        {},
                                        callbacks,
                                    ),
                                )
                            }
                        >
                            <Copy className="size-4" aria-hidden="true" />
                            {t('kyc.builder.clone')}
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={
                                busy !== null ||
                                !can.activate ||
                                dirty ||
                                !isPublishable ||
                                (batch.published_version > 0 &&
                                    !batch.has_unpublished_changes)
                            }
                            onClick={() =>
                                request('publish', (callbacks) =>
                                    router.post(
                                        publish.url(batch.id),
                                        {},
                                        callbacks,
                                    ),
                                )
                            }
                        >
                            {busy === 'publish' ? (
                                <Spinner className="size-4" />
                            ) : (
                                <Upload className="size-4" aria-hidden="true" />
                            )}
                            {t('kyc.builder.publish')}
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={
                                busy !== null ||
                                !can.activate ||
                                dirty ||
                                (!batch.is_active && !isPublishable)
                            }
                            onClick={async () => {
                                if (
                                    batch.is_active &&
                                    !(await confirm({
                                        confirmLabel: t(
                                            'kyc.builder.deactivate',
                                        ),
                                    }))
                                ) {
                                    return;
                                }

                                request('active', (callbacks) =>
                                    router.patch(
                                        active.url(batch.id),
                                        { is_active: !batch.is_active },
                                        callbacks,
                                    ),
                                );
                            }}
                        >
                            <Power className="size-4" aria-hidden="true" />
                            {t(
                                batch.is_active
                                    ? 'kyc.builder.deactivate'
                                    : 'kyc.builder.activate',
                            )}
                        </Button>
                        {batch.is_active && (
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={busy !== null || !can.activate}
                                onClick={() =>
                                    request('default', (callbacks) =>
                                        router.patch(
                                            defaultMethod.url(batch.id),
                                            { is_default: !batch.is_default },
                                            callbacks,
                                        ),
                                    )
                                }
                            >
                                <Star className="size-4" aria-hidden="true" />
                                {t(
                                    batch.is_default
                                        ? 'kyc.builder.remove_default'
                                        : 'kyc.builder.make_default',
                                )}
                            </Button>
                        )}
                    </div>
                </div>

                {dirty && (
                    <p role="status" className="text-muted-foreground text-xs">
                        {t('kyc.builder.save_before_publishing')}
                    </p>
                )}

                {(problems.length > 0 || errorLines.length > 0) && (
                    <Notice
                        tone="warning"
                        role="alert"
                        title={t('kyc.builder.problems_title')}
                    >
                        <ul className="list-disc space-y-0.5 pl-5">
                            {[...errorLines, ...problems].map((line, i) => (
                                <li key={`${i}-${line}`}>{line}</li>
                            ))}
                        </ul>
                    </Notice>
                )}

                <SectionCard
                    title={t('kyc.builder.outline_title')}
                    info={t('kyc.builder.outline_help')}
                >
                    <StructureOutline
                        outline={outline}
                        selfie={batch.selfie_mode}
                    />
                </SectionCard>

                <SectionCard
                    title={t('kyc.builder.details_title')}
                    info={t('kyc.builder.details_help')}
                >
                    <fieldset disabled={!can.update} className="contents">
                        <form
                            className="grid grid-cols-1 gap-4 sm:grid-cols-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                request('details', (callbacks) =>
                                    router.patch(
                                        update.url(batch.id),
                                        details as never,
                                        callbacks,
                                    ),
                                );
                            }}
                        >
                            <Field label={t('kyc.builder.name')}>
                                {(id) => (
                                    <Input
                                        id={id}
                                        value={details.name}
                                        required
                                        maxLength={120}
                                        onChange={(event) =>
                                            setDetails({
                                                ...details,
                                                name: event.target.value,
                                            })
                                        }
                                        placeholder={t('placeholder.kyc_set')}
                                    />
                                )}
                            </Field>
                            <Field label={t('kyc.builder.name_bn')}>
                                {(id) => (
                                    <Input
                                        id={id}
                                        lang="bn"
                                        value={details.name_bn}
                                        maxLength={120}
                                        onChange={(event) =>
                                            setDetails({
                                                ...details,
                                                name_bn: event.target.value,
                                            })
                                        }
                                        placeholder={t(
                                            'placeholder.kyc_set_bn',
                                        )}
                                    />
                                )}
                            </Field>
                            <Field label={t('kyc.builder.description')}>
                                {(id) => (
                                    <textarea
                                        id={id}
                                        rows={2}
                                        maxLength={1000}
                                        value={details.description}
                                        onChange={(event) =>
                                            setDetails({
                                                ...details,
                                                description: event.target.value,
                                            })
                                        }
                                        className="border-input focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                        placeholder={t('placeholder.purpose')}
                                    />
                                )}
                            </Field>
                            <Field label={t('kyc.builder.description_bn')}>
                                {(id) => (
                                    <textarea
                                        id={id}
                                        lang="bn"
                                        rows={2}
                                        maxLength={1000}
                                        value={details.description_bn}
                                        onChange={(event) =>
                                            setDetails({
                                                ...details,
                                                description_bn:
                                                    event.target.value,
                                            })
                                        }
                                        className="border-input focus-visible:border-ring focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                        placeholder={t(
                                            'placeholder.purpose_bn',
                                        )}
                                    />
                                )}
                            </Field>
                            <Field
                                label={t('kyc.builder.audience')}
                                info={t('kyc.builder.audience_help')}
                            >
                                {(id) => (
                                    <NativeSelect
                                        id={id}
                                        value={details.audience}
                                        onChange={(event) =>
                                            setDetails({
                                                ...details,
                                                audience: event.target
                                                    .value as typeof details.audience,
                                            })
                                        }
                                    >
                                        {options.audiences.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                )}
                            </Field>
                            <Field label={t('kyc.builder.selfie')}>
                                {(id) => (
                                    <NativeSelect
                                        id={id}
                                        value={details.selfie_mode}
                                        onChange={(event) =>
                                            setDetails({
                                                ...details,
                                                selfie_mode: event.target
                                                    .value as typeof details.selfie_mode,
                                            })
                                        }
                                    >
                                        {options.selfie_modes.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                )}
                            </Field>

                            {details.selfie_mode !== 'disabled' && (
                                <div className="sm:col-span-2">
                                    <Check
                                        checked={details.selfie_allows_upload}
                                        onChange={(checked) =>
                                            setDetails({
                                                ...details,
                                                selfie_allows_upload: checked,
                                            })
                                        }
                                    >
                                        {t('kyc.builder.selfie_upload')}
                                    </Check>
                                    <p className="text-muted-foreground mt-1 text-xs">
                                        {t('kyc.builder.selfie_upload_help')}
                                    </p>
                                </div>
                            )}

                            {
                                <fieldset className="space-y-2 sm:col-span-2">
                                    <legend className="text-sm font-medium">
                                        {t('kyc.builder.applicability')}
                                    </legend>
                                    <p className="text-muted-foreground text-xs">
                                        {t('kyc.builder.applicability_help')}
                                    </p>

                                    {details.rules.map((rule, i) => (
                                        <RuleRow
                                            key={i}
                                            rule={rule}
                                            options={options}
                                            audience={details.audience}
                                            onChange={(next) =>
                                                setDetails({
                                                    ...details,
                                                    rules: details.rules.map(
                                                        (one, at) =>
                                                            at === i
                                                                ? next
                                                                : one,
                                                    ),
                                                })
                                            }
                                            onRemove={() =>
                                                setDetails({
                                                    ...details,
                                                    rules: details.rules.filter(
                                                        (_, at) => at !== i,
                                                    ),
                                                })
                                            }
                                        />
                                    ))}

                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setDetails({
                                                ...details,
                                                rules: [
                                                    ...details.rules,
                                                    {
                                                        package: null,
                                                        country: null,
                                                        business_type: null,
                                                    },
                                                ],
                                            })
                                        }
                                    >
                                        <Plus
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        {t('kyc.builder.add_rule')}
                                    </Button>
                                </fieldset>
                            }

                            <div className="sm:col-span-2">
                                <Button
                                    type="submit"
                                    disabled={busy !== null}
                                    className="w-full sm:w-auto"
                                >
                                    {busy === 'details' && <Spinner />}
                                    {t('kyc.builder.save_details')}
                                </Button>
                            </div>
                        </form>
                    </fieldset>
                </SectionCard>

                <SectionCard
                    title={t('kyc.builder.groups_title')}
                    actions={
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                mutate((draft) => {
                                    draft.push(newGroup());
                                })
                            }
                        >
                            <Plus className="size-4" aria-hidden="true" />
                            {t('kyc.builder.add_group')}
                        </Button>
                    }
                >
                    <fieldset
                        disabled={!can.update}
                        className="m-0 min-w-0 border-0 p-0"
                    >
                        <div className="space-y-4 sm:space-y-6">
                            {groups.length === 0 && (
                                <p className="text-muted-foreground text-sm">
                                    {t('kyc.builder.empty_groups')}
                                </p>
                            )}

                            {groups.map((group, gi) => (
                                <GroupEditor
                                    key={group.id ?? `new-${gi}`}
                                    group={group}
                                    position={gi}
                                    total={groups.length}
                                    options={options}
                                    mutate={(change) =>
                                        mutate((draft) =>
                                            change(draft[gi], draft),
                                        )
                                    }
                                    onMove={(to) =>
                                        mutate((draft) => {
                                            const moved = move(draft, gi, to);
                                            draft.splice(
                                                0,
                                                draft.length,
                                                ...moved,
                                            );
                                        })
                                    }
                                    onRemove={() =>
                                        mutate((draft) => {
                                            draft.splice(gi, 1);
                                        })
                                    }
                                />
                            ))}

                            <div className="flex flex-wrap items-center gap-3">
                                <Button
                                    type="button"
                                    disabled={busy !== null || !dirty}
                                    className="w-full sm:w-auto"
                                    onClick={() =>
                                        request('structure', (callbacks) =>
                                            router.put(
                                                structure.url(batch.id),
                                                { groups } as never,
                                                callbacks,
                                            ),
                                        )
                                    }
                                >
                                    {busy === 'structure' && <Spinner />}
                                    {t('kyc.builder.save_structure')}
                                </Button>
                                {dirty && (
                                    <span className="text-muted-foreground text-xs">
                                        {t('kyc.builder.unsaved')}
                                    </span>
                                )}
                            </div>
                        </div>
                    </fieldset>
                </SectionCard>
            </PageContainer>
        </>
    );
}

function RuleRow({
    rule,
    options,
    onChange,
    onRemove,
    audience,
}: {
    rule: KycBatchRule;
    options: Options;
    onChange: (rule: KycBatchRule) => void;
    onRemove: () => void;
    /** A package is a Partner notion; a business type a Supplier one. */
    audience: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-wrap items-end gap-2">
            {audience !== 'account' &&
                (options.business_types ?? []).length > 0 && (
                    <Field
                        label={t('kyc.batches.rules.business_type')}
                        className="min-w-40 flex-1 space-y-1.5"
                    >
                        {(id) => (
                            <NativeSelect
                                id={id}
                                value={rule.business_type ?? ''}
                                onChange={(event) =>
                                    onChange({
                                        ...rule,
                                        business_type:
                                            event.target.value || null,
                                    })
                                }
                            >
                                <option value="">
                                    {t('kyc.batches.rules.any_business_type')}
                                </option>
                                {(options.business_types ?? []).map(
                                    (option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ),
                                )}
                            </NativeSelect>
                        )}
                    </Field>
                )}
            {audience !== 'supplier' && (
                <Field
                    label={t('kyc.builder.package')}
                    className="min-w-40 flex-1 space-y-1.5"
                >
                    {(id) => (
                        <NativeSelect
                            id={id}
                            value={rule.package ?? ''}
                            onChange={(event) =>
                                onChange({
                                    ...rule,
                                    package: event.target.value || null,
                                })
                            }
                        >
                            <option value="">
                                {t('kyc.builder.any_package')}
                            </option>
                            {options.packages.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </Field>
            )}
            <Field
                label={t('kyc.builder.country')}
                className="min-w-40 flex-1 space-y-1.5"
            >
                {(id) => (
                    <NativeSelect
                        id={id}
                        value={rule.country ?? ''}
                        onChange={(event) =>
                            onChange({
                                ...rule,
                                country: event.target.value || null,
                            })
                        }
                    >
                        <option value="">{t('kyc.builder.any_country')}</option>
                        {options.countries.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </NativeSelect>
                )}
            </Field>
            <Button
                type="button"
                variant="ghost"
                size="icon"
                onClick={onRemove}
                aria-label={t('kyc.builder.remove')}
            >
                <Trash2 className="size-4" />
            </Button>
        </div>
    );
}

function Mover({
    position,
    total,
    onMove,
    onRemove,
    label,
}: {
    position: number;
    total: number;
    onMove: (to: number) => void;
    onRemove: () => void;
    label: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex items-center gap-1">
            <Button
                type="button"
                variant="ghost"
                size="icon"
                className="size-7"
                disabled={position === 0}
                onClick={() => onMove(position - 1)}
                aria-label={`${t('kyc.builder.move_up')}: ${label}`}
            >
                <ArrowUp className="size-3.5" />
            </Button>
            <Button
                type="button"
                variant="ghost"
                size="icon"
                className="size-7"
                disabled={position === total - 1}
                onClick={() => onMove(position + 1)}
                aria-label={`${t('kyc.builder.move_down')}: ${label}`}
            >
                <ArrowDown className="size-3.5" />
            </Button>
            <Button
                type="button"
                variant="ghost"
                size="icon"
                className="size-7"
                onClick={onRemove}
                aria-label={`${t('kyc.builder.remove')}: ${label}`}
            >
                <Trash2 className="size-3.5" />
            </Button>
        </div>
    );
}

function GroupEditor({
    group,
    position,
    total,
    options,
    mutate,
    onMove,
    onRemove,
}: {
    group: KycBuilderGroup;
    position: number;
    total: number;
    options: Options;
    mutate: (
        change: (group: KycBuilderGroup, all: KycBuilderGroup[]) => void,
    ) => void;
    onMove: (to: number) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const label = group.name || t('kyc.builder.group');

    return (
        <section
            aria-label={label}
            className="space-y-4 rounded-xl border p-3 sm:p-4"
        >
            <div className="flex items-start justify-between gap-3">
                <h3 className="text-sm font-semibold">
                    {t('kyc.builder.group')} {position + 1}
                </h3>
                <Mover
                    position={position}
                    total={total}
                    onMove={onMove}
                    onRemove={onRemove}
                    label={label}
                />
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <Field label={t('kyc.builder.group_name')}>
                    {(id) => (
                        <Input
                            id={id}
                            value={group.name}
                            maxLength={120}
                            onChange={(event) =>
                                mutate((g) => {
                                    g.name = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_group')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.name_bn')}>
                    {(id) => (
                        <Input
                            id={id}
                            lang="bn"
                            value={group.name_bn ?? ''}
                            maxLength={120}
                            onChange={(event) =>
                                mutate((g) => {
                                    g.name_bn = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_group_bn')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.description')}>
                    {(id) => (
                        <Input
                            id={id}
                            value={group.description ?? ''}
                            maxLength={500}
                            onChange={(event) =>
                                mutate((g) => {
                                    g.description = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.purpose')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.description_bn')}>
                    {(id) => (
                        <Input
                            id={id}
                            lang="bn"
                            value={group.description_bn ?? ''}
                            maxLength={500}
                            onChange={(event) =>
                                mutate((g) => {
                                    g.description_bn = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.purpose_bn')}
                        />
                    )}
                </Field>
                <Field
                    label={t('kyc.builder.group_rule')}
                    hint={t(`kyc.builder.group_rule_help_${group.rule}`)}
                >
                    {(id) => (
                        <NativeSelect
                            id={id}
                            value={group.rule}
                            onChange={(event) =>
                                mutate((g) => {
                                    g.rule = event.target
                                        .value as KycBuilderGroup['rule'];
                                    g.minimum =
                                        g.rule === 'min'
                                            ? (g.minimum ?? 2)
                                            : null;
                                })
                            }
                        >
                            {options.rules.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </Field>
                {group.rule !== 'all' && (
                    <>
                        <Field
                            label={t('kyc.builder.selector_label')}
                            info={t('kyc.builder.selector_label_help')}
                        >
                            {(id) => (
                                <Input
                                    id={id}
                                    value={group.selector_label ?? ''}
                                    maxLength={120}
                                    placeholder={t('kyc.batch_form.select_one')}
                                    onChange={(event) =>
                                        mutate((g) => {
                                            g.selector_label =
                                                event.target.value;
                                        })
                                    }
                                />
                            )}
                        </Field>
                        <Field label={t('kyc.builder.selector_label_bn')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    lang="bn"
                                    value={group.selector_label_bn ?? ''}
                                    maxLength={120}
                                    onChange={(event) =>
                                        mutate((g) => {
                                            g.selector_label_bn =
                                                event.target.value;
                                        })
                                    }
                                    placeholder={t('placeholder.kyc_choose_bn')}
                                />
                            )}
                        </Field>
                    </>
                )}
                {group.rule === 'min' && (
                    <Field label={t('kyc.builder.group_minimum')}>
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                min={1}
                                max={20}
                                value={group.minimum ?? ''}
                                onChange={(event) =>
                                    mutate((g) => {
                                        g.minimum = event.target.value
                                            ? Number(event.target.value)
                                            : null;
                                    })
                                }
                                placeholder="1"
                            />
                        )}
                    </Field>
                )}
                <div className="flex items-end">
                    <Check
                        checked={group.required}
                        onChange={(checked) =>
                            mutate((g) => {
                                g.required = checked;
                            })
                        }
                    >
                        {t('kyc.builder.group_required')}
                    </Check>
                </div>
            </div>

            <div className="space-y-4">
                {group.requirements.length === 0 && (
                    <p className="text-muted-foreground text-sm">
                        {t('kyc.builder.empty_requirements')}
                    </p>
                )}

                {group.requirements.map((requirement, ri) => (
                    <RequirementEditor
                        key={requirement.id ?? `new-${ri}`}
                        requirement={requirement}
                        position={ri}
                        total={group.requirements.length}
                        // "Required" only means something in an all-required group;
                        // elsewhere every option counts towards the minimum.
                        showRequired={group.rule === 'all'}
                        mutate={(change) =>
                            mutate((g) => change(g.requirements[ri]))
                        }
                        onMove={(to) =>
                            mutate((g) => {
                                g.requirements = move(g.requirements, ri, to);
                            })
                        }
                        onRemove={() =>
                            mutate((g) => {
                                g.requirements.splice(ri, 1);
                            })
                        }
                        options={options}
                    />
                ))}

                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() =>
                        mutate((g) => {
                            g.requirements.push(newRequirement());
                        })
                    }
                >
                    <Plus className="size-4" aria-hidden="true" />
                    {t('kyc.builder.add_requirement')}
                </Button>
            </div>
        </section>
    );
}

function RequirementEditor({
    requirement,
    position,
    total,
    showRequired,
    options,
    mutate,
    onMove,
    onRemove,
}: {
    requirement: KycBuilderRequirement;
    position: number;
    total: number;
    showRequired: boolean;
    options: Options;
    mutate: (change: (requirement: KycBuilderRequirement) => void) => void;
    onMove: (to: number) => void;
    onRemove: () => void;
}) {
    const { t, locale } = useTranslation();
    const label = requirement.name || t('kyc.builder.requirement');
    // Outside an all-required group an option is simply offered or off.
    const status: RequirementStatus = showRequired
        ? statusOf(requirement)
        : requirement.enabled === false
          ? 'off'
          : 'optional';

    return (
        <div className="bg-surface-subtle space-y-3 rounded-lg border p-3">
            <div className="flex items-start justify-between gap-3">
                <h4 className="flex items-center gap-2 text-sm font-medium">
                    {t('kyc.builder.requirement')} {position + 1}
                    {status === 'off' && (
                        <StatusPill
                            tone="neutral"
                            label={t('kyc.builder.requirement_statuses.off')}
                        />
                    )}
                </h4>
                <Mover
                    position={position}
                    total={total}
                    onMove={onMove}
                    onRemove={onRemove}
                    label={label}
                />
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <Field label={t('kyc.builder.requirement_name')}>
                    {(id) => (
                        <Input
                            id={id}
                            value={requirement.name}
                            maxLength={120}
                            onChange={(event) =>
                                mutate((r) => {
                                    r.name = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_option')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.name_bn')}>
                    {(id) => (
                        <Input
                            id={id}
                            lang="bn"
                            value={requirement.name_bn ?? ''}
                            maxLength={120}
                            onChange={(event) =>
                                mutate((r) => {
                                    r.name_bn = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_option_bn')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.instructions')}>
                    {(id) => (
                        <Input
                            id={id}
                            value={requirement.instructions ?? ''}
                            maxLength={1000}
                            onChange={(event) =>
                                mutate((r) => {
                                    r.instructions = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_how')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.instructions_bn')}>
                    {(id) => (
                        <Input
                            id={id}
                            lang="bn"
                            value={requirement.instructions_bn ?? ''}
                            maxLength={1000}
                            onChange={(event) =>
                                mutate((r) => {
                                    r.instructions_bn = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_how_bn')}
                        />
                    )}
                </Field>
                <Field
                    label={t('kyc.builder.requirement_status')}
                    hint={t(`kyc.builder.requirement_status_help.${status}`)}
                >
                    {(id) => (
                        <NativeSelect
                            id={id}
                            value={status}
                            data-test="requirement-status"
                            onChange={(event) =>
                                mutate((r) => {
                                    const next = event.target
                                        .value as RequirementStatus;
                                    r.enabled = next !== 'off';

                                    if (showRequired && next !== 'off') {
                                        r.required = next === 'required';
                                    }
                                })
                            }
                        >
                            {/* "Required" only means something in an
                                all-required group; elsewhere every option
                                counts towards the choice or the minimum. */}
                            {(showRequired
                                ? (['required', 'optional', 'off'] as const)
                                : (['optional', 'off'] as const)
                            ).map((option) => (
                                <option key={option} value={option}>
                                    {t(
                                        showRequired
                                            ? `kyc.builder.requirement_statuses.${option}`
                                            : `kyc.builder.requirement_statuses.${option === 'off' ? 'off' : 'on'}`,
                                    )}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </Field>
            </div>

            <div className="space-y-3">
                <p className="text-xs font-medium tracking-wide uppercase">
                    {t('kyc.builder.slots_title')}
                </p>

                {requirement.slots.length === 0 && (
                    <p className="text-muted-foreground text-sm">
                        {t('kyc.builder.empty_slots')}
                    </p>
                )}

                {requirement.slots.map((slot, si) => (
                    <SlotEditor
                        key={slot.id ?? `new-${si}`}
                        slot={slot}
                        position={si}
                        total={requirement.slots.length}
                        options={options}
                        mutate={(change) => mutate((r) => change(r.slots[si]))}
                        onMove={(to) =>
                            mutate((r) => {
                                r.slots = move(r.slots, si, to);
                            })
                        }
                        onRemove={() =>
                            mutate((r) => {
                                r.slots.splice(si, 1);
                            })
                        }
                    />
                ))}

                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            mutate((r) => {
                                r.slots.push(newSlot());
                            })
                        }
                    >
                        <Plus className="size-4" aria-hidden="true" />
                        {t('kyc.builder.add_slot')}
                    </Button>

                    {/* A document's usual details in one click: its number,
                        the name on it, its dates. Each is then like any other
                        item: renamed, required or optional, moved or removed
                        (Project Owner, 2026-12-23). */}
                    {(options.slot_presets ?? []).length > 0 && (
                        <span className="text-muted-foreground ml-1 text-sm">
                            {t('kyc.builder.quick_add')}
                        </span>
                    )}
                    {(options.slot_presets ?? []).map((preset) => (
                        <Button
                            key={preset.key}
                            type="button"
                            variant="ghost"
                            size="sm"
                            data-test={`kyc-builder-preset-${preset.key}`}
                            onClick={() =>
                                mutate((r) => {
                                    r.slots.push({
                                        ...newSlot(),
                                        label: preset.label,
                                        label_bn: preset.label_bn,
                                        evidence: 'value',
                                        format: preset.format,
                                        sensitive: preset.sensitive,
                                        value_label: preset.label,
                                        value_label_bn: preset.label_bn,
                                        required: true,
                                    });
                                })
                            }
                        >
                            <Plus className="size-3.5" aria-hidden="true" />
                            {locale === 'bn' ? preset.label_bn : preset.label}
                        </Button>
                    ))}
                </div>
            </div>
        </div>
    );
}

function SlotEditor({
    slot,
    position,
    total,
    options,
    mutate,
    onMove,
    onRemove,
}: {
    slot: KycBuilderSlot;
    position: number;
    total: number;
    options: Options;
    mutate: (change: (slot: KycBuilderSlot) => void) => void;
    onMove: (to: number) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const isFile = ['file', 'image', 'pdf'].includes(slot.evidence);
    const label = slot.label || t('kyc.builder.slot');

    return (
        <div className="bg-card space-y-3 rounded-md border p-3">
            <div className="flex items-start justify-between gap-3">
                <h5 className="text-sm font-medium">
                    {t('kyc.builder.slot')} {position + 1}
                </h5>
                <Mover
                    position={position}
                    total={total}
                    onMove={onMove}
                    onRemove={onRemove}
                    label={label}
                />
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <Field label={t('kyc.builder.slot_label')}>
                    {(id) => (
                        <Input
                            id={id}
                            value={slot.label}
                            maxLength={120}
                            onChange={(event) =>
                                mutate((s) => {
                                    s.label = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_side')}
                        />
                    )}
                </Field>
                <Field label={t('kyc.builder.name_bn')}>
                    {(id) => (
                        <Input
                            id={id}
                            lang="bn"
                            value={slot.label_bn ?? ''}
                            maxLength={120}
                            onChange={(event) =>
                                mutate((s) => {
                                    s.label_bn = event.target.value;
                                })
                            }
                            placeholder={t('placeholder.kyc_side_bn')}
                        />
                    )}
                </Field>
                {/* Shown to the applicant only under a typed answer: a file's
                    name and upload box say enough (2026-12-18). */}
                {!FILE_EVIDENCE.includes(slot.evidence) && (
                    <>
                        <Field label={t('kyc.builder.instructions')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    value={slot.instructions ?? ''}
                                    maxLength={500}
                                    onChange={(event) =>
                                        mutate((s) => {
                                            s.instructions = event.target.value;
                                        })
                                    }
                                    placeholder={t('placeholder.kyc_how')}
                                />
                            )}
                        </Field>
                        <Field label={t('kyc.builder.instructions_bn')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    lang="bn"
                                    value={slot.instructions_bn ?? ''}
                                    maxLength={500}
                                    onChange={(event) =>
                                        mutate((s) => {
                                            s.instructions_bn =
                                                event.target.value;
                                        })
                                    }
                                    placeholder={t('placeholder.kyc_how_bn')}
                                />
                            )}
                        </Field>
                    </>
                )}
                <Field label={t('kyc.builder.slot_evidence')}>
                    {(id) => (
                        <NativeSelect
                            id={id}
                            value={
                                slot.evidence === 'value' &&
                                slot.format === 'date'
                                    ? 'value_date'
                                    : slot.evidence === 'value' &&
                                        slot.sensitive
                                      ? 'value_sensitive'
                                      : slot.evidence
                            }
                            onChange={(event) =>
                                mutate((s) => {
                                    const kind = event.target.value;

                                    // A sensitive typed value is a typed value that is
                                    // masked on screen and revealed only on request.
                                    // A date is a typed value picked from Banij's
                                    // own calendar (D106).
                                    s.evidence = (
                                        kind === 'value_sensitive' ||
                                        kind === 'value_date'
                                            ? 'value'
                                            : kind
                                    ) as KycBuilderSlot['evidence'];
                                    s.sensitive = kind === 'value_sensitive';
                                    s.format =
                                        kind === 'value_date' ? 'date' : 'text';
                                    // The old formats may not suit the new kind.
                                    s.mimes = [];
                                })
                            }
                        >
                            {options.evidence_types
                                .flatMap((option) =>
                                    option.value === 'value'
                                        ? [
                                              option,
                                              {
                                                  value: 'value_sensitive',
                                                  label: t(
                                                      'kyc.builder.kind_sensitive',
                                                  ),
                                              },
                                              {
                                                  value: 'value_date',
                                                  label: t(
                                                      'kyc.builder.kind_date',
                                                  ),
                                              },
                                          ]
                                        : [option],
                                )
                                .map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                        </NativeSelect>
                    )}
                </Field>
                <div className="flex items-end">
                    <Check
                        checked={slot.required}
                        onChange={(checked) =>
                            mutate((s) => {
                                s.required = checked;
                            })
                        }
                    >
                        {t('kyc.builder.slot_required')}
                    </Check>
                </div>

                {isFile && (
                    <>
                        <fieldset className="space-y-1.5">
                            <legend className="text-sm font-medium">
                                {t('kyc.builder.slot_formats')}
                            </legend>
                            <div className="flex flex-wrap gap-4">
                                {FORMATS[slot.evidence].map((format) => (
                                    <Check
                                        key={format.value}
                                        checked={slot.mimes.includes(
                                            format.value,
                                        )}
                                        onChange={(checked) =>
                                            mutate((s) => {
                                                s.mimes = checked
                                                    ? [...s.mimes, format.value]
                                                    : s.mimes.filter(
                                                          (mime) =>
                                                              mime !==
                                                              format.value,
                                                      );
                                            })
                                        }
                                    >
                                        {format.label}
                                    </Check>
                                ))}
                            </div>
                            <p className="text-muted-foreground text-xs">
                                {t('kyc.builder.slot_formats_help')}
                            </p>
                        </fieldset>
                        <Field label={t('kyc.builder.slot_max')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    type="number"
                                    min={1}
                                    max={20}
                                    value={
                                        slot.max_kb
                                            ? Math.round(slot.max_kb / 1024)
                                            : ''
                                    }
                                    onChange={(event) =>
                                        mutate((s) => {
                                            s.max_kb = event.target.value
                                                ? Number(event.target.value) *
                                                  1024
                                                : null;
                                        })
                                    }
                                    placeholder="5"
                                />
                            )}
                        </Field>
                    </>
                )}

                {slot.evidence === 'value' && (
                    <>
                        <Field label={t('kyc.builder.slot_value_label')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    value={slot.value_label ?? ''}
                                    maxLength={120}
                                    onChange={(event) =>
                                        mutate((s) => {
                                            s.value_label = event.target.value;
                                        })
                                    }
                                    placeholder={t('placeholder.kyc_typed')}
                                />
                            )}
                        </Field>
                        <Field label={t('kyc.builder.slot_value_label_bn')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    lang="bn"
                                    value={slot.value_label_bn ?? ''}
                                    maxLength={120}
                                    onChange={(event) =>
                                        mutate((s) => {
                                            s.value_label_bn =
                                                event.target.value;
                                        })
                                    }
                                    placeholder={t('placeholder.kyc_typed_bn')}
                                />
                            )}
                        </Field>
                    </>
                )}
            </div>
        </div>
    );
}

KycBatchBuilder.layout = {
    breadcrumbs: [
        { title: 'settings.hub.title', href: settingsHub() },
        {
            title: 'nav.kyc_batches',
            href: index(),
        },
    ],
};
