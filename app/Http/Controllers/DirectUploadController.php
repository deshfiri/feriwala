<?php

namespace App\Http\Controllers;

use App\Domain\Storage\DirectUploads;
use App\Http\Middleware\ReceiveDirectUploads;
use App\Models\User;
use App\Support\Security\SignInPortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Hands a signed-in person's browser an address in Cloudflare R2 for each file a
 * form is about to send (D71), so the files go there and not to the server.
 *
 * The browser says which form it is sending. Only a form whose route takes such
 * files (`direct-uploads`), in a panel the person is signed in to, is given
 * addresses, and only for files within that route's size. Anything else is
 * answered `direct: false`, and the browser sends the form as it always did: the
 * form's own route still decides who may send it.
 */
class DirectUploadController extends Controller
{
    public function __invoke(Request $request, DirectUploads $uploads, Router $router): JsonResponse
    {
        $validated = $request->validate([
            'for' => ['required', 'string', 'max:2048'],
            'method' => ['required', Rule::in(['POST', 'PUT', 'PATCH'])],
            'files' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('uploads.direct.max_files')],
            'files.*.name' => ['required', 'string', 'max:500'],
            'files.*.type' => ['nullable', 'string', 'max:100', 'regex:#^[\w.+-]+/[\w.+-]+$#'],
            'files.*.size' => ['required', 'integer', 'min:1'],
        ]);

        $form = $this->formAt($router, $validated['for'], $validated['method']);
        $limit = $form === null || ! $this->isTheirs($request, $form) ? 0 : $this->mostBytes($form);
        $largest = 0;

        foreach ($validated['files'] as $file) {
            $largest = max($largest, (int) $file['size']);
        }

        if ($largest > $limit || ! $uploads->isReady()) {
            return response()->json(['direct' => false]);
        }

        $session = ReceiveDirectUploads::sessionOf($request);

        return response()->json([
            'direct' => true,
            'uploads' => array_map(
                fn (array $file) => $uploads->accept((string) $file['name'], (string) ($file['type'] ?? 'application/octet-stream'), (int) $file['size'], $session),
                $validated['files'],
            ),
        ]);
    }

    /** The route a form goes to, if there is one at that address. */
    protected function formAt(Router $router, string $url, string $method): ?Route
    {
        try {
            return $router->getRoutes()->match(Request::create('/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/'), $method));
        } catch (HttpExceptionInterface) {
            return null;
        }
    }

    /** Whether the form is in a panel this person is signed in to. */
    protected function isTheirs(Request $request, Route $form): bool
    {
        $name = (string) $form->getName();

        if (str_starts_with($name, 'supplier.')) {
            return $request->user('supplier') !== null;
        }

        $user = $request->user('web');

        return $user instanceof User && (! str_starts_with($name, 'admin.') || SignInPortal::for($user) === SignInPortal::Admin);
    }

    /** The most bytes the form takes in one file; none when its files come another way. */
    protected function mostBytes(Route $form): int
    {
        foreach ($form->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'direct-uploads:')) {
                return (int) substr($middleware, strlen('direct-uploads:')) * 1024 * 1024;
            }
        }

        return 0;
    }
}
