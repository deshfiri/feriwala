<?php

namespace App\Integrations\Storage;

use Aws\Signature\S3SignatureV4;

/**
 * Signs an address that takes one file and no other (D71).
 *
 * The library leaves a file's type and length out of a signed address, because
 * it cannot know what will be sent there: whoever holds the address could then
 * send anything, of any size, under any type. Here the browser has said what it
 * will send, so both are part of the signature and R2 refuses anything else.
 */
class UploadSignature extends S3SignatureV4
{
    /** @return array<string, bool> */
    protected function getHeaderBlacklist()
    {
        return array_diff_key(parent::getHeaderBlacklist(), ['content-length' => true]);
    }

    /** @return array<string, bool> */
    protected function getPresignHeaderDenyList()
    {
        return array_diff_key(parent::getPresignHeaderDenyList(), ['content-type' => true]);
    }
}
