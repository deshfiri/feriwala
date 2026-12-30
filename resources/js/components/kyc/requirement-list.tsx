import { Form, router } from '@inertiajs/react';
import { useState } from 'react';
import { Info } from '@/components/icons';
import FileField from '@/components/forms/file-field';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';

export type KycRequirement = {
    /**
     * The batch it sits in — the group the form draws a heading for. Null for a
     * requirement with none, which is simply listed without one.
     */
    batch: { key: string; name: string; description: string | null } | null;
    // No id: §34.2 keeps database ids out of the payload, and the form
    // addresses a requirement by its key — which is what it posts back.
    key: string;
    name: string;
    instructions: string | null;
    is_required: boolean;
    requires_file: boolean;
    requires_value: boolean;
    value_label: string | null;
    accepted_mime_types: string[];
    max_size_kb: number;
    uploaded: { name: string; size_bytes: number } | null;
    value_preview: string | null;
    /** Admin screen only: the file was added by Banij staff for them. */
    staff_uploaded?: boolean;
};

/**
 * The KYC documents of a round as cards, one per requirement, each saving on
 * its own — the applicant's screen and the admin's "Manage KYC" screen alike.
 * Only the address the cards post to differs.
 *
 * A KYC form can carry six documents, and making someone re-pick all of them
 * because the last was too large is the fastest way to lose them at the most
 * fragile point of signing up.
 */
export default function KycRequirementList({
    requirements,
    documentUrl,
    showStaffBadge = false,
}: {
    requirements: KycRequirement[];
    /** Where one document or number is posted: `{ document_type, file | value }`. */
    documentUrl: string;
    showStaffBadge?: boolean;
}) {
    return (
        <div className="space-y-4 sm:space-y-6">
            {groupByBatch(requirements).map((group) => (
                <BatchSection
                    key={group.key}
                    group={group}
                    documentUrl={documentUrl}
                    showStaffBadge={showStaffBadge}
                />
            ))}
        </div>
    );
}

/** The required documents still missing, for the "N still needed" line. */
export function outstandingRequirements(requirements: KycRequirement[]) {
    return requirements.filter(
        (requirement) =>
            requirement.is_required &&
            !requirement.uploaded &&
            !requirement.value_preview,
    );
}

type BatchGroup = {
    key: string;
    name: string | null;
    description: string | null;
    requirements: KycRequirement[];
};

/** Requirements grouped by batch, keeping the order they arrive in. */
function groupByBatch(requirements: KycRequirement[]): BatchGroup[] {
    const groups = new Map<string, BatchGroup>();

    for (const requirement of requirements) {
        const key = requirement.batch?.key ?? '__none';
        const group = groups.get(key) ?? {
            key,
            name: requirement.batch?.name ?? null,
            description: requirement.batch?.description ?? null,
            requirements: [],
        };

        group.requirements.push(requirement);
        groups.set(key, group);
    }

    return [...groups.values()];
}

/**
 * One batch: its heading, how far through it the applicant is, and its
 * requirements. A requirement with no batch has no heading to sit under, so it
 * is listed bare.
 */
function BatchSection({
    group,
    documentUrl,
    showStaffBadge,
}: {
    group: BatchGroup;
    documentUrl: string;
    showStaffBadge: boolean;
}) {
    const { t } = useTranslation();

    const provided = group.requirements.filter(
        (requirement) =>
            requirement.uploaded !== null || requirement.value_preview !== null,
    ).length;

    return (
        <section className="space-y-3" aria-label={group.name ?? undefined}>
            {group.name !== null && (
                <header className="space-y-0.5">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 className="text-base font-semibold">
                            {group.name}
                        </h2>
                        <span className="text-muted-foreground text-xs tabular-nums">
                            {t('kyc.submission.batch_progress', {
                                provided,
                                total: group.requirements.length,
                            })}
                        </span>
                    </div>
                    {group.description && (
                        <p className="text-muted-foreground text-sm">
                            {group.description}
                        </p>
                    )}
                </header>
            )}

            <div className="space-y-3">
                {group.requirements.map((requirement) => (
                    <RequirementCard
                        key={requirement.key}
                        requirement={requirement}
                        grouped={group.name !== null}
                        documentUrl={documentUrl}
                        showStaffBadge={showStaffBadge}
                    />
                ))}
            </div>
        </section>
    );
}

