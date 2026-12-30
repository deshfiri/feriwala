import { router } from '@inertiajs/react';
import {
    useEffect,
    useId,
    useMemo,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import {
    Camera,
    CheckCircle2,
    Clock,
    Eye,
    ImageUp,
    Lock,
    RefreshCw,
    UserRound,
} from '@/components/icons';
import SelfieCapture from '@/components/forms/selfie-capture';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import GroupCard, { StepCard, wasSentBack } from './batch-group';
import DocumentViewer from './document-viewer';
import {
    useEvidenceRequest,
    type KycBatchEndpoints,
} from './use-evidence-request';
import type { KycBatch, KycBatchGroup } from '@/types';

export type { KycBatchEndpoints };

/**
 * A KYC batch as the applicant fills it in (D30): groups, each saying how it is
 * satisfied, options to choose between, the files and values each needs, an
 * optional live selfie, and one confirmed submission.
 *
 * Every figure and every verdict comes from the server. Nothing here decides
 * whether a group is satisfied or whether a file is acceptable — the form only
 * shows what the server says and sends what the applicant gives.
 */
export default function BatchKycForm({
    batch,
    endpoints,
    identityLead,
    feedback = {},
}: {
    batch: KycBatch;
    endpoints: KycBatchEndpoints;
    /** What the reviewer wrote, by group. */
    feedback?: Record<string, string[]>;
    /**
     * At the top of the group where the identity document is chosen (the
     * first "any one" group, else the first): the country that issued it.
     */
    identityLead?: ReactNode;
}) {
    const { t } = useTranslation();
    const identityGroup = (
        batch.groups.find((group) => group.rule === 'any') ?? batch.groups[0]
    )?.key;
    // The selfie is part of identity verification, not a step of its own
    // (Project Owner, 2026-12-18): it sits at the end of the group the
    // identity document is chosen in. A batch with no such group keeps it as
    // a step apart.
    const selfieHome = batch.selfie
        ? batch.groups.find((group) => group.rule === 'any')?.key
        : undefined;
    const groups = useMemo(
        () =>
            batch.groups.map((group) =>
                group.key === selfieHome && batch.selfie
                    ? withSelfie(group, batch.selfie)
                    : group,
            ),
        [batch.groups, batch.selfie, selfieHome],
    );
    const { openGroups, toggle } = useOneGroupAtATime(groups);

    // One column, the groups the whole width of the form. Each section has its
    // own Submit at its foot (Project Owner, 2026-12-23; D110).
    return (
        <div className="space-y-4 sm:space-y-6" data-test="kyc-form">
            {!batch.editable && (
                <Notice tone="neutral">
                    <span className="flex items-center gap-2">
                        <Lock className="size-4" aria-hidden="true" />
                        {t('kyc.batch_form.locked')}
                    </span>
                </Notice>
            )}

            {groups.map((group, index) => {
                // A section sent on its own is with staff: locked to the
                // applicant until it is sent back (D110).
                const editable =
                    batch.editable && (group.section?.editable ?? true);

                return (
                    <GroupCard
                        key={group.key}
                        group={group}
                        endpoints={endpoints}
                        feedback={feedback[group.key]}
                        editable={editable}
                        position={index + 1}
                        open={!batch.editable || openGroups.has(group.key)}
                        onToggle={() => toggle(group.key)}
                        lead={
                            group.key === identityGroup && editable
                                ? identityLead
                                : undefined
                        }
                        trail={
                            group.key === selfieHome && batch.selfie ? (
                                <SelfiePart
                                    selfie={batch.selfie}
                                    endpoints={endpoints}
                                    editable={editable}
                                />
                            ) : undefined
                        }
                        footer={
                            batch.editable && group.section ? (
                                <SectionSubmit
                                    group={group}
                                    endpoints={endpoints}
                                />
                            ) : undefined
                        }
                    />
                );
            })}

            {batch.selfie && selfieHome === undefined && (
                <SelfieCard
                    selfie={batch.selfie}
                    endpoints={endpoints}
                    editable={batch.editable}
                    position={batch.groups.length + 1}
                />
            )}
        </div>
    );
}

/**
 * Which groups are unfolded. The first group not yet sent starts open. A group
 * folds up once it has been **sent** (and the next one not yet sent opens),
 * not when it is merely complete: until then there may be something left to
 * give, or to check before sending (Project Owner, 2026-12-23). Any group can
 * be opened or folded by hand at any time.
 */
function useOneGroupAtATime(groups: KycBatchGroup[]) {
    // Sent on its own (D110); a group with no section of its own is done once complete.
    const done = (group: KycBatchGroup) =>
        group.section
            ? group.section.status !== 'open'
            : group.status === 'complete';
    const firstToDo = () =>
        (groups.find((group) => !done(group)) ?? groups[0])?.key;
    const [openGroups, setOpenGroups] = useState<Set<string>>(() => {
        const first = firstToDo();
        // Whatever was sent back is open too, so its reason is seen.
        const sentBack = groups.filter(
            (group) => !done(group) && wasSentBack(group),
        );

        return new Set([
            ...(first ? [first] : []),
            ...sentBack.map((group) => group.key),
        ]);
    });
    const previous = useRef(
        new Map(groups.map((group) => [group.key, done(group)])),
    );

    useEffect(() => {
        const justDone = groups.filter(
            (group) => done(group) && previous.current.get(group.key) !== true,
        );

        previous.current = new Map(
            groups.map((group) => [group.key, done(group)]),
        );

        if (justDone.length === 0) {
            return;
        }

        setOpenGroups((current) => {
            const next = new Set(current);

            justDone.forEach((group) => next.delete(group.key));

            const following = groups.find((group) => !done(group));

            if (following) {
                next.add(following.key);
            }

            return next;
        });
    }, [groups]);

    const toggle = (key: string) =>
        setOpenGroups((current) => {
            const next = new Set(current);

            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            return next;
        });

    return { openGroups, toggle };
}

/**
 * The identity group as the applicant sees it with the selfie in it: done only
 * when the selfie (where required) is in too, and sent back when the selfie
 * was.
 */
function withSelfie(
    group: KycBatchGroup,
    selfie: NonNullable<KycBatch['selfie']>,
): KycBatchGroup {
    const current = selfie.slot.current;
    const taken = current !== null && current.verdict !== 'rejected';
    const owed = selfie.required && !taken;

    return {
        ...group,
        status:
            group.status === 'complete' && owed
                ? 'in_progress'
                : group.status === 'not_started' && current !== null
                  ? 'in_progress'
                  : group.status,
        sent_back: Boolean(
            group.sent_back ||
            selfie.sent_back ||
            current?.verdict === 'rejected',
        ),
        kept: Boolean(group.kept && (selfie.kept ?? true)),
    };
}

/**
 * The selfie at the end of the identity group: its name, whether it is
 * optional, the one line on how to take it, then the camera.
 */
function SelfiePart({
    selfie,
    endpoints,
    editable,
}: {
    selfie: NonNullable<KycBatch['selfie']>;
    endpoints: KycBatchEndpoints;
    editable: boolean;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-3 border-t pt-4" data-test="kyc-selfie">
            <div className="space-y-1">
                <div className="flex flex-wrap items-center gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('kyc.batch_form.selfie_title')}
                    </h3>
                    {!selfie.required && (
                        <StatusPill
                            tone="neutral"
                            label={t('kyc.batch_form.optional')}
                        />
                    )}
                </div>
                <p className="text-muted-foreground text-xs">
                    {selfie.slot.instructions ??
                        t('kyc.batch_form.selfie_help')}
                </p>
            </div>
            <SelfieBody
                selfie={selfie}
                endpoints={endpoints}
                editable={editable}
            />
        </div>
    );
}

/**
 * The live selfie as one more step of the form, drawn as the document groups
 * are (Project Owner, 2026-12-17): its number, its standing, and under it
 * either a box to open the camera in — the camera then runs inside it — or,
 * once saved, the selfie as a saved file is shown: a mark that opens it large,
 * "Taken live", Preview and Retake. A photo may be uploaded instead only where
 * the batch allows it.
 */
function SelfieCard({
    selfie,
    endpoints,
    editable,
    position,
}: {
    selfie: NonNullable<KycBatch['selfie']>;
    endpoints: KycBatchEndpoints;
    editable: boolean;
    position: number;
}) {
    const { t } = useTranslation();
    const current = selfie.slot.current;
    const status =
        current === null
            ? 'not_started'
            : current.verdict === 'rejected'
              ? 'in_progress'
              : 'complete';
    const [open, setOpen] = useState(status !== 'complete');

    return (
        <StepCard
            id="kyc-group-selfie"
            title={t('kyc.batch_form.selfie_title')}
            description={
                selfie.slot.instructions ?? t('kyc.batch_form.selfie_help')
            }
            position={position}
            status={status}
            sentBack={selfie.sent_back}
            kept={selfie.kept}
            required={selfie.required}
            open={!editable || open}
            onToggle={() => setOpen((was) => !was)}
            data-test="kyc-selfie"
        >
            <SelfieBody
                selfie={selfie}
                endpoints={endpoints}
                editable={editable}
            />
        </StepCard>
    );
}

/**
 * What the selfie asks for, wherever it sits: under a reviewer's note when it
 * was sent back, the saved selfie once there is one, else the box that opens
 * the camera (and the gallery, where allowed).
 */
function SelfieBody({
    selfie,
    endpoints,
    editable,
}: {
    selfie: NonNullable<KycBatch['selfie']>;
    endpoints: KycBatchEndpoints;
    editable: boolean;
}) {
    const { t } = useTranslation();
    const request = useEvidenceRequest();
    const input = useRef<HTMLInputElement>(null);
    const current = selfie.slot.current;
    const accepted = current?.verdict === 'accepted';
    const rejected = current?.verdict === 'rejected';
    const locked = !editable || accepted;
    // A saved selfie is shown as saved, with a way to retake it; the camera only
    // comes back when the applicant asks (or the reviewer sent it back).
    const [retaking, setRetaking] = useState(false);
    const [viewing, setViewing] = useState(false);
    const savedUrl =
        current?.document && endpoints.preview
            ? endpoints.preview(current.document)
            : null;
    const showSaved = current !== null && !rejected && !retaking;

    useEffect(() => {
        setRetaking(false);
    }, [current?.document]);

    const sendFile = (file: File, live = false, meta?: object) =>
        request.send(
            endpoints.file,
            {
                requirement: selfie.requirement,
                slot: selfie.slot.key,
                file,
                ...(live ? { captured_live: 1, capture_meta: meta } : {}),
            },
            true,
        );

    // A photo from the gallery, only where the batch allows one in place of
    // the camera.
    const gallery = selfie.allows_upload ? (
        <Button
            type="button"
            variant="outline"
            disabled={request.busy}
            onClick={() => input.current?.click()}
            className="w-full sm:w-auto"
            data-test="kyc-selfie-gallery"
        >
            <ImageUp aria-hidden="true" />
            {t('kyc.batch_form.selfie_gallery')}
        </Button>
    ) : null;

    return (
        <div className="space-y-4">
            {/* Sent back last time: why, before taking it again. */}
            {selfie.sent_back && current === null && (
                <Notice
                    tone="warning"
                    title={t('kyc.batch_form.selfie_sent_back')}
                    inset
                    data-test="kyc-sent-back"
                >
                    {selfie.sent_back_note ??
                        t('kyc.batch_form.sent_back_help')}
                </Notice>
            )}

            {rejected && (
                <p
                    role="alert"
                    className="text-warning bg-warning-subtle rounded-md px-2.5 py-1.5 text-xs font-medium"
                >
                    {t('kyc.batch_form.needs_replacing')}
                    {current?.note ? `: ${current.note}` : ''}
                </p>
            )}

            {showSaved ? (
                // Saved: laid out as a saved document is, name beside the
                // mark and the actions under it (on a phone, a row of their own).
                <div
                    className="border-border bg-card grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-2 rounded-xl border-2 p-3"
                    data-test="kyc-selfie-saved"
                >
                    <button
                        type="button"
                        disabled={!savedUrl}
                        onClick={() => setViewing(true)}
                        className="bg-muted text-muted-foreground hover:border-brand/50 focus-visible:ring-ring flex size-14 shrink-0 items-center justify-center rounded-lg border transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:cursor-default sm:row-span-2 sm:size-16"
                        aria-label={`${t('kyc.batch_form.preview')}: ${t('kyc.batch_form.selfie_title')}`}
                    >
                        <UserRound className="size-6" aria-hidden="true" />
                    </button>
                    <div className="min-w-0 space-y-0.5 sm:self-end">
                        <p className="truncate text-sm font-medium">
                            {t('kyc.batch_form.selfie_name')}
                        </p>
                        <p className="text-muted-foreground flex flex-wrap items-center gap-2 text-xs">
                            {accepted ? (
                                <span className="text-success inline-flex items-center gap-1 font-medium">
                                    <CheckCircle2
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.batch_form.accepted')}
                                </span>
                            ) : current?.live ? (
                                <span className="inline-flex items-center gap-1">
                                    <Camera
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {t('kyc.batch_form.live_badge')}
                                </span>
                            ) : (
                                t('kyc.batch_form.selfie_saved')
                            )}
                        </p>
                    </div>
                    <div className="col-span-2 -ms-2 flex items-center gap-1 sm:col-span-1 sm:col-start-2 sm:self-start">
                        {savedUrl && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-7 px-2"
                                onClick={() => setViewing(true)}
                                data-test="kyc-selfie-preview"
                            >
                                <Eye aria-hidden="true" />
                                {t('kyc.batch_form.preview')}
                            </Button>
                        )}
                        {!locked && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-7 px-2"
                                onClick={() => setRetaking(true)}
                            >
                                <RefreshCw aria-hidden="true" />
                                {t('kyc.batch_form.selfie_retake')}
                            </Button>
                        )}
                    </div>
                </div>
            ) : locked ? (
                <p className="text-muted-foreground rounded-xl border-2 border-dashed p-4 text-center text-sm">
                    {t('kyc.batch_form.nothing_provided')}
                </p>
            ) : (
                <SelfieCapture
                    saving={request.busy}
                    onCancel={
                        current && !rejected
                            ? () => setRetaking(false)
                            : undefined
                    }
                    onCapture={(file, meta) => sendFile(file, true, meta)}
                    alternative={gallery}
                    idle={(start) => (
                        // As a document's upload box looks: the camera, and
                        // the gallery where the batch allows a photo, as two
                        // buttons in the middle (Project Owner, 2026-12-18).
                        <div
                            className="grid justify-items-center gap-3 rounded-xl border-2 border-dashed px-4 py-5 text-center sm:py-6"
                            data-test="kyc-selfie-start"
                        >
                            <span className="bg-brand-subtle text-brand flex size-10 items-center justify-center rounded-full">
                                <Camera className="size-5" aria-hidden="true" />
                            </span>
                            <p className="text-muted-foreground max-w-sm text-xs">
                                {t('kyc.batch_form.selfie_start_hint')}
                            </p>
                            {/* Full width and equal on a phone, side by
                                side from a tablet up. */}
                            <div className="grid w-full max-w-xs gap-2 sm:flex sm:max-w-none sm:justify-center">
                                <Button
                                    type="button"
                                    disabled={request.busy}
                                    onClick={start}
                                    className="w-full sm:w-auto"
                                    data-test="kyc-selfie-open"
                                >
                                    <Camera aria-hidden="true" />
                                    {t('kyc.batch_form.selfie_start')}
                                </Button>
                                {gallery}
                                {current && !rejected && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setRetaking(false)}
                                    >
                                        {t('kyc.batch_form.selfie_cancel')}
                                    </Button>
                                )}
                            </div>
                        </div>
                    )}
                />
            )}

            {/* The gallery's file picker, opened by "Upload from gallery". */}
            {!locked && !showSaved && selfie.allows_upload && (
                <input
                    ref={input}
                    type="file"
                    accept={selfie.slot.mimes.join(',')}
                    className="sr-only"
                    tabIndex={-1}
                    aria-label={t('kyc.batch_form.selfie_gallery')}
                    onChange={(event) => {
                        const file = event.target.files?.[0];

                        if (file) {
                            sendFile(file);
                        }

                        event.target.value = '';
                    }}
                />
            )}

            {request.error && (
                <p role="alert" className="text-danger text-xs font-medium">
                    {request.error}
                </p>
            )}

            {savedUrl && current && (
                <DocumentViewer
                    open={viewing}
                    onClose={() => setViewing(false)}
                    title={t('kyc.batch_form.selfie_title')}
                    image
                    url={savedUrl}
                />
            )}
        </div>
    );
}

