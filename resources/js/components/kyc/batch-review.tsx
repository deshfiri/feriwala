import { router } from '@inertiajs/react';
import {
    Camera,
    Check,
    CheckCheck,
    Clock,
    Download,
    Eye,
    FileText,
    Hash,
    ImageIcon,
    Lock,
    ShieldCheck,
    Undo2,
    X,
} from 'lucide-react';
import {
    createContext,
    useContext,
    useId,
    useState,
    type ReactNode,
} from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import Notice from '@/components/notice';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import DateField from '@/components/forms/date-field';
import DocumentViewer from '@/components/kyc/document-viewer';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import ReasonTextarea from '@/components/forms/reason-textarea';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type {
    KycBatchEvidence,
    KycBatchForReview,
    KycBatchGroup,
    KycBatchSlot,
} from '@/types';

type Verdict = {
    requirement: string;
    slot: string;
    status: 'accepted' | 'rejected';
    note?: string;
    /** Supplier review only: when an accepted document stops being valid. */
    expires_on?: string;
    /** Supplier review only: a note staff read, never the applicant. */
    internal_note?: string;
};

/** Whether this review asks for an expiry date and a staff note per document. */
const DetailsContext = createContext(false);

/**
 * How a typed value is read in full, for those allowed to. The ordinary payload
 * carries only the masked form; revealing is a separate request that the server
 * checks and records every time, and the value is held here only until the
 * reviewer hides it or leaves the page.
 */
type RevealAccess = {
    allowed: boolean;
    url: (requirement: string, slot: string) => string;
};

const RevealContext = createContext<RevealAccess>({
    allowed: false,
    url: () => '#',
});

/** Where a document is saved as a file, where that is offered (D130). */
const DownloadContext = createContext<
    ((documentId: string) => string) | undefined
>(undefined);

const formatSize = (bytes: number): string =>
    bytes < 1024 ? `${bytes} B` : `${Math.round(bytes / 1024)} KB`;

/**
 * A round on a KYC batch as a reviewer works it (D30): group by group, document
 * by document, each accepted or sent back as a whole with the instruction the
 * applicant will read.
 *
 * Nothing here decides anything. Whether a group is satisfied, what stands in the
 * way of approval and what the applicant will be told all come from the server;
 * this component shows them and posts the reviewer's verdicts. A file is only ever
 * a link to the route that authorises and records each opening (§7.5) — there is
 * no path, URL or thumbnail of a document in the payload.
 */
