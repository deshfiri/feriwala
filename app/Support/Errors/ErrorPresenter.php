<?php

namespace App\Support\Errors;

use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Support\Security\SignInPortal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns anything that went wrong into what the person is told: a short title,
 * the actual reason, what to do about it, the one button that helps, and —
 * for a fault on our side — a reference to quote.
 *
 * Never shows a raw exception. What an exception says is only passed on when
 * it was written for the person reading it: a restriction thrown on purpose
 * ({@see RestrictedAccess}), a business rule refusing (the `*Refused`
 * exceptions under app/Domain), or a 4xx abort given its own sentence. Server
 * faults say what happened in plain words and keep the details in the log.
 */
class ErrorPresenter
{
    /** What Laravel and Symfony say when nobody wrote a reason; never worth repeating. */
    private const GENERIC_MESSAGES = [
        '', 'This action is unauthorized.', 'Forbidden', 'Unauthorized', 'Not Found', 'Unauthenticated.',
        'Too Many Attempts.', 'CSRF token mismatch.', 'Page Expired', 'Server Error', 'Service Unavailable',
    ];

    public function __construct(protected ErrorReference $reference) {}

    /**
     * @return array{
     *     kind: string, status: int, tone: string, title: string, reason: string, solution: string,
     *     action: array{key: string, label: string, href: string|null, method: string}|null,
     *     support: array{label: string, href: string}|null,
     *     retry: bool, reference: string|null,
     *     labels: array<string, string>
     * }
     */
    public function present(Throwable $e, int $status, Request $request): array
    {
        [$kind, $reason, $action] = $this->classify($e, $status);

        if ($kind === ErrorKind::Validation && $reason === null) {
            $kind = ErrorKind::Refused;
        }

        /*
         * An administrator viewing a partner's dashboard has swapped this
         * browser's sign-in for the partner's, so every admin page refuses
         * them, in this tab and in any other still showing the admin panel.
         * That is not a missing permission: say what it is, and offer the way
         * back, straight to the admin page they were opening (owner,
         * 2026-12-22).
         */
        if ($kind === ErrorKind::Permission && $this->viewingAsPartnerOnAdmin($request)) {
            $kind = ErrorKind::ViewingAsPartner;
            $partner = $request->user('web');
            $reason = __('errors.kinds.viewing_as_partner.reason', ['name' => $partner instanceof User ? $partner->name : '']);
            $action = new ErrorAction(
                key: 'return_to_admin',
                label: __('errors.actions.return_to_admin'),
                href: route('impersonation.stop', ['to' => '/'.ltrim($request->path(), '/')]),
                method: 'post',
            );
        }

        $reference = $kind->isTechnical() ? $this->reference->get() : null;
        $who = $this->audience($request);

        return [
            'kind' => $kind->value,
            'status' => $status,
            'tone' => $kind->tone(),
            'title' => __('errors.kinds.'.$kind->value.'.title'),
            'reason' => $reason ?? __('errors.kinds.'.$kind->value.'.reason'),
            'solution' => __('errors.kinds.'.$kind->value.'.solution'),
            'action' => ($action ?? $this->actionFor($kind, $who, $request))?->toArray(),
            'support' => $this->support($kind, $who),
            'retry' => $kind->isRetryable(),
            'reference' => $reference,
            'labels' => self::labels(),
        ];
    }

