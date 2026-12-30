import { Form } from '@inertiajs/react';
import { useState } from 'react';
import {
    Ban,
    ChevronDown,
    CirclePause,
    Plus,
    Rocket,
    Trash2,
    Wrench,
    type LucideIcon,
} from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import ReasonTextarea from '@/components/forms/reason-textarea';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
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
    active: 'text-success',
    temporarily_disabled: 'text-neutral-status',
    suspended: 'text-danger',
    maintenance: 'text-warning',
};

const DOT_TONES: Record<string, string> = {
    success: 'bg-success',
    warning: 'bg-warning',
    danger: 'bg-danger',
    info: 'bg-info',
    neutral: 'bg-neutral-status',
};

/**
 * Where a partner storefront stands, as one small button in the page's header
 * (owner, 2026-12-21: "just an option in the Banij Link"). It opens the moves
 * staff may make from there, and deleting; each opens one small window asking
 * why. The moves are the server's: nothing here decides what is allowed.
 */
export default function WebsiteStatusMenu({
    websiteId,
    websiteName,
    status,
    statusLabel,
    maintenanceMessage = null,
    moves,
    canDelete = false,
}: {
    websiteId: string;
    websiteName: string;
    status: string;
    statusLabel: string;
    /** What customers were last told, to start the maintenance message from. */
    maintenanceMessage?: string | null;
    moves: StatusMove[];
    canDelete?: boolean;
}) {
    const { t } = useTranslation();
    const [chosen, setChosen] = useState<StatusMove | null>(null);
    const [deleting, setDeleting] = useState(false);
    const settingUp = SETTING_UP.includes(status);
    const wordOf = (move: StatusMove, word: 'title' | 'hint') =>
        t(
            `website.admin.moves.${move.value === 'active' && settingUp ? 'go_live' : move.value}.${word}`,
        );

    // A closed website goes nowhere; its status is beside its name.
    if (moves.length === 0 && !canDelete) {
        return null;
    }

    return (
        <>
            <DropdownMenu>
                {/* The slot's name gives it the height of the buttons beside it. */}
                <DropdownMenuTrigger asChild data-slot="button">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        data-test="status-menu"
                    >
                        <span
                            aria-hidden="true"
                            className={cn(
                                'size-2 shrink-0 rounded-full',
                                DOT_TONES[websiteStatusTone(status)] ??
                                    DOT_TONES.neutral,
                            )}
                        />
                        {t('website.admin.status_now', { status: statusLabel })}
                        <ChevronDown
                            aria-hidden="true"
                            className="text-muted-foreground"
                        />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="min-w-48">
                    {moves.map((move) => {
                        const Icon = MOVE_ICONS[move.value] ?? CirclePause;

                        return (
                            <DropdownMenuItem
                                key={move.value}
                                onSelect={() => setChosen(move)}
                                data-test={`status-move-${move.value}`}
                            >
                                <Icon
                                    aria-hidden="true"
                                    className={MOVE_TONES[move.value]}
                                />
                                {wordOf(move, 'title')}
                            </DropdownMenuItem>
                        );
                    })}
                    {canDelete && (
                        <>
                            {moves.length > 0 && <DropdownMenuSeparator />}
                            <DropdownMenuItem
                                variant="destructive"
                                onSelect={() => setDeleting(true)}
                                data-test="website-delete-open"
                            >
                                <Trash2 aria-hidden="true" />
                                {t('website.admin.delete_submit')}
                            </DropdownMenuItem>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>

            {chosen && (
                <MoveDialog
                    websiteId={websiteId}
                    websiteName={websiteName}
                    move={chosen}
                    title={wordOf(chosen, 'title')}
                    hint={wordOf(chosen, 'hint')}
                    maintenanceMessage={maintenanceMessage}
                    onClose={() => setChosen(null)}
                />
            )}

            {deleting && (
                <DeleteWebsiteDialog
                    websiteId={websiteId}
                    websiteName={websiteName}
                    onClose={() => setDeleting(false)}
                />
            )}
        </>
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
                                        placeholder={t(
                                            'placeholder.shop_message',
                                        )}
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
                                            placeholder={t(
                                                'placeholder.their_note',
                                            )}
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
                                            placeholder={t(
                                                'support.note_placeholder',
                                            )}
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

/**
 * Deleting is closing: the website's records stay, its slot is freed. Asked
 * for why, then once more before it goes.
 */
function DeleteWebsiteDialog({
    websiteId,
    websiteName,
    onClose,
}: {
    websiteId: string;
    websiteName: string;
    onClose: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('website.admin.delete_title')}</DialogTitle>
                    <DialogDescription>
                        {websiteName} · {t('website.admin.delete_hint')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...WebsiteController.destroy.form(websiteId)}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="website-delete-reason">
                                    {t('website.admin.delete_reason')}
                                </Label>
                                <ReasonTextarea
                                    context="website_delete"
                                    id="website-delete-reason"
                                    name="reason"
                                    rows={2}
                                    required
                                    minLength={10}
                                    maxLength={500}
                                />
                                <InputError message={errors.reason} />
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={onClose}
                                    disabled={processing}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <ConfirmButton
                                    type="submit"
                                    variant="destructive"
                                    disabled={processing}
                                    data-test="website-delete-submit"
                                    confirm={{
                                        description: t(
                                            'website.admin.delete_confirm',
                                        ),
                                        confirmLabel: t(
                                            'website.admin.delete_submit',
                                        ),
                                    }}
                                >
                                    {processing && <Spinner />}
                                    {t('website.admin.delete_submit')}
                                </ConfirmButton>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
