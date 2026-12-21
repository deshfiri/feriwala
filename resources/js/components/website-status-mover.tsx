import { Form } from '@inertiajs/react';
import {
    Ban,
    CirclePause,
    Plus,
    Rocket,
    Wrench,
    type LucideIcon,
} from 'lucide-react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import ReasonTextarea from '@/components/forms/reason-textarea';
import Textarea from '@/components/forms/textarea';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Admin/WebsiteController';
import { websiteStatusTone } from '@/lib/website';
import { cn } from '@/lib/utils';

export type StatusMove = { value: string; label: string };

/** Still being set up: Active there is taking it live for the first time. */
const SETTING_UP = ['setup_pending', 'deposit_pending', 'development'];

/** Moves that take a storefront offline: asked about once more before they go. */
const TAKES_IT_DOWN = ['temporarily_disabled', 'suspended', 'maintenance'];

const MOVE_ICONS: Record<string, LucideIcon> = {
    active: Rocket,
    temporarily_disabled: CirclePause,
    suspended: Ban,
    maintenance: Wrench,
};

const MOVE_TONES: Record<string, string> = {
    active: 'bg-success-subtle text-success',
    temporarily_disabled: 'bg-neutral-status-subtle text-neutral-status',
    suspended: 'bg-danger-subtle text-danger',
    maintenance: 'bg-warning-subtle text-warning',
};

/**
 * Where a partner storefront stands, and the moves staff may make from there,
 * each a tile (owner, 2026-12-21: "make the option more convenient"). A tile
 * opens one small window asking why; nothing on the page is an open field
 * until a move is chosen. The moves are the server's: nothing here decides
 * what is allowed.
 */