    /**
     * The words the pop-up frames every error with, in the current language.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'close' => __('errors.labels.close'),
            'solution' => __('errors.labels.solution'),
            'reference' => __('errors.labels.reference'),
            'copy' => __('errors.labels.copy'),
            'copied' => __('errors.labels.copied'),
            'retry' => __('errors.labels.retry'),
            'reload' => __('errors.labels.reload'),
        ];
    }

    /**
     * @return array{0: ErrorKind, 1: string|null, 2: ErrorAction|null}
     */
    protected function classify(Throwable $e, int $status): array
    {
        if ($e instanceof RestrictedAccess) {
            return [$e->kind, $e->reason, $e->action];
        }

        if ($e instanceof TokenMismatchException) {
            return [ErrorKind::SessionExpired, null, null];
        }

        if ($e instanceof ThrottleRequestsException) {
            $retry = (int) ($e->getHeaders()['Retry-After'] ?? 0);

            return [ErrorKind::TooManyRequests, $retry > 0 ? trans_choice('errors.retry_after', $retry, ['seconds' => $retry]) : null, null];
        }

        if ($e instanceof AuthenticationException) {
            return [ErrorKind::SessionExpired, null, null];
        }

        if ($e instanceof ModelNotFoundException) {
            return [ErrorKind::NotFound, null, null];
        }

        if ($e instanceof AuthorizationException) {
            return [ErrorKind::Permission, $this->ownWords($e->getMessage()), null];
        }

        if ($this->isDomainRefusal($e)) {
            return [$this->refusalKind($e), $this->ownWords($e->getMessage()), null];
        }

        $kind = ErrorKind::forStatus($status);

        // A 4xx abort with its own sentence was written for the reader; a 5xx never is.
        $reason = $status < 500 && $e instanceof HttpExceptionInterface && $status !== 404
            ? $this->ownWords($e->getMessage())
            : null;

        return [$this->refineByMessage($kind, $reason), $reason, null];
    }

    /** A business rule refusing: the exceptions under app/Domain/*\/Exceptions. */
    protected function isDomainRefusal(Throwable $e): bool
    {
        return (bool) preg_match('/^App\\\\Domain\\\\[A-Za-z]+\\\\Exceptions\\\\/', $e::class);
    }

    protected function refusalKind(Throwable $e): ErrorKind
    {
        $class = class_basename($e);
        $message = Str::lower($e->getMessage());

        return match (true) {
            str_contains($class, 'Wallet') && (str_contains($message, 'available') || str_contains($message, 'balance')) => ErrorKind::InsufficientBalance,
            $class === 'KycIncomplete', $class === 'KycUploadRefused' => ErrorKind::Kyc,
            $class === 'StaffLimitReached', $class === 'FulfilmentCapacityExhausted' => ErrorKind::PackageLimit,
            in_array($class, ['CheckoutRefused', 'PartnerGatewayRefused', 'RefundRefused'], true) => ErrorKind::Payment,
            in_array($class, ['CourierProviderUnavailable', 'UnsupportedCourierOperation'], true) => ErrorKind::Integration,
            default => ErrorKind::Refused,
        };
    }

    /** A bare 403 that names a package or verification problem gets that kind's button. */
    protected function refineByMessage(ErrorKind $kind, ?string $reason): ErrorKind
    {
        if ($kind !== ErrorKind::Permission || $reason === null) {
            return $kind;
        }

        $text = Str::lower($reason);

        return match (true) {
            str_contains($text, 'package') => ErrorKind::PackageFeature,
            (str_contains($text, 'vendor account') || str_contains($text, 'supplier account')) && str_contains($text, 'approved') => ErrorKind::SupplierNotApproved,
            str_contains($text, 'verif') || str_contains($text, 'kyc') => ErrorKind::AccountUnverified,
            str_contains($text, 'suspend') || str_contains($text, 'inactive') => ErrorKind::AccountInactive,
            default => $kind,
        };
    }

    /** The exception's own sentence, when somebody wrote one; otherwise the kind's standard reason. */
    protected function ownWords(string $message): ?string
    {
        $message = trim($message);

        if (in_array($message, self::GENERIC_MESSAGES, true) || mb_strlen($message) > 500) {
            return null;
        }

        // Anything that looks like code, SQL or a path is not for the reader.
        if (preg_match('/SQLSTATE|\\\\[A-Z][A-Za-z]+\\\\|\.php|select |insert into|update .* set |\{\{|::/i', $message)) {
            return null;
        }

        return $message;
    }

    /** An admin page, asked for while this browser is signed in as a partner an administrator is viewing. */
    protected function viewingAsPartnerOnAdmin(Request $request): bool
    {
        return $request->hasSession()
            && $request->session()->has('impersonation.admin_id')
            && ($request->routeIs('admin.*') || $request->is('admin', 'admin/*'));
    }

