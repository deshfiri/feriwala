<?php

namespace App\Http\Controllers;

use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\ReceiveDirectUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Hands a signed-in person's browser an address in Cloudflare R2 for each file a
 * form is about to send (D73), so the files go there and not to the server.
 *
 * The browser says which form it is sending. Only a form whose route takes such
 * files (`direct-uploads`), in a panel the person is signed in to, is given
 * addresses: as many as it takes files, each for one file of the type and length
 * the browser said, and only the kinds of file the forms take.
 *
 * A file that form would refuse is not sent at all: the form carries the reason
 * in its place. A form whose files go another way, and every form until the
 * bucket takes files from browsers, is answered `direct: false` and sent as it
 * always was: its own route still decides who may send it, and judges the file.
 */
class DirectUploadController extends Controller
{
    public function __invoke(Request $request, DirectUploads $uploads, Router $router): JsonResponse
    {
        $validated = $request->validate([
            'for' => ['required', 'string', 'max:2048'],
            'method' => ['required', Rule::in(['POST', 'PUT', 'PATCH'])],
            'files' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'files.*.name' => ['required', 'string', 'max:500'],
            'files.*.type' => ['nullable', 'string', 'max:100'],
            'files.*.size' => ['required', 'integer', 'min:1'],
        ]);

        $form = $this->formAt($router, $validated['for'], $validated['method']);
        [$mostBytes, $most] = $form !== null && $this->mayUse($request, $form) ? $this->takes($form) : [0, 0];

        // Its files go another way, or the bucket does not take them from a browser yet.
        if ($form === null || $most === 0 || ! $uploads->isReady()) {
            return response()->json(['direct' => false]);
        }

        $refusals = $this->refusals($form, $validated['files'], $mostBytes, $most);

        if (array_filter($refusals) !== []) {
            return response()->json(['direct' => false, 'refused' => array_map($uploads->refuse(...), $refusals)]);
        }

        $session = ReceiveDirectUploads::sessionOf($request);
        $staff = $this->isStaffs($form);

        return response()->json([
            'direct' => true,
            'uploads' => array_map(
                fn (array $file) => $uploads->accept(
                    (string) $file['name'],
                    (string) DirectUploads::typeOf((string) $file['name'], (string) ($file['type'] ?? ''), $staff),
                    (int) $file['size'],
                    $session,
                ),
                $validated['files'],
            ),
        ]);
    }

    /**
     * Which of a form's files it would refuse, and why, so that they are not sent
     * anywhere only to be turned away.
     *
     * @param  list<array<string, mixed>>  $files
     * @return list<DirectUploadRefused|null> one for each file
     */
    protected function refusals(Route $form, array $files, int $mostBytes, int $most): array
    {
        $together = 0;
        $mostTogether = DirectUploads::mostTogether($mostBytes);
        $staff = $this->isStaffs($form);

        return array_map(function (array $file, int $place) use (&$together, $mostTogether, $staff, $mostBytes, $most): ?DirectUploadRefused {
            $together += (int) $file['size'];

            return match (true) {
                DirectUploads::typeOf((string) $file['name'], (string) ($file['type'] ?? ''), $staff) === null => new DirectUploadRefused(DirectUploadRefused::WRONG_TYPE),
                (int) $file['size'] > $mostBytes => new DirectUploadRefused(DirectUploadRefused::TOO_LARGE, intdiv($mostBytes, 1024 * 1024)),
                $place >= $most => new DirectUploadRefused(DirectUploadRefused::TOO_MANY, $most),
                $together > $mostTogether => new DirectUploadRefused(DirectUploadRefused::TOO_MUCH, intdiv($mostTogether, 1024 * 1024)),
                default => null,
            };
        }, $files, array_keys($files));
    }

    protected function isStaffs(Route $form): bool
    {
        return str_starts_with((string) $form->getName(), 'admin.');
    }

    /**
     * The route a form goes to, if there is one at that address. A form that
     * cannot use PATCH says in the address what it means (`?_method=PATCH`).
     */
    protected function formAt(Router $router, string $url, string $method): ?Route
    {
        $parts = (array) parse_url($url);

        try {
            return $router->getRoutes()->match(Request::create(
                '/'.ltrim((string) ($parts['path'] ?? ''), '/').(isset($parts['query']) ? '?'.$parts['query'] : ''),
                $method,
            ));
        } catch (HttpExceptionInterface) {
            return null;
        }
    }

    /**
     * In a panel they are signed in to; a vendor, only while they may trade,
     * except on its support tickets, which any vendor may use (D137).
     */
    protected function mayUse(Request $request, Route $form): bool
    {
        $vendor = $request->user('supplier');
        $name = (string) $form->getName();

        return ReceiveDirectUploads::isTheirs($request, $form)
            && (! str_starts_with($name, 'supplier.')
                || ($vendor instanceof Supplier && ($vendor->isOperational() || str_starts_with($name, 'supplier.support.'))));
    }

    /** @return array{0: int, 1: int} the most bytes in one file, and the most files; none when its files come another way */
    protected function takes(Route $form): array
    {
        foreach ($form->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, ReceiveDirectUploads::ALIAS.':')) {
                [$megabytes, $most] = [...explode(',', Str::after($middleware, ':')), '1'];

                return [(int) $megabytes * 1024 * 1024, (int) $most];
            }
        }

        return [0, 0];
    }
}
