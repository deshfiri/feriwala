<?php

namespace App\Http\Controllers;

use App\Domain\Storage\DirectUploads;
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
 * form is about to send (D71), so the files go there and not to the server.
 *
 * The browser says which form it is sending. Only a form whose route takes such
 * files (`direct-uploads`), in a panel the person is signed in to, is given
 * addresses: as many as it takes files, each for one file of the type and length
 * the browser said, and only the kinds of file the forms take. Anything else is
 * answered `direct: false`, and the browser sends the form as it always did: the
 * form's own route still decides who may send it, and judges the file.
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

        $fits = count($validated['files']) <= $most;
        $together = 0;

        foreach ($validated['files'] as $file) {
            $together += (int) $file['size'];
            $fits = $fits && (int) $file['size'] <= $mostBytes && DirectUploads::takes((string) ($file['type'] ?? ''));
        }

        $fits = $fits && $together <= (int) config('uploads.direct.most_megabytes_together') * 1024 * 1024;

        if (! $fits || ! $uploads->isReady()) {
            return response()->json(['direct' => false]);
        }

        $session = ReceiveDirectUploads::sessionOf($request);

        return response()->json([
            'direct' => true,
            'uploads' => array_map(
                fn (array $file) => $uploads->accept((string) $file['name'], strtolower((string) $file['type']), (int) $file['size'], $session),
                $validated['files'],
            ),
        ]);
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

    /** In a panel they are signed in to; a vendor, only while they may trade. */
    protected function mayUse(Request $request, Route $form): bool
    {
        $vendor = $request->user('supplier');

        return ReceiveDirectUploads::isTheirs($request, $form)
            && (! str_starts_with((string) $form->getName(), 'supplier.') || ($vendor instanceof Supplier && $vendor->isOperational()));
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