    /** Which panel the person is in, so a button leads somewhere they can open. */
    protected function audience(Request $request): string
    {
        if ($request->user('supplier') instanceof Supplier || $request->is('vendor', 'vendor/*')) {
            return 'supplier';
        }

        $user = $request->user();

        if ($user instanceof User && $user->businessAccount !== null) {
            return 'partner';
        }

        return match (true) {
            ! $user instanceof User => 'guest',
            SignInPortal::for($user) === SignInPortal::Admin => 'staff',
            // Neither a business nor a role: left one, or not given one yet.
            default => 'person',
        };
    }

    protected function actionFor(ErrorKind $kind, string $who, Request $request): ?ErrorAction
    {
        $route = match ($who) {
            'partner' => match ($kind) {
                ErrorKind::PackageExpired => 'subscription.renew.show',
                ErrorKind::PackageFeature, ErrorKind::PackageLimit => 'subscription.change.index',
                ErrorKind::InsufficientBalance => 'wallet.top-up.create',
                ErrorKind::Kyc, ErrorKind::AccountUnverified => 'kyc.create',
                ErrorKind::WebsiteExpired => 'websites.index',
                ErrorKind::FeatureRestricted => 'support.create',
                ErrorKind::Permission, ErrorKind::WrongAccount, ErrorKind::NotFound, ErrorKind::AccountInactive => 'dashboard',
                default => null,
            },
            'supplier' => match ($kind) {
                ErrorKind::Kyc, ErrorKind::AccountUnverified, ErrorKind::SupplierNotApproved => 'supplier.kyc.create',
                ErrorKind::FeatureRestricted => 'supplier.support.create',
                ErrorKind::Permission, ErrorKind::WrongAccount, ErrorKind::NotFound => 'supplier.dashboard',
                default => null,
            },
            'staff' => match ($kind) {
                ErrorKind::Permission, ErrorKind::WrongAccount, ErrorKind::NotFound => 'admin.dashboard',
                default => null,
            },
            'person' => match ($kind) {
                ErrorKind::Permission, ErrorKind::WrongAccount, ErrorKind::NotFound => 'profile.edit',
                default => null,
            },
            default => match ($kind) {
                ErrorKind::SessionExpired, ErrorKind::Permission => SignInPortal::forGuest($request)->loginRoute(),
                default => null,
            },
        };

        if ($route !== null && Route::has($route)) {
            $key = match ($who) {
                'guest' => 'sign_in',
                'person' => 'profile',
                default => $this->actionKey($kind),
            };

            return new ErrorAction(key: $key, label: __('errors.actions.'.$key), href: route($route));
        }

        return match (true) {
            $kind === ErrorKind::SessionExpired => new ErrorAction('reload', __('errors.actions.reload')),
            $kind->isRetryable() => new ErrorAction('retry', __('errors.actions.retry')),
            default => null,
        };
    }

    protected function actionKey(ErrorKind $kind): string
    {
        return match ($kind) {
            ErrorKind::PackageExpired => 'renew_package',
            ErrorKind::PackageFeature, ErrorKind::PackageLimit => 'upgrade_package',
            ErrorKind::InsufficientBalance => 'add_balance',
            ErrorKind::Kyc, ErrorKind::AccountUnverified, ErrorKind::SupplierNotApproved => 'verify_account',
            ErrorKind::WebsiteExpired => 'websites',
            ErrorKind::FeatureRestricted => 'contact_support',
            default => 'dashboard',
        };
    }

    /**
     * "Contact Support" for a partner when the problem is ours or the way
     * forward is not theirs to take. Staff and suppliers are not sent to the
     * partner support desk.
     *
     * @return array{label: string, href: string}|null
     */
    protected function support(ErrorKind $kind, string $who): ?array
    {
        $helps = $kind->isTechnical() || in_array($kind, [ErrorKind::Permission, ErrorKind::WrongAccount, ErrorKind::AccountInactive, ErrorKind::Payment, ErrorKind::Refused], true);

        if ($who !== 'partner' || ! $helps || ! Route::has('support.create')) {
            return null;
        }

        return ['label' => __('errors.actions.contact_support'), 'href' => route('support.create')];
    }
}