function RequirementCard({
    requirement,
    grouped,
    documentUrl,
    showStaffBadge,
}: {
    requirement: KycRequirement;
    /** Under a batch heading, so one level lower. */
    grouped: boolean;
    documentUrl: string;
    showStaffBadge: boolean;
}) {
    const { t } = useTranslation();
    const [progress, setProgress] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const isSupplied =
        requirement.uploaded !== null || requirement.value_preview !== null;

    const upload = (file: File | null) => {
        if (!file) return;

        router.post(
            documentUrl,
            { document_type: requirement.key, file },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setError(null),
                // percentage is absent until the upload actually starts.
                onProgress: (event) =>
                    setProgress(
                        event?.percentage === undefined
                            ? null
                            : Math.round(event.percentage),
                    ),
                onError: (errors) =>
                    setError(errors.file ?? Object.values(errors)[0] ?? null),
                onFinish: () => setProgress(null),
            },
        );
    };

    const Heading = grouped ? 'h3' : 'h2';

    return (
        <section className="bg-card border-border space-y-3 rounded-xl border p-4 shadow-sm">
            {/* On a phone the pills drop under the name when the two do not
                fit side by side, rather than squeezing it. */}
            <div className="flex items-start justify-between gap-3 max-sm:flex-wrap max-sm:gap-y-2">
                <div className="min-w-0 space-y-0.5">
                    <Heading className="flex items-center gap-1.5 text-sm font-semibold">
                        {requirement.name}
                        {!requirement.is_required && (
                            <span className="text-muted-foreground text-xs font-normal">
                                {t('kyc.submission.optional')}
                            </span>
                        )}
                    </Heading>
                    {requirement.instructions && (
                        <p className="text-muted-foreground flex items-start gap-1.5 text-xs">
                            <Info
                                className="mt-0.5 size-3 shrink-0"
                                aria-hidden="true"
                            />
                            {requirement.instructions}
                        </p>
                    )}
                </div>

                <div className="flex shrink-0 flex-wrap justify-end gap-1.5">
                    {showStaffBadge && requirement.staff_uploaded && (
                        <StatusPill
                            tone="info"
                            label={t('kyc.manage.added_by_staff')}
                        />
                    )}
                    {isSupplied ? (
                        <StatusPill
                            tone="success"
                            label={t('kyc.submission.provided')}
                        />
                    ) : requirement.is_required ? (
                        <StatusPill
                            tone="warning"
                            label={t('kyc.submission.missing')}
                        />
                    ) : null}
                </div>
            </div>

            {requirement.requires_file && (
                <>
                    <FileField
                        label={
                            requirement.uploaded
                                ? t('kyc.submission.replace', {
                                      name: requirement.uploaded.name,
                                  })
                                : t('kyc.submission.upload')
                        }
                        name="file"
                        accept={requirement.accepted_mime_types.join(',')}
                        maxSizeMb={Math.round(requirement.max_size_kb / 1024)}
                        progress={progress}
                        onChange={upload}
                    />
                    {error && (
                        <p className="text-danger text-xs font-medium">
                            {error}
                        </p>
                    )}
                </>
            )}

            {requirement.requires_value && (
                <Form
                    action={documentUrl}
                    method="post"
                    options={{ preserveScroll: true }}
                    className="flex items-end gap-2"
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="document_type"
                                value={requirement.key}
                            />
                            <FormField
                                label={
                                    requirement.value_label ??
                                    t('kyc.submission.number')
                                }
                                required={requirement.is_required}
                                error={errors.value ?? errors.file}
                                hint={
                                    requirement.value_preview
                                        ? t('kyc.submission.saved', {
                                              value: requirement.value_preview,
                                          })
                                        : undefined
                                }
                                className="flex-1"
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="value"
                                        placeholder={
                                            requirement.value_preview ??
                                            t('placeholder.as_on_document')
                                        }
                                    />
                                )}
                            </FormField>
                            <SubmitButton
                                processing={processing}
                                variant="outline"
                                className="mb-0.5"
                            >
                                {t('common.actions.save')}
                            </SubmitButton>
                        </>
                    )}
                </Form>
            )}
        </section>
    );
}
