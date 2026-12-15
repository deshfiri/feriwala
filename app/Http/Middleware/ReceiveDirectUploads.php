<?php

namespace App\Http\Middleware;

use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the files a form sent to Cloudflare R2 back where the form has them, so
 * the controller behind it finds ordinary uploads (D71).
 *
 * On a route it reads as `direct-uploads:25`: this form takes files that came
 * straight to R2, each of at most 25 MB. The number also decides who may be
 * given an address to send a file to ({@see DirectUploadController}), so a route
 * without it never has a file sent around the server. **KYC documents and proof
 * of a contact are left out on purpose**: Banij encrypts those itself before
 * they are kept, so they must come to it first.
 */
class ReceiveDirectUploads
{
    /** Which session a receipt was given to. Lasts past a new session id, and ends with the sign-in. */
    private const SESSION = 'uploads.session';

    public function __construct(
        protected DirectUploads $uploads,
        protected CompressUploadedImages $compress,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $megabytes = '10'): Response
    {
        $received = [];
        $input = $request->request->all();
        $files = $this->take($input, self::sessionOf($request), (int) $megabytes * 1024 * 1024, '', $received);

        if ($received === []) {
            return $next($request);
        }

        $request->request->replace($input);
        $request->files->replace(array_replace_recursive($request->files->all(), $files));

        // The request keeps its own converted copy of the files once anything
        // has asked for one; forget it so what came from R2 is what is read.
        // @phpstan-ignore assign.propertyType (null is how the request knows to convert again)
        (fn () => $this->convertedFiles = null)->call($request);

        try {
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

    /** The name a receipt carries of the session it was given to. */
    public static function sessionOf(Request $request): string
    {
        $session = $request->session();

        if (! is_string($session->get(self::SESSION))) {
            $session->put(self::SESSION, Str::random(40));
        }

        return (string) $session->get(self::SESSION);
    }

    /**
     * Takes the receipts out of the form's fields, and hands back the files they
     * stand for under the same names.
     *
     * @param  array<array-key, mixed>  $input
     * @param  list<DirectUpload>  $received
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    protected function take(array &$input, string $session, int $mostBytes, string $under, array &$received): array
    {
        $files = [];

        foreach ($input as $name => $value) {
            $field = $under === '' ? (string) $name : "{$under}.{$name}";

            if (is_array($value)) {
                $found = $this->take($value, $session, $mostBytes, $field, $received);

                if ($found !== []) {
                    $files[$name] = $found;
                    $input[$name] = $value;

                    if ($value === []) {
                        unset($input[$name]);
                    }
                }
            } elseif (is_string($value) && str_starts_with($value, DirectUploads::PREFIX)) {
                unset($input[$name]);

                try {
                    // No form is given more than this many addresses at once.
                    if (count($received) >= (int) config('uploads.direct.max_files')) {
                        throw new DirectUploadRefused;
                    }

                    $files[$name] = $received[] = $this->uploads->receive($value, $session, $mostBytes);
                } catch (DirectUploadRefused $refused) {
                    foreach ($received as $file) {
                        @unlink($file->getPathname());
                    }

                    // `uploads` tells the browser to send its files afresh next time.
                    throw ValidationException::withMessages([$field => $refused->getMessage(), 'uploads' => $refused->getMessage()]);
                }
            }
        }

        return $files;
    }
}
