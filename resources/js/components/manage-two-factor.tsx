import { Form } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { LockKeyhole } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import DetailList, { DetailItem } from '@/components/detail-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

export default function ManageTwoFactor(props: Props) {
    const { t } = useTranslation();
    const requiresConfirmation = props.requiresConfirmation ?? false;
    const twoFactorEnabled = props.twoFactorEnabled ?? false;

    const {
        qrCodeSvg,
        hasSetupData,
        manualSetupKey,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        errors,
    } = useTwoFactorAuth();
    const [showSetupModal, setShowSetupModal] = useState<boolean>(false);
    const [showCodes, setShowCodes] = useState<boolean>(false);
    const prevTwoFactorEnabled = useRef(twoFactorEnabled);

    useEffect(() => {
        if (prevTwoFactorEnabled.current && !twoFactorEnabled) {
            clearTwoFactorAuthData();
        }

        prevTwoFactorEnabled.current = twoFactorEnabled;
    }, [twoFactorEnabled, clearTwoFactorAuthData]);

    if (!(props.canManageTwoFactor ?? false)) {
        return null;
    }

    /*
     * The Two-factor card: On or Off beside the title, and the buttons that
     * change it. Recovery codes open in the card itself.
     */
    const actions = twoFactorEnabled ? (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                aria-expanded={showCodes}
                onClick={() => setShowCodes(!showCodes)}
            >
                <LockKeyhole />
                {t('security.two_factor.codes')}
            </Button>
            <Form {...disable.form()} className="max-sm:flex-1">
                {({ processing }) => (
                    <ConfirmButton
                        variant="outline"
                        size="sm"
                        type="submit"
                        disabled={processing}
                        className="text-danger hover:text-danger w-full"
                        confirm={{
                            title: t('security.two_factor.turn_off_title'),
                            description: t(
                                'security.two_factor.turn_off_description',
                            ),
                            confirmLabel: t('security.two_factor.turn_off'),
                        }}
                    >
                        {t('security.two_factor.turn_off')}
                    </ConfirmButton>
                )}
            </Form>
        </>
    ) : hasSetupData ? (
        <Button size="sm" onClick={() => setShowSetupModal(true)}>
            {t('security.two_factor.continue_setup')}
        </Button>
    ) : (
        <Form
            {...enable.form()}
            onSuccess={() => setShowSetupModal(true)}
            className="max-sm:flex-1"
        >
            {({ processing }) => (
                <Button
                    type="submit"
                    size="sm"
                    disabled={processing}
                    className="w-full"
                    data-test="turn-on-two-factor"
                >
                    {t('security.two_factor.turn_on')}
                </Button>
            )}
        </Form>
    );

    return (
        <SectionCard
            title={t('security.two_factor.title')}
            badge={
                <StatusPill
                    tone={twoFactorEnabled ? 'success' : 'warning'}
                    label={t(
                        twoFactorEnabled
                            ? 'security.two_factor.on'
                            : 'security.two_factor.off',
                    )}
                />
            }
            actions={actions}
        >
            <DetailList>
                <DetailItem label={t('security.two_factor.how')}>
                    {t('security.two_factor.row_hint')}
                </DetailItem>
            </DetailList>

            {/* Opened by Recovery codes, in the card itself. */}
            {twoFactorEnabled && showCodes && (
                <div className="mt-4 space-y-3 border-t pt-4 sm:mt-5">
                    <p className="text-sm">
                        {t('security.two_factor.recovery_codes.description')}
                    </p>
                    <TwoFactorRecoveryCodes
                        recoveryCodesList={recoveryCodesList}
                        fetchRecoveryCodes={fetchRecoveryCodes}
                        errors={errors}
                    />
                </div>
            )}
            <TwoFactorSetupModal
                isOpen={showSetupModal}
                onClose={() => setShowSetupModal(false)}
                requiresConfirmation={requiresConfirmation}
                twoFactorEnabled={twoFactorEnabled}
                qrCodeSvg={qrCodeSvg}
                manualSetupKey={manualSetupKey}
                clearSetupData={clearSetupData}
                fetchSetupData={fetchSetupData}
                errors={errors}
            />
        </SectionCard>
    );
}
