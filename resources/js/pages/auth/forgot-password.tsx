import { Form, Head, Link } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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

    return (
        <>
            <Head title={t(`auth.forgot.heading.${portal}`)} />

            <div className="grid gap-5">
                {status && (
                    <Notice tone="success" inset>
                        {status}
                    </Notice>
                )}

                <Form
                    {...signInPortals[portal].sendResetLink()}
                    className="grid gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormField
                                label={t('auth.forgot.email')}
                                error={errors.email}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        type="email"
                                        name="email"
                                        autoComplete="off"
                                        autoFocus
                                        placeholder="email@example.com"
                                    />
                                )}
                            </FormField>

                            <SubmitButton
                                className="w-full"
                                processing={processing}
                                data-test="email-password-reset-link-button"
                            >
                                {t('auth.forgot.submit')}
                            </SubmitButton>
                        </>
                    )}
                </Form>

                <Button variant="outline" className="w-full" asChild>
                    <Link href={signInPortals[portal].login()}>
                        {t('auth.forgot.back')}
                    </Link>
                </Button>
            </div>
        </>
    );
}