export default function BatchReview({
    batch,
    verdictUrl,
    documentUrl,
    revealUrl,
    sectionUrl,
    withExpiry = false,
    readOnly = false,
    downloadUrl,
}: {
    /** Only to read (the account page, D130): no figures, nothing to decide. */
    readOnly?: boolean;
    /** The authorised route that saves one document as a file. */
    downloadUrl?: (documentId: string) => string;
    /** Where a section is approved or sent back on its own (D110). */
    sectionUrl?: string;
    batch: KycBatchForReview;
    /** Ask for an expiry date and a staff-only note with each verdict (Suppliers). */
    withExpiry?: boolean;
    /** Where verdicts are posted (the Partner or the Supplier endpoint). */
    verdictUrl: string;
    /** The authorised route that serves one document. */
    documentUrl: (documentId: string) => string;
    /** The route that returns one typed value in full (and records that it was read). */
    revealUrl: (requirement: string, slot: string) => string;
}) {
    const { t } = useTranslation();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { review } = batch;

    const send = (verdicts: Verdict[], onDone?: () => void) =>
        router.post(verdictUrl, { verdicts } as never, {
            preserveScroll: true,
            onStart: () => {
                setBusy(true);
                setError(null);
            },
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
            onSuccess: () => onDone?.(),
            onFinish: () => setBusy(false),
        });

    // The selfie is part of identity verification (Project Owner,
    // 2026-12-18): reviewed in the group the identity document is chosen in.
    const selfieHome = batch.selfie
        ? batch.groups.find((group) => group.rule === 'any')?.key
        : undefined;

    // Everything not yet judged and still current — "accept the rest".
    const evidence = collectEvidence(batch);
    const pending = evidence.filter((entry) => entry.current.verdict === null);
    const accepted = evidence.filter(
        (entry) => entry.current.verdict === 'accepted',
    ).length;
    const sentBack = evidence.filter(
        (entry) => entry.current.verdict === 'rejected',
    ).length;
    // Sections are approved on their own (D110).
    const sections = batch.groups;
    const sectionsApproved = sections.filter(
        (group) => group.section?.status === 'approved',
    ).length;

    return (
        <DetailsContext.Provider value={withExpiry}>
            <DownloadContext.Provider value={downloadUrl}>
                <RevealContext.Provider
                    value={{
                        allowed: review.can_view_sensitive,
                        url: revealUrl,
                    }}
                >
                    <div className="space-y-4 sm:space-y-6">
                        {/* Where the review stands, in Banij's figure cards
                        (Project Owner, 2026-12-23): no list of small print. */}
                        {!readOnly && (
                            <div aria-live="polite" className="space-y-3">
                                <StatCardGrid>
                                    <StatCard
                                        size="compact"
                                        label={t(
                                            'kyc.review_ui.figures.to_review',
                                        )}
                                        value={pending.length}
                                        icon={Clock}
                                        tone={
                                            pending.length > 0
                                                ? 'warning'
                                                : 'success'
                                        }
                                        action={
                                            review.can_judge &&
                                            pending.length > 0 ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    disabled={busy}
                                                    data-test="kyc-review-accept-all"
                                                    onClick={() =>
                                                        send(
                                                            pending.map(
                                                                (entry) => ({
                                                                    requirement:
                                                                        entry
                                                                            .current
                                                                            .requirement,
                                                                    slot: entry
                                                                        .current
                                                                        .slot,
                                                                    status: 'accepted' as const,
                                                                }),
                                                            ),
                                                        )
                                                    }
                                                >
                                                    {busy ? (
                                                        <Spinner className="size-4" />
                                                    ) : (
                                                        <CheckCheck
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                    )}
                                                    {t(
                                                        'kyc.review_ui.accept_all_short',
                                                    )}
                                                </Button>
                                            ) : undefined
                                        }
                                    />
                                    <StatCard
                                        size="compact"
                                        label={t(
                                            'kyc.review_ui.figures.accepted',
                                        )}
                                        value={accepted}
                                        icon={Check}
                                        tone="success"
                                    />
                                    <StatCard
                                        size="compact"
                                        label={t(
                                            'kyc.review_ui.figures.sent_back',
                                        )}
                                        value={sentBack}
                                        icon={Undo2}
                                        tone={
                                            sentBack > 0 ? 'danger' : 'neutral'
                                        }
                                    />
                                    <StatCard
                                        size="compact"
                                        label={t(
                                            'kyc.review_ui.figures.sections',
                                        )}
                                        value={t('kyc.review_ui.figures.of', {
                                            done: sectionsApproved,
                                            total: sections.length,
                                        })}
                                        icon={ShieldCheck}
                                        tone="brand"
                                    />
                                </StatCardGrid>

                                {review.corrections.length > 0 && (
                                    <Notice
                                        tone="warning"
                                        title={t(
                                            'kyc.review_ui.corrections_title',
                                        )}
                                    >
                                        <ul className="list-disc space-y-0.5 pl-5">
                                            {review.corrections.map((line) => (
                                                <li key={line}>{line}</li>
                                            ))}
                                        </ul>
                                    </Notice>
                                )}

                                {error && (
                                    <p
                                        role="alert"
                                        className="text-danger text-sm font-medium"
                                    >
                                        {error}
                                    </p>
                                )}
                            </div>
                        )}

                        {batch.groups.map((group) => (
                            <ReviewGroup
                                key={group.key}
                                group={group}
                                canJudge={review.can_judge}
                                awaitsReview={review.awaits_review}
                                sectionUrl={sectionUrl}
                                canOpen={review.can_open_documents}
                                busy={busy}
                                send={send}
                                documentUrl={documentUrl}
                                extra={
                                    group.key === selfieHome && batch.selfie ? (
                                        <DocumentReview
                                            requirement={
                                                batch.selfie.requirement
                                            }
                                            name={
                                                batch.selfie.required
                                                    ? t('kyc.review_ui.selfie')
                                                    : `${t('kyc.review_ui.selfie')} (${t('kyc.batch_form.optional')})`
                                            }
                                            heading
                                            slots={[batch.selfie.slot]}
                                            canJudge={review.can_judge}
                                            canOpen={review.can_open_documents}
                                            busy={busy}
                                            send={send}
                                            documentUrl={documentUrl}
                                        />
                                    ) : undefined
                                }
                            />
                        ))}

                        {/* Only a batch with no identity group shows the selfie
                        on its own; otherwise it is part of identity. */}
                        {batch.selfie && selfieHome === undefined && (
                            <SectionCard
                                title={t('kyc.review_ui.selfie')}
                                actions={
                                    <StatusPill
                                        tone={
                                            batch.selfie.required
                                                ? 'info'
                                                : 'neutral'
                                        }
                                        label={t(
                                            batch.selfie.required
                                                ? 'kyc.batch_form.required'
                                                : 'kyc.batch_form.optional',
                                        )}
                                    />
                                }
                                contentClassName="p-0"
                            >
                                <div>
                                    <DocumentReview
                                        requirement={batch.selfie.requirement}
                                        name={t('kyc.review_ui.selfie')}
                                        heading={false}
                                        slots={[batch.selfie.slot]}
                                        canJudge={review.can_judge}
                                        canOpen={review.can_open_documents}
                                        busy={busy}
                                        send={send}
                                        documentUrl={documentUrl}
                                    />
                                </div>
                            </SectionCard>
                        )}
                    </div>
                </RevealContext.Provider>
            </DownloadContext.Provider>
        </DetailsContext.Provider>
    );
}

