<?php

namespace App\Domain\Storage\Exceptions;

use RuntimeException;

/**
 * A form named a file in Cloudflare R2 that Banij will not take from it: it
 * never arrived whole, it has waited too long, or it is somebody else's (D71).
 */
class DirectUploadRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('uploads.not_received'));
    }
}
