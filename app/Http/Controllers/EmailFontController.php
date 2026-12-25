<?php

namespace App\Http\Controllers;

use App\Domain\Notification\MailFonts;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Li Ador Noirrit and Poppins for an email (`/email-fonts/...`).
 *
 * The same file the app loads from `public/fonts`, served here because an
 * email opens on another origin: its mail app loads a web font only with
 * `Access-Control-Allow-Origin`, and only as a font (`font/ttf`), which the
 * web server sends for neither. No session and no cookie: anyone may load it,
 * and it is cached for a month.
 */
class EmailFontController extends Controller
{
    public function __invoke(string $style): BinaryFileResponse
    {
        $file = MailFonts::fontFile($style);

        abort_if($file === null, 404);

        return response()->file($file, [
            'Content-Type' => 'font/ttf',
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=2592000',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Poppins for an email's English (`/email-fonts/poppins/{style}`), the same way. */
    public function poppins(string $style): BinaryFileResponse
    {
        $file = MailFonts::poppinsFile($style);

        abort_if($file === null, 404);

        return response()->file($file, [
            'Content-Type' => 'font/woff2',
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=2592000',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
