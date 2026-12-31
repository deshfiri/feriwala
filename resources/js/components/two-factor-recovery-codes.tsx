import { Form } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Eye, EyeOff, RefreshCw } from '@/components/icons';
import Bar from '@/components/skeleton/bar';
import AlertError from '@/components/alert-error';
import ConfirmButton from '@/components/confirm/confirm-button';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { regenerateRecoveryCodes } from '@/routes/two-factor';

type Props = {
    recoveryCodesList: string[];
    fetchRecoveryCodes: () => Promise<void>;
    errors: string[];
};

export default function TwoFactorRecoveryCodes({
    recoveryCodesList,
    fetchRecoveryCodes,
    errors,
}: Props) {
    const { t } = useTranslation();
    const [codesAreVisible, setCodesAreVisible] = useState<boolean>(false);
    const codesSectionRef = useRef<HTMLDivElement | null>(null);
    const canRegenerateCodes = recoveryCodesList.length > 0 && codesAreVisible;

    const toggleCodesVisibility = useCallback(async () => {
        if (!codesAreVisible && !recoveryCodesList.length) {
            await fetchRecoveryCodes();
        }

        setCodesAreVisible(!codesAreVisible);

        if (!codesAreVisible) {
            setTimeout(() => {
                codesSectionRef.current?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'nearest',
                });
            });
        }
    }, [codesAreVisible, recoveryCodesList.length, fetchRecoveryCodes]);

    useEffect(() => {
        if (!recoveryCodesList.length) {
            void fetchRecoveryCodes();
        }
    }, [recoveryCodesList.length, fetchRecoveryCodes]);

    const RecoveryCodeIconComponent = codesAreVisible ? EyeOff : Eye;

    return (
        // In the recovery codes pop-up, which carries the title (Settings,
        // 2026-12-27).
        <div>
            <div className="flex flex-col gap-3 select-none sm:flex-row sm:items-center sm:justify-between">
                <Button
                    onClick={toggleCodesVisibility}
                    className="w-full sm:w-fit"
                    aria-expanded={codesAreVisible}
                    aria-controls="recovery-codes-section"
                >
                    <RecoveryCodeIconComponent
                        className="size-4"
                        aria-hidden="true"
                    />
                    {codesAreVisible
                        ? t('security.two_factor.recovery_codes.hide')
                        : t('security.two_factor.recovery_codes.view')}
                </Button>

                {canRegenerateCodes && (
                    <Form
                        {...regenerateRecoveryCodes.form()}
                        options={{ preserveScroll: true }}
                        onSuccess={fetchRecoveryCodes}
                    >
                        {({ processing }) => (
                            <ConfirmButton
                                variant="secondary"
                                type="submit"
                                disabled={processing}
                                className="w-full sm:w-auto"
                                aria-describedby="regenerate-warning"
                                confirm={{
                                    confirmLabel: t(
                                        'security.two_factor.recovery_codes.regenerate',
                                    ),
                                }}
                            >
                                <RefreshCw />{' '}
                                {t(
                                    'security.two_factor.recovery_codes.regenerate',
                                )}
                            </ConfirmButton>
                        )}
                    </Form>
                )}
            </div>
            <div
                id="recovery-codes-section"
                // Slides open: a height of `auto` cannot be moved to, a row
                // of a grid can.
                className={`grid transition-[grid-template-rows,opacity] duration-[240ms] ${codesAreVisible ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'}`}
                aria-hidden={!codesAreVisible}
            >
                <div className="min-h-0 space-y-3 overflow-hidden pt-3">
                    {errors?.length ? (
                        <AlertError errors={errors} />
                    ) : (
                        <>
                            <div
                                ref={codesSectionRef}
                                className="bg-muted grid gap-1 rounded-lg p-4 font-mono text-sm"
                                role="list"
                                aria-label={t(
                                    'security.two_factor.recovery_codes.list_label',
                                )}
                            >
                                {recoveryCodesList.length
                                    ? recoveryCodesList.map((code, index) => (
                                          <div
                                              key={index}
                                              role="listitem"
                                              className="select-text"
                                          >
                                              {code}
                                          </div>
                                      ))
                                    : Array.from({ length: 8 }, (_, index) => (
                                          <div key={index}>
                                              <Bar words={[12.6]} />
                                          </div>
                                      ))}
                            </div>

                            <div className="text-muted-foreground text-xs select-none">
                                <p id="regenerate-warning">
                                    {t(
                                        'security.two_factor.recovery_codes.warning',
                                        {
                                            button: t(
                                                'security.two_factor.recovery_codes.regenerate',
                                            ),
                                        },
                                    )}
                                </p>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
