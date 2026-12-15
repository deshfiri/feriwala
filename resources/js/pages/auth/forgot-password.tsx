// Components
import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';

export default function ForgotPassword({
    status,
    portal = 'partner',
}: {
    status?: string;
    portal?: SignInPortal;
}) {
    const { t } = useTranslation();

    setLayoutProps({
        title: t('auth.forgot.title'),
        description: t('auth.forgot.description'),
    });

    return (
        <>
            <Head title={t('auth.forgot.title')} />

            {status && (
                <div
                    className="mb-4 text-center text-sm font-medium text-green-600"
                    role="status"
                >
                    {status}
                </div>
            )}

            <div className="space-y-6">
                <Form {...signInPortals[portal].sendResetLink()}>
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('auth.forgot.email')}
                                </Label>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    autoComplete="off"
                                    autoFocus
                                    placeholder="email@example.com"
                                />

                                <InputError message={errors.email} />
                            </div>

                            <div className="my-6 flex items-center justify-start">
                                <Button
                                    className="w-full"
                                    disabled={processing}
                                    data-test="email-password-reset-link-button"
                                >
                                    {processing && (
                                        <LoaderCircle className="h-4 w-4 animate-spin" />
                                    )}
                                    {t('auth.forgot.submit')}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                <div className="text-muted-foreground space-x-1 text-center text-sm">
                    <span>{t('auth.forgot.return_to')}</span>
                    <TextLink href={signInPortals[portal].login()}>
                        {t('auth.forgot.log_in')}
                    </TextLink>
                </div>
            </div>
        </>
    );
}