export default function WebsiteStatusMover({
    websiteId,
    websiteName,
    status,
    statusLabel,
    maintenanceMessage = null,
    moves,
}: {
    websiteId: string;
    websiteName: string;
    status: string;
    statusLabel: string;
    /** What customers were last told, to start the maintenance message from. */
    maintenanceMessage?: string | null;
    moves: StatusMove[];
}) {
    const { t } = useTranslation();
    const [chosen, setChosen] = useState<StatusMove | null>(null);
    const settingUp = SETTING_UP.includes(status);
    const titleOf = (move: StatusMove) =>
        t(
            `website.admin.moves.${move.value === 'active' && settingUp ? 'go_live' : move.value}.title`,
        );
    const hintOf = (move: StatusMove) =>
        t(
            `website.admin.moves.${move.value === 'active' && settingUp ? 'go_live' : move.value}.hint`,
        );

    return (
        <SectionCard
            title={t('website.admin.move_title')}
            badge={
                <StatusPill
                    tone={websiteStatusTone(status)}
                    label={statusLabel}
                />
            }
        >
            {moves.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('website.admin.no_moves')}
                </p>
            ) : (
                <div
                    className="grid gap-3 sm:grid-cols-[repeat(auto-fill,minmax(16rem,1fr))]"
                    data-test="status-moves"
                >
                    {moves.map((move) => {
                        const Icon = MOVE_ICONS[move.value] ?? CirclePause;

                        return (
                            <button
                                key={move.value}
                                type="button"
                                onClick={() => setChosen(move)}
                                data-test={`status-move-${move.value}`}
                                className="bg-card hover:border-foreground/25 hover:bg-muted/40 focus-visible:ring-ring flex items-center gap-3 rounded-xl border p-4 text-start transition-colors duration-300 focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'flex size-10 shrink-0 items-center justify-center rounded-lg',
                                        MOVE_TONES[move.value] ??
                                            'bg-muted text-muted-foreground',
                                    )}
                                >
                                    <Icon className="size-5" />
                                </span>
                                <span className="min-w-0">
                                    <span className="block font-medium">
                                        {titleOf(move)}
                                    </span>
                                    <span className="text-muted-foreground block text-sm">
                                        {hintOf(move)}
                                    </span>
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}

            {chosen && (
                <MoveDialog
                    websiteId={websiteId}
                    websiteName={websiteName}
                    move={chosen}
                    title={titleOf(chosen)}
                    hint={hintOf(chosen)}
                    maintenanceMessage={maintenanceMessage}
                    onClose={() => setChosen(null)}
                />
            )}
        </SectionCard>
    );
}

/** Why, and an optional note for the partner or for staff; then the move. */
function MoveDialog({
    websiteId,
    websiteName,
    move,
    title,
    hint,
    maintenanceMessage,
    onClose,
}: {
    websiteId: string;
    websiteName: string;
    move: StatusMove;
    title: string;
    hint: string;
    maintenanceMessage: string | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [notes, setNotes] = useState(false);
    const takesItDown = TAKES_IT_DOWN.includes(move.value);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>
                        {websiteName} · {hint}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...WebsiteController.updateStatus.form(websiteId)}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="status"
                                value={move.value}
                            />
                            <InputError message={errors.status} />

                            <div className="grid gap-2">
                                <Label htmlFor="website-reason">
                                    {t('website.admin.move_reason')}
                                </Label>
                                <ReasonTextarea
                                    context="website_status"
                                    id="website-reason"
                                    name="reason"
                                    rows={2}
                                    required
                                    minLength={10}
                                    maxLength={500}
                                />
                                <InputError message={errors.reason} />
                            </div>

                            {move.value === 'maintenance' && (
                                <div className="grid gap-2">
                                    <Label htmlFor="website-maintenance-message">
                                        {t('website.admin.move_maintenance')}
                                    </Label>
                                    <Textarea
                                        id="website-maintenance-message"
                                        name="maintenance_message"
                                        rows={2}
                                        maxLength={500}
                                        defaultValue={maintenanceMessage ?? ''}
                                    />
                                    <InputError
                                        message={errors.maintenance_message}
                                    />
                                </div>
                            )}

                            {notes ||
                            errors.internal_note ||
                            errors.public_note ? (
                                <div className="grid gap-4">
                                    <div className="grid gap-2">
                                        <Label htmlFor="website-public-note">
                                            {t(
                                                'website.admin.move_public_note',
                                            )}
                                        </Label>
                                        <Textarea
                                            id="website-public-note"
                                            name="public_note"
                                            rows={2}
                                            maxLength={1000}
                                        />
                                        <InputError
                                            message={errors.public_note}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="website-internal-note">
                                            {t(
                                                'website.admin.move_internal_note',
                                            )}
                                        </Label>
                                        <Textarea
                                            id="website-internal-note"
                                            name="internal_note"
                                            rows={2}
                                            maxLength={1000}
                                        />
                                        <InputError
                                            message={errors.internal_note}
                                        />
                                    </div>
                                </div>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setNotes(true)}
                                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-sm font-medium transition-colors duration-300"
                                >
                                    <Plus
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    {t('website.admin.add_notes')}
                                </button>
                            )}

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={onClose}
                                    disabled={processing}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                {takesItDown ? (
                                    <ConfirmButton
                                        type="submit"
                                        variant={
                                            move.value === 'suspended'
                                                ? 'destructive'
                                                : 'default'
                                        }
                                        disabled={processing}
                                        data-test="status-move-submit"
                                        confirm={{
                                            description: (
                                                <>
                                                    {t(
                                                        'common.confirm.description',
                                                    )}{' '}
                                                    <span className="text-foreground font-medium">
                                                        {websiteName} →{' '}
                                                        {move.label}
                                                    </span>
                                                </>
                                            ),
                                        }}
                                    >
                                        {processing && <Spinner />}
                                        {title}
                                    </ConfirmButton>
                                ) : (
                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        data-test="status-move-submit"
                                    >
                                        {processing && <Spinner />}
                                        {title}
                                    </Button>
                                )}
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