/** Every piece of evidence on the round, flattened, for "accept the rest". */
function collectEvidence(
    batch: KycBatchForReview,
): { current: KycBatchEvidence }[] {
    const entries: { current: KycBatchEvidence }[] = [];

    for (const group of batch.groups) {
        for (const option of group.options) {
            // Only what counts: in a choosing group, the option the applicant picked.
            if (group.choose && !option.chosen) {
                continue;
            }

            for (const slot of option.slots) {
                if (slot.current) {
                    entries.push({ current: slot.current });
                }
            }
        }
    }

    const selfie = batch.selfie?.slot.current;

    if (selfie) {
        entries.push({ current: selfie });
    }

    return entries;
}

function ReviewGroup({
    group,
    canJudge: mayJudge,
    awaitsReview = false,
    sectionUrl,
    canOpen,
    busy,
    send,
    documentUrl,
    extra,
}: {
    group: KycBatchGroup;
    canJudge: boolean;
    /** The whole round has been sent. */
    awaitsReview?: boolean;
    /** Where this section is approved or sent back (D110). */
    sectionUrl?: string;
    canOpen: boolean;
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    documentUrl: (documentId: string) => string;
    /** After the documents: the live selfie, in the identity group. */
    extra?: ReactNode;
}) {
    const { t, locale } = useTranslation();
    const [deciding, setDeciding] = useState(false);
    const [sectionError, setSectionError] = useState<string | null>(null);
    const section = group.section;
    // A section is judged once it has been sent, on its own or with the rest,
    // and not after it is approved (D110).
    const waiting =
        section === undefined ||
        section.status === 'submitted' ||
        (awaitsReview && section.status === 'open');
    const canJudge = mayJudge && waiting;

    const decide = (outcome: 'approve' | 'send_back') =>
        sectionUrl &&
        router.post(
            sectionUrl,
            { section: group.key, outcome },
            {
                preserveScroll: true,
                onStart: () => {
                    setDeciding(true);
                    setSectionError(null);
                },
                onError: (errors) =>
                    setSectionError(Object.values(errors)[0] ?? null),
                onFinish: () => setDeciding(false),
            },
        );

    // In a choosing group, what the applicant did not choose does not count,
    // and is not shown (Project Owner, 2026-12-23: no small print).
    const shown = group.options.filter(
        (option) => !group.choose || option.chosen,
    );

    return (
        <SectionCard
            title={group.name}
            actions={
                <StatusPill
                    tone={group.satisfied ? 'success' : 'warning'}
                    label={
                        group.satisfied
                            ? t('kyc.batch_form.complete')
                            : t('kyc.batch_form.progress', {
                                  done: group.done,
                                  total: group.needed,
                              })
                    }
                />
            }
            contentClassName="p-0"
        >
            <div className="divide-y" data-test="kyc-review-group">
                {shown.map((option) => (
                    <DocumentReview
                        key={option.key}
                        requirement={option.key}
                        name={option.name}
                        slots={option.slots}
                        heading={shown.length > 1 || group.choose}
                        canJudge={canJudge}
                        canOpen={canOpen}
                        busy={busy}
                        send={send}
                        documentUrl={documentUrl}
                    />
                ))}
                {shown.length === 0 && (
                    <p className="text-muted-foreground px-4 py-4 text-sm sm:px-5">
                        {t('kyc.review_ui.nothing_given')}
                    </p>
                )}
                {extra}
                {/* The section on its own: sent or not, and the decision on
                    it (D110). */}
                {section && (
                    <div
                        className="space-y-2 px-4 py-3 sm:px-5"
                        data-test="kyc-review-section"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <span
                                className={cn(
                                    'text-sm font-medium',
                                    section.status === 'approved'
                                        ? 'text-success'
                                        : waiting
                                          ? 'text-info'
                                          : 'text-muted-foreground',
                                )}
                            >
                                {section.status === 'approved'
                                    ? t('kyc.section.staff.approved')
                                    : waiting
                                      ? t('kyc.section.staff.waiting', {
                                            date: section.submitted_at
                                                ? new Date(
                                                      section.submitted_at,
                                                  ).toLocaleDateString(locale, {
                                                      dateStyle: 'medium',
                                                  })
                                                : '',
                                        })
                                      : t('kyc.section.staff.not_sent')}
                            </span>
                            {sectionUrl && canJudge && (
                                <div className="flex flex-wrap gap-2">
                                    <ConfirmButton
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        disabled={deciding || busy}
                                        confirm={{
                                            title: t(
                                                'kyc.section.staff.send_back_title',
                                                { section: group.name },
                                            ),
                                            description: t(
                                                'kyc.section.staff.send_back_help',
                                            ),
                                        }}
                                        onClick={() => decide('send_back')}
                                        data-test="kyc-section-send-back"
                                    >
                                        {t('kyc.section.staff.send_back')}
                                    </ConfirmButton>
                                    <ConfirmButton
                                        type="button"
                                        size="sm"
                                        disabled={deciding || busy}
                                        confirm={{ destructive: false }}
                                        onClick={() => decide('approve')}
                                        data-test="kyc-section-approve"
                                    >
                                        {t('kyc.section.staff.approve')}
                                    </ConfirmButton>
                                </div>
                            )}
                        </div>
                        {sectionError && (
                            <p
                                role="alert"
                                className="text-danger text-sm font-medium"
                            >
                                {sectionError}
                            </p>
                        )}
                    </div>
                )}
            </div>
        </SectionCard>
    );
}

