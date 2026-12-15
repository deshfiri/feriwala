<?php

namespace App\Domain\Storage\Exceptions;

use RuntimeException;

/**
 * There is nowhere to keep a file: Cloudflare R2 is switched off or not set up,
 * and on the live site a file is kept nowhere else (`uploads.r2_only`, D71).
 *
 * Shown to whoever sent the file; nothing was kept.
 */
class FileStorageNotReady extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('uploads.not_ready'));
    }
}
