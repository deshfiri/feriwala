import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Check, Copy, RotateCcw } from '@/components/icons';
import StorageSettingsController from '@/actions/App/Http/Controllers/Admin/StorageSettingsController';
import Notice from '@/components/notice';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslation } from '@/hooks/use-translation';

export type UploadsStatus = {
    /** Whether browsers send files straight to the bucket today. */
    straight: boolean;
    /** The last look at this bucket; null when there has been none. */
    check: { reason: string | null; checked_at: string } | null;
    /** Whether pasting the rule into Cloudflare is what is left to do. */
    needs_rule: boolean;
    /** The bucket's rule that allows it, ready to paste into Cloudflare. */
    rule: string;
};

/**
 * How uploaded files reach Cloudflare R2 (D73): straight from the browser, or
 * through the server until the bucket allows that. Banij adds the bucket's rule
 * itself where its key may; where it may not, this says what to paste and where.
 */
export default function UploadsCard({
    uploads,
    bucket,
    canManage,
}: {
    uploads: UploadsStatus;
    bucket: string | null;
    canManage: boolean;
}) {
    const { t, locale } = useTranslation();
    const [checking, setChecking] = useState(false);
    const [copiedText, copy] = useClipboard();
    const copied = copiedText === uploads.rule;
    const pasteRule = uploads.needs_rule;

    const check = () =>
        router.post(
            StorageSettingsController.checkDirectUploads.url(),
            {},
            {
                preserveScroll: true,
                onStart: () => setChecking(true),
                onFinish: () => setChecking(false),
            },
        );

    return (
        <SectionCard
            title={t('uploads.settings.title')}
            description={t('uploads.settings.never_kept')}
            actions={
                <StatusPill
                    tone={uploads.straight ? 'success' : 'warning'}
                    label={t(
                        uploads.straight
                            ? 'uploads.settings.straight'
                            : 'uploads.settings.through_server',
                    )}
                />
            }
        >
            <div className="space-y-4 text-sm" data-test="uploads-card">
                <p>
                    {t(
                        uploads.straight
                            ? 'uploads.settings.straight_body'
                            : 'uploads.settings.through_server_body',
                    )}{' '}
                    <span className="text-muted-foreground">
                        {t('uploads.settings.encrypted_note')}
                    </span>
                </p>

                {!uploads.straight && canManage && pasteRule && (
                    <Notice
                        tone="warning"
                        inset
                        title={t('uploads.settings.one_step')}
                    >
                        {uploads.check?.reason && <p>{uploads.check.reason}</p>}
                        <p>
                            {t('uploads.settings.steps', {
                                bucket: bucket ?? '',
                            })}
                        </p>
                    </Notice>
                )}

                {!uploads.straight &&
                    canManage &&
                    !pasteRule &&
                    uploads.check?.reason && (
                        <Notice tone="warning" inset>
                            {uploads.check.reason}
                        </Notice>
                    )}

                {!uploads.straight && canManage && pasteRule && (
                    <div className="bg-muted/40 relative rounded-lg border">
                        <pre
                            className="overflow-x-auto p-4 pr-14 font-mono text-xs leading-relaxed"
                            aria-label={t('uploads.settings.copy_rule')}
                            tabIndex={0}
                        >
                            {uploads.rule}
                        </pre>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="absolute top-2 right-2"
                            onClick={() => void copy(uploads.rule)}
                            aria-label={t('common.clipboard.copy', {
                                label: t('uploads.settings.copy_rule'),
                            })}
                            data-test="copy-upload-rule"
                        >
                            {copied ? (
                                <Check aria-hidden="true" />
                            ) : (
                                <Copy aria-hidden="true" />
                            )}
                        </Button>
                    </div>
                )}

                {canManage && (
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={check}
                            disabled={checking}
                            data-test="check-uploads"
                        >
                            {checking ? (
                                <Spinner />
                            ) : (
                                <RotateCcw aria-hidden="true" />
                            )}
                            {t(
                                checking
                                    ? 'uploads.settings.checking'
                                    : 'uploads.settings.check_again',
                            )}
                        </Button>
                        {uploads.check && (
                            <span className="text-muted-foreground text-xs">
                                {t('uploads.settings.last_checked', {
                                    at: new Date(
                                        uploads.check.checked_at,
                                    ).toLocaleString(locale),
                                })}
                            </span>
                        )}
                    </div>
                )}
            </div>
        </SectionCard>
    );
}
