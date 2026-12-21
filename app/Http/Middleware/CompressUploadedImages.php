<?php

namespace App\Http\Middleware;

use App\Support\Media\ImageCompressor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every photo uploaded anywhere in Banij is under 2 MB before a controller
 * sees it (D66).
 *
 * Global, not per-route: a product photo, a logo, a profile picture, a ticket
 * attachment, a KYC scan, case evidence and anything added later all arrive
 * here, and a list of routes to remember is one somebody would forget. The
 * file is swapped before validation, so every surface's own type and size
 * rules judge the compressed file — the same bytes that are then stored.
 */
class CompressUploadedImages
{
    /**
     * Forms whose pictures are kept exactly as they were sent (D92, amends D66):
     * Partners print and post the posters of the Content Library, so they get the
     * original. By address, because this runs before the route is known.
     */
    public const KEPT_AS_SENT = ['admin/content-library/uploads'];

    public function __construct(
        protected ImageCompressor $compressor,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $files = $request->files->all();

        // A live KYC selfie is kept exactly as the camera took it: it is
        // evidence, and its recorded frame size describes those very pixels.
        if ($files === [] || $request->boolean('captured_live') || $request->is(...self::KEPT_AS_SENT)) {
            return $next($request);
        }

        $changed = false;
        $temporary = [];
        $compressed = $this->walk($files, $changed, $temporary);

        if ($changed) {
            $request->files->replace($compressed);

            // The request keeps its own converted copy of the files once
            // anything has asked for one; forget it so the swap is what is read.
            // @phpstan-ignore assign.propertyType (null is how the request knows to convert again)
            (fn () => $this->convertedFiles = null)->call($request);
        }

        try {
            return $next($request);
        } finally {
            foreach ($temporary as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @param  list<string>  $temporary
     * @return array<array-key, mixed>
     */
    protected function walk(array $files, bool &$changed, array &$temporary): array
    {
        foreach ($files as $key => $file) {
            if (is_array($file)) {
                $files[$key] = $this->walk($file, $changed, $temporary);
            } elseif ($file instanceof SymfonyUploadedFile && ($replacement = $this->compressed($file, $temporary)) !== null) {
                $files[$key] = $replacement;
                $changed = true;
            }
        }

        return $files;
    }

    /**
     * @param  list<string>  $temporary
     */
    protected function compressed(SymfonyUploadedFile $file, array &$temporary): ?UploadedFile
    {
        if (! $file->isValid()) {
            return null;
        }

        $mime = (string) $file->getMimeType();

        if (! $this->compressor->needsCompression((int) $file->getSize(), $mime)) {
            return null;
        }

        // Opened straight from the upload, never also read into memory first.
        $bytes = $this->compressor->compressFile($file->getPathname(), $mime);

        if ($bytes === null) {
            return null;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'banij-img-');
        file_put_contents($path, $bytes);
        $temporary[] = $path;

        return new UploadedFile($path, $file->getClientOriginalName(), $mime, UPLOAD_ERR_OK, true);
    }
}