/**
 * The foot of one section: send it for review once it holds everything it
 * asks for; then where it stands (Project Owner, 2026-12-23; D110). The
 * button is there from the start and can be pressed once the section is
 * complete.
 */
function SectionSubmit({
    group,
    endpoints,
}: {
    group: KycBatchGroup;
    endpoints: KycBatchEndpoints;
}) {
    const { t, locale } = useTranslation();
    const [confirmed, setConfirmed] = useState(false);
    const confirmId = useId();
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const section = group.section;

    if (!section) {
        return null;
    }

    if (section.status === 'approved') {
        return (
            <p
                className="text-success flex items-center gap-2 border-t pt-4 text-sm font-medium"
                data-test="kyc-section-approved"
            >
                <CheckCircle2 aria-hidden="true" className="size-4 shrink-0" />
                {t('kyc.section.approved_note')}
            </p>
        );
    }

    if (section.status === 'submitted') {
        return (
            <p
                className="text-info flex items-center gap-2 border-t pt-4 text-sm font-medium"
                data-test="kyc-section-with-team"
            >
                <Clock aria-hidden="true" className="size-4 shrink-0" />
                {t('kyc.section.with_team', {
                    date: section.submitted_at
                        ? new Date(section.submitted_at).toLocaleDateString(
                              locale,
                              { dateStyle: 'medium' },
                          )
                        : '',
                })}
            </p>
        );
    }

    const ready = section.missing.length === 0;

    return (
        <form
            className="space-y-4 border-t pt-4"
            data-test="kyc-section-submit"
            onSubmit={(event) => {
                event.preventDefault();

                router.post(
                    endpoints.submit,
                    { confirm: confirmed ? 1 : 0, section: group.key },
                    {
                        preserveScroll: true,
                        onStart: () => {
                            setProcessing(true);
                            setErrors({});
                        },
                        onError: (failed) => setErrors(failed),
                        onFinish: () => setProcessing(false),
                    },
                );
            }}
        >
            {/* Only once it is complete: the section itself shows what is
                still empty, and the button waits (Project Owner, 2026-12-23:
                no "Still needed" list). */}
            {ready && (
                <p
                    aria-live="polite"
                    className="flex items-start gap-2 text-sm font-medium"
                    data-test="kyc-submit-state"
                >
                    <CheckCircle2
                        aria-hidden="true"
                        className="text-success mt-0.5 size-4 shrink-0"
                    />
                    {t('kyc.section.ready')}
                </p>
            )}

            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                {/* Banij's own tick box, as on every other form. */}
                <div className="flex items-start gap-2.5">
                    <Checkbox
                        id={confirmId}
                        checked={confirmed}
                        onCheckedChange={(on) => setConfirmed(on === true)}
                        disabled={!ready}
                        className="mt-0.5"
                    />
                    <Label
                        htmlFor={confirmId}
                        className="text-sm leading-5 font-normal"
                    >
                        {t('kyc.section.confirm')}
                    </Label>
                </div>

                <SubmitButton
                    processing={processing}
                    disabled={!ready || !confirmed}
                    className="shrink-0"
                >
                    {t('kyc.section.submit_button', { section: group.name })}
                </SubmitButton>
            </div>

            {(errors.submission || errors.confirm) && (
                <p role="alert" className="text-danger text-sm font-medium">
                    {errors.submission ?? errors.confirm}
                </p>
            )}
        </form>
    );
}
