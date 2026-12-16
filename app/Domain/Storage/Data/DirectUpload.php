<?php

namespace App\Domain\Storage\Data;

use App\Domain\Storage\ManagedStorage;
use Illuminate\Http\UploadedFile;

/**
 * A file the browser put in Cloudflare R2 itself, read back so it can be judged
 * like any other upload: by its own bytes, its real size and its type (D73).
 *
 * To a controller it is an uploaded file and nothing else. What keeps files
 * ({@see ManagedStorage::keep()}) knows the bytes are in the bucket already, and
 * moves them there instead of sending them again.
 */
class DirectUpload extends UploadedFile
{
    public function __construct(
        string $temporaryPath,
        string $name,
        string $claimedType,
        /** Where it waits in the bucket. */
        public readonly string $key,
        /** Which version of it was read: only that one is ever kept. */
        public readonly string $version,
    ) {
        parent::__construct($temporaryPath, $name, $claimedType, UPLOAD_ERR_OK, true);
    }
}