/** One piece of a document as it was given: what the verdict is sent about. */
type Given = { requirement: string; slot: string; current: KycBatchEvidence };

/**
 * Where a document stands as one thing: sent back if any side is, accepted once
 * every side is, otherwise waiting. Null when nothing was given.
 */
function documentVerdict(
    given: Given[],
): 'accepted' | 'rejected' | 'pending' | null {
    if (given.length === 0) {
        return null;
    }

    if (given.some((item) => item.current.verdict === 'rejected')) {
        return 'rejected';
    }

    return given.every((item) => item.current.verdict === 'accepted')
        ? 'accepted'
        : 'pending';
}

/**
 * One document under review: its name, where it stands, and one Accept and one
 * Send back for the whole of it. A National ID's front and back are one
 * document: sending either back sends both back, with one note (Project
 * Owner, 2026-12-17). Each side is still opened on its own.
 */
function DocumentReview({
    requirement,
    name,
    heading,
    slots,
    canJudge,
    canOpen,
    busy,
    send,
    documentUrl,
}: {
    requirement: string;
    name: string;
    /** Its name over its items: off where the card's title already says it. */
    heading: boolean;
    slots: KycBatchSlot[];
    canJudge: boolean;
    canOpen: boolean;
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    documentUrl: (documentId: string) => string;
}) {
    const { t } = useTranslation();
    const withDetails = useContext(DetailsContext);
    const [showDetails, setShowDetails] = useState(false);
    const [expiresOn, setExpiresOn] = useState('');
    const [internalNote, setInternalNote] = useState('');
    const given: Given[] = slots.flatMap((slot) =>
        slot.current
            ? [{ requirement, slot: slot.key, current: slot.current }]
            : [],
    );
    const verdict = documentVerdict(given);
    const notes = [
        ...new Set(
            given
                .filter((item) => item.current.verdict === 'rejected')
                .map((item) => item.current.note?.trim())
                .filter((note): note is string => Boolean(note)),
        ),
    ];
    const details = withDetails
        ? {
              ...(expiresOn ? { expires_on: expiresOn } : {}),
              ...(internalNote.trim() ? { internal_note: internalNote } : {}),
          }
        : {};
    const tomorrow = new Date(Date.now() + 86_400_000)
        .toISOString()
        .slice(0, 10);
    const judge = (onDone?: () => void) =>
        canJudge && given.length > 0 ? (
            <VerdictButtons
                given={given}
                busy={busy}
                send={send}
                details={details}
                onDone={onDone}
            />
        ) : null;

    return (
        <div
            className="space-y-3 px-4 py-4 sm:px-5"
            data-test="kyc-review-document"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 flex-wrap items-center gap-2">
                    {heading && (
                        <h3 className="text-sm font-semibold">{name}</h3>
                    )}
                    <VerdictPill verdict={verdict} />
                </div>
                <div className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:*:flex-1">
                    {judge()}
                </div>
            </div>

            {verdict === 'rejected' && notes.length > 0 && (
                <p className="text-warning bg-warning-subtle rounded-md px-2.5 py-1.5 text-xs">
                    {notes.join(' · ')}
                </p>
            )}

            <ul className="divide-border divide-y rounded-lg border">
                {slots.map((slot) => (
                    <li key={slot.key} className="px-3 py-2.5">
                        <SlotReview
                            requirement={requirement}
                            context={name}
                            slot={slot}
                            canOpen={canOpen}
                            badge={<VerdictPill verdict={verdict} />}
                            judge={judge}
                            documentUrl={documentUrl}
                        />
                    </li>
                ))}
            </ul>

            {/* A Vendor's document can carry an expiry date and a staff note: asked
                for when wanted, not as two empty fields under every document. */}
            {withDetails &&
                canJudge &&
                given.length > 0 &&
                (showDetails ? (
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <label className="grid gap-1 text-xs">
                            <span className="font-medium">
                                {t('supplier.documents.expires_on')}
                            </span>
                            <DateField
                                min={tomorrow}
                                value={expiresOn}
                                onChange={(value) => setExpiresOn(value)}
                            />
                        </label>
                        <label className="grid gap-1 text-xs">
                            <span className="font-medium">
                                {t('supplier.documents.internal_note')}
                            </span>
                            <Input
                                type="text"
                                maxLength={1000}
                                value={internalNote}
                                onChange={(event) =>
                                    setInternalNote(event.target.value)
                                }
                            />
                        </label>
                    </div>
                ) : (
                    <button
                        type="button"
                        onClick={() => setShowDetails(true)}
                        className="text-brand text-xs font-medium underline-offset-4 hover:underline"
                        data-test="kyc-review-add-details"
                    >
                        {t('kyc.review_ui.add_details')}
                    </button>
                ))}
        </div>
    );
}

