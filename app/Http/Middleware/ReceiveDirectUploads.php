<?php

namespace App\Http\Middleware;

use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Storage\Exceptions\FileStorageNotReady;
use App\Domain\Storage\ManagedStorage;
use App\Http\Controllers\DirectUploadController;
use App\Models\User;
use App\Support\Security\SignInPortal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the files a form sent to Cloudflare R2 back where the form has them, so
 * the controller behind it finds ordinary uploads (D71).
 *
 * On a route it reads `direct-uploads:25,5,attachments`: at most 25 MB in one
 * file, at most 5 files, in the field `attachments`, or in the fields named after
 * it. Only those fields are looked at. The same words decide who may be given an
 * address to send a file to ({@see DirectUploadController}), so a route without
 * them never has a file sent around the server. **KYC documents and proof of a
 * contact are left out on purpose**: Banij encrypts those itself before they are
 * kept, so they must come to it first.
 */
class ReceiveDirectUploads
{
    /** The route middleware's name, with its words after a colon. */
    public const ALIAS = 'direct-uploads';

    public function __construct(
        protected DirectUploads $uploads,
        protected CompressUploadedImages $compress,
        protected ManagedStorage $storage,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws FileStorageNotReady
     */
    public function handle(Request $request, Closure $next, string $megabytes = '10', string $most = '1', string ...$fields): Response
    {
        $route = $request->route();

        // Somebody else's panel: nothing is fetched for them. The controller
        // refuses them, as it always did.
        if (! $route instanceof Route || ! self::isTheirs($request, $route)) {
            return $next($request);
        }

        $receipts = [];

        foreach ($fields as $field) {
            $found = $this->receiptsIn($request->request->all()[$field] ?? null);

            if ($found !== []) {
                $receipts[$field] = $found;
            }
        }

        // Said before anything is saved, so what is said is true: nothing was.
        if ($receipts !== [] || $request->files->count() > 0) {
            $this->storage->ensureCanKeep();
        }

        if ($receipts === []) {
            return $next($request);
        }

        $received = [];

        try {
            $this->putBack($request, $receipts, (int) $megabytes * 1024 * 1024, (int) $most, $received);

            // A photo that arrived over 2 MB is made smaller here, as a posted
            // one is on its way in (D66).
            $response = $this->compress->handle($request, $next);

            // Kept now, so the copies that waited are finished with. After a
            // refusal they stay: the corrected form names them again.
            if ($response->getStatusCode() < 400 && ! $request->session()->has('errors')) {
                array_map($this->uploads->discard(...), $received);
            }

            return $response;
        } finally {
            foreach ($received as $file) {
                @unlink($file->getPathname());
            }
        }
    }

    /** Whether a form is in a panel this person is signed in to. */
    public static function isTheirs(Request $request, Route $form): bool
    {
        $name = (string) $form->getName();

        if (str_starts_with($name, 'supplier.')) {
            return $request->user('supplier') !== null;
        }

        $user = $request->user('web');

        return $user instanceof User && (! str_starts_with($name, 'admin.') || SignInPortal::for($user) === SignInPortal::Admin);
    }

    /**
     * The name a receipt carries of the session it was given to: one that every
     * request of a page already shares, so files sent at the same moment do not
     * each make up their own. It changes with the sign-in.
     */
    public static function sessionOf(Request $request): string
    {
        return hash('sha256', 'direct-uploads|'.$request->session()->token());
    }

    /**
     * The receipts of one field, by their place in it: a field with one file, or
     * a plain list of them. Anything else a form could hold is none of this.
     *
     * @return array<int|string, string> empty when the field has none
     */
    protected function receiptsIn(mixed $value): array
    {
        $values = is_array($value) ? (array_is_list($value) ? $value : []) : ['' => $value];

        return array_filter($values, fn (mixed $one): bool => is_string($one) && str_starts_with($one, DirectUploads::PREFIX));
    }

    /**
     * @param  array<string, array<int|string, string>>  $receipts
     * @param  list<DirectUpload>  $received  filled as the files arrive, so each is tidied away whatever happens
     *
     * @throws ValidationException
     */
    protected function putBack(Request $request, array $receipts, int $mostBytes, int $most, array &$received): void
    {
        $this->refuseTooMuch($request, $receipts, $mostBytes, $most);

        $input = $request->request->all();

        foreach ($receipts as $field => $found) {
            $files = [];

            foreach ($found as $place => $receipt) {
                try {
                    $files[$place] = $received[] = $this->uploads->receive($receipt, self::sessionOf($request), $mostBytes);
                } catch (DirectUploadRefused $refused) {
                    throw $this->refusal($request, $field, $place, $refused);
                }
            }

            unset($input[$field]);

            // Beside any the browser posted itself, such as an empty one, which
            // the form has to be able to refuse.
            $posted = $request->files->all()[$field] ?? [];
            $request->files->set($field, $files[''] ?? [...array_values($files), ...(is_array($posted) ? array_values($posted) : [])]);
        }

        $request->request->replace($input);

        // The request keeps its own converted copy of the files once anything
        // has asked for one; forget it so what came from R2 is what is read.
        // @phpstan-ignore assign.propertyType (null is how the request knows to convert again)
        (fn () => $this->convertedFiles = null)->call($request);
    }

    /**
     * More than the form takes, one file named twice, or one that was not worth
     * sending: said from the receipts alone, before any file is fetched.
     *
     * @param  array<string, array<int|string, string>>  $receipts
     *
     * @throws ValidationException
     */
    protected function refuseTooMuch(Request $request, array $receipts, int $mostBytes, int $most): void
    {
        $mostTogether = DirectUploads::mostTogether($mostBytes);
        $seen = [];
        $unsent = null;

        foreach ($receipts as $field => $found) {
            foreach ($found as $place => $receipt) {
                $file = $this->uploads->describe($receipt);

                $refused = match (true) {
                    $file === null => $this->uploads->refusedBefore($receipt) ?? new DirectUploadRefused,
                    isset($seen[$file['key']]) => new DirectUploadRefused,
                    $file['size'] > $mostBytes => new DirectUploadRefused(DirectUploadRefused::TOO_LARGE, intdiv($mostBytes, 1024 * 1024)),
                    count($seen) >= $most => new DirectUploadRefused(DirectUploadRefused::TOO_MANY, $most),
                    array_sum($seen) + $file['size'] > $mostTogether => new DirectUploadRefused(DirectUploadRefused::TOO_MUCH, intdiv($mostTogether, 1024 * 1024)),
                    default => null,
                };

                // The others of a form that was not sent have no reason of their
                // own: the one that has is the one to name.
                if ($refused !== null && $refused->reason !== DirectUploadRefused::NOT_RECEIVED) {
                    throw $this->refusal($request, $field, $place, $refused);
                }

                $unsent ??= $refused === null ? null : $this->refusal($request, $field, $place, $refused);

                if ($file !== null) {
                    $seen[$file['key']] = $file['size'];
                }
            }
        }

        if ($unsent !== null) {
            throw $unsent;
        }
    }

    protected function refusal(Request $request, string $field, int|string $place, DirectUploadRefused $refused): ValidationException
    {
        return ValidationException::withMessages([
            // On the file and on its field: a form shows one or the other.
            $place === '' ? $field : "{$field}.{$place}" => $refused->getMessage(),
            $field => $refused->getMessage(),
            // Tells a page's form to send its files afresh next time. Whoever asked
            // for data sends them afresh anyway, and would count it as an error more.
            ...($refused->reason === DirectUploadRefused::NOT_RECEIVED && ($request->inertia() || ! $request->expectsJson()) ? ['uploads' => $refused->getMessage()] : []),
        ]);
    }
}