/**
 * One typed KYC value outside a review (D130): its masked preview, and for
 * those allowed, "Show full value" through the route that records each read.
 */
export function RevealableValue({
    requirement,
    slot,
    preview,
    allowed,
    url,
}: {
    requirement: string;
    slot: string;
    preview: string;
    allowed: boolean;
    url: (requirement: string, slot: string) => string;
}) {
    return (
        <RevealContext.Provider value={{ allowed, url }}>
            <ValueView
                requirement={requirement}
                slot={slot}
                preview={preview}
                typed
                inline
            />
        </RevealContext.Provider>
    );
}

function ValueView({
    requirement,
    slot,
    preview,
    typed,
    inline = false,
}: {
    requirement: string;
    slot: string;
    preview: string;
    typed: boolean;
    /** On a details card: the reveal as a link, so the row keeps its height. */
    inline?: boolean;
}) {
    const { t } = useTranslation();
    const access = useContext(RevealContext);
    const [value, setValue] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    const reveal = async () => {
        setBusy(true);
        setFailed(false);

        try {
            const response = await fetch(access.url(requirement, slot), {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('refused');
            }

            setValue((await response.json()).value as string);
        } catch {
            setFailed(true);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-2">
            <p className="text-sm tabular-nums" aria-live="polite">
                {value ?? preview}
            </p>

            {typed && access.allowed && (
                <Button
                    type="button"
                    variant={inline ? 'link' : 'ghost'}
                    size="sm"
                    className={inline ? 'h-auto p-0' : undefined}
                    disabled={busy}
                    onClick={() => (value === null ? reveal() : setValue(null))}
                >
                    {value === null
                        ? t('kyc.review_ui.show_value')
                        : t('kyc.review_ui.hide_value')}
                </Button>
            )}

            {failed && (
                <span role="alert" className="text-danger text-xs">
                    {t('kyc.review_ui.reveal_failed')}
                </span>
            )}
        </div>
    );
}

/**
 * One side of a document (a front, a back, a typed number): what was given and
 * the way into it. Nothing is fetched until it is opened. The verdict is the
 * document's, so it is given once, above; the viewer offers it again under the
 * picture.
 */
function SlotReview({
    requirement,
    context,
    slot,
    canOpen,
    badge,
    judge,
    documentUrl,
}: {
    requirement: string;
    /** The document it belongs to, for the viewer's heading. */
    context?: string;
    slot: KycBatchSlot;
    canOpen: boolean;
    /** Where the document stands, in the viewer's heading. */
    badge: ReactNode;
    /** The document's Accept and Send back, for under the picture. */
    judge: (onDone?: () => void) => ReactNode;
    documentUrl: (documentId: string) => string;
}) {
    const { t } = useTranslation();
    const [viewing, setViewing] = useState(false);
    const downloadUrl = useContext(DownloadContext);
    const current = slot.current;
    const opens = current?.kind === 'file' && canOpen && current.document;

    return (
        <div
            className="flex flex-wrap items-center gap-x-3 gap-y-2"
            data-test="kyc-review-item"
        >
            {opens ? (
                <button
                    type="button"
                    onClick={() => setViewing(true)}
                    className="bg-muted text-muted-foreground hover:text-foreground hover:border-brand/50 focus-visible:ring-ring grid size-10 shrink-0 place-items-center rounded-lg border transition-colors focus-visible:ring-2 focus-visible:outline-none"
                    aria-label={`${t('kyc.detail.view')}: ${slot.label}`}
                >
                    {current.image ? (
                        <ImageIcon className="size-5" aria-hidden="true" />
                    ) : (
                        <FileText className="size-5" aria-hidden="true" />
                    )}
                </button>
            ) : (
                <span className="bg-muted text-muted-foreground grid size-10 shrink-0 place-items-center rounded-lg border">
                    {current?.kind === 'value' ? (
                        <Hash className="size-5" aria-hidden="true" />
                    ) : current?.kind === 'file' ? (
                        <Lock className="size-4" aria-hidden="true" />
                    ) : (
                        <FileText
                            className="size-5 opacity-50"
                            aria-hidden="true"
                        />
                    )}
                </span>
            )}

            <div className="min-w-0 flex-1 basis-40">
                <p className="flex flex-wrap items-center gap-x-2 text-sm font-medium">
                    {slot.label}
                    {!slot.required && (
                        <span className="text-muted-foreground text-xs font-normal">
                            {t('kyc.batch_form.optional')}
                        </span>
                    )}
                </p>

                {current === null ? (
                    <p className="text-muted-foreground text-xs">
                        {t('kyc.review_ui.nothing_given')}
                    </p>
                ) : current.kind === 'file' ? (
                    <p className="text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-2 text-xs tabular-nums">
                        <span className="min-w-0 truncate">{current.name}</span>
                        {current.size_bytes !== null && (
                            <span>{formatSize(current.size_bytes)}</span>
                        )}
                        {current.live && (
                            <span className="inline-flex items-center gap-1">
                                <Camera className="size-3" aria-hidden="true" />
                                {t('kyc.batch_form.live_badge')}
                            </span>
                        )}
                        {!canOpen && (
                            <span className="inline-flex items-center gap-1">
                                <Lock className="size-3" aria-hidden="true" />
                                {t('kyc.detail.documents_hidden')}
                            </span>
                        )}
                    </p>
                ) : (
                    <ValueView
                        requirement={requirement}
                        slot={slot.key}
                        preview={
                            current.value_preview ?? t('kyc.review_ui.declared')
                        }
                        // A date that is not secret is already shown whole (D106).
                        typed={
                            slot.evidence === 'value' &&
                            !(slot.format === 'date' && !slot.sensitive)
                        }
                    />
                )}
            </div>

            {opens && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setViewing(true)}
                    data-test="kyc-review-view"
                >
                    <Eye className="size-4" aria-hidden="true" />
                    {t('kyc.detail.view')}
                </Button>
            )}

            {opens && downloadUrl && (
                <Button
                    variant="outline"
                    size="sm"
                    asChild
                    data-test="kyc-review-download"
                >
                    <a href={downloadUrl(current.document as string)} download>
                        <Download className="size-4" aria-hidden="true" />
                        {t('kyc.detail.download')}
                    </a>
                </Button>
            )}

            {opens && (
                <DocumentViewer
                    open={viewing}
                    onClose={() => setViewing(false)}
                    title={context ? `${context} · ${slot.label}` : slot.label}
                    description={[
                        current.name,
                        current.size_bytes !== null
                            ? formatSize(current.size_bytes)
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                    badge={badge}
                    image={current.image}
                    url={documentUrl(current.document as string)}
                    footer={judge(() => setViewing(false))}
                />
            )}
        </div>
    );
}

function VerdictPill({
    verdict,
}: {
    verdict: 'accepted' | 'rejected' | 'pending' | null;
}) {
    const { t } = useTranslation();

    return verdict === null ? null : verdict === 'accepted' ? (
        <StatusPill tone="success" label={t('kyc.review_ui.accepted')} />
    ) : verdict === 'rejected' ? (
        <StatusPill tone="danger" label={t('kyc.review_ui.rejected')} />
    ) : (
        <StatusPill tone="warning" label={t('kyc.review_ui.pending')} />
    );
}

/**
 * Accept, or send back with the instruction the applicant will read: once for
 * the whole document, beside its name and again under it in the viewer. Every
 * side that was given is marked the same, in one request.
 */
function VerdictButtons({
    given,
    busy,
    send,
    details,
    onDone,
}: {
    given: Given[];
    busy: boolean;
    send: (verdicts: Verdict[], onDone?: () => void) => void;
    details: Partial<Verdict>;
    onDone?: () => void;
}) {
    const { t } = useTranslation();
    const [rejecting, setRejecting] = useState(false);
    const [note, setNote] = useState('');
    const noteId = useId();
    const verdict = documentVerdict(given);
    const allSentBack = given.every(
        (item) => item.current.verdict === 'rejected',
    );

    if (rejecting) {
        return (
            <div className="grid w-full gap-2" data-test="kyc-review-reject">
                <label htmlFor={noteId} className="text-xs font-medium">
                    {t('kyc.review_ui.note_label')}
                </label>
                {/* A ready-made instruction, or "Other" to write one. Nothing
                    chosen, the applicant reads the default shown first. */}
                <ReasonTextarea
                    context="kyc_send_back"
                    id={noteId}
                    rows={2}
                    maxLength={500}
                    value={note}
                    fallback={t('reasons.sent_back.kyc_item')}
                    onChange={(event) => setNote(event.target.value)}
                />
                <div className="flex gap-2">
                    <Button
                        type="button"
                        size="sm"
                        disabled={busy}
                        onClick={() =>
                            send(
                                given.map((item) => ({
                                    requirement: item.requirement,
                                    slot: item.slot,
                                    status: 'rejected' as const,
                                    // Empty: the server sends the default.
                                    ...(note.trim() ? { note } : {}),
                                    ...(details.internal_note
                                        ? {
                                              internal_note:
                                                  details.internal_note,
                                          }
                                        : {}),
                                })),
                                () => {
                                    setRejecting(false);
                                    setNote('');
                                    onDone?.();
                                },
                            )
                        }
                    >
                        {t('kyc.review_ui.confirm_reject')}
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setRejecting(false)}
                    >
                        {t('kyc.review_ui.cancel')}
                    </Button>
                </div>
            </div>
        );
    }

    return (
        <>
            {verdict !== 'accepted' && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    className="hover:border-success/50 hover:text-success"
                    onClick={() =>
                        send(
                            given.map((item) => ({
                                requirement: item.requirement,
                                slot: item.slot,
                                status: 'accepted' as const,
                                ...details,
                            })),
                            onDone,
                        )
                    }
                    data-test="kyc-review-accept"
                >
                    <Check className="size-4" aria-hidden="true" />
                    {t('kyc.review_ui.accept')}
                </Button>
            )}
            {!allSentBack && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    className="hover:border-danger/50 hover:text-danger"
                    onClick={() => setRejecting(true)}
                    data-test="kyc-review-send-back"
                >
                    <X className="size-4" aria-hidden="true" />
                    {t('kyc.review_ui.reject')}
                </Button>
            )}
        </>
    );
}
