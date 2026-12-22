<?php

namespace App\Integrations\Storage;

use App\Domain\Storage\Data\R2ConnectionTestResult;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use DateTimeInterface;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Builds a Cloudflare R2 (S3-compatible) disk from admin-entered credentials
 * and proves, live, that it works (beta-critical batch, Commit 3).
 *
 * Never reads from `config/filesystems.php`'s static `s3` disk or from
 * `AWS_*` env vars for its primary path -- credentials come from {@see
 * \App\Domain\Storage\R2StorageSettings}, entered under Settings -> Storage
 * and encrypted at rest. Env vars stay an emergency fallback a deploy can
 * fall back to, never something this manager reads itself.
 *
 * Builds an ad-hoc disk with `Storage::build()` rather than registering a
 * disk in `config('filesystems.disks')`, so a credential rotation takes
 * effect on the next call rather than needing a config cache clear, and so
 * "test these not-yet-saved credentials" and "use what's actually stored"
 * are the exact same code path.
 */
class R2Manager
{
    /** How a file waiting to be checked is served: saved, never shown. */
    private const AS_DOWNLOAD = 'attachment';

    /**
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return array<string, mixed>
     */
    public function diskConfig(array $credentials): array
    {
        return [
            'driver' => 's3',
            'key' => $credentials['access_key_id'],
            'secret' => $credentials['secret_access_key'],
            'region' => $credentials['region'] !== '' ? $credentials['region'] : 'auto',
            'bucket' => $credentials['bucket'],
            'endpoint' => $credentials['endpoint'],
            // R2 only serves a bucket at a virtual-hosted-style URL under a
            // custom domain; against the account endpoint itself it is
            // path-style only.
            'use_path_style_endpoint' => true,
            'url' => $credentials['public_domain'],
            'visibility' => $credentials['default_visibility'],
            'throw' => true,
            'report' => false,
        ];
    }

    /**
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function disk(array $credentials): Filesystem
    {
        /** @var Filesystem */
        return Storage::build($this->diskConfig($credentials));
    }

    /**
     * A genuine round trip against R2 -- never a cached boolean.
     *
     * Listing the bucket's root fails on a bad key, a bad secret, or a
     * bucket that does not exist or is not reachable from this account, and
     * succeeds only once all three are right. That is both the "connection"
     * check and the "bucket" check the settings screen asks for, in one
     * request.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function testConnection(array $credentials): R2ConnectionTestResult
    {
        try {
            $this->disk($credentials)->directoryExists('');

            return R2ConnectionTestResult::success();
        } catch (Throwable $exception) {
            return R2ConnectionTestResult::failure($this->sanitize($exception->getMessage()));
        }
    }

    /**
     * The R2 client itself, for what the filesystem has no word for. It sends and
     * checks no checksum R2 has not been asked for: part of a file has none.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @param  array<string, mixed>  $options
     */
    protected function client(array $credentials, array $options = []): S3Client
    {
        /** @var AwsS3V3Adapter $disk */
        $disk = Storage::build([
            ...$this->diskConfig($credentials),
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            ...$options,
        ]);

        return $disk->getClient();
    }

    /**
     * An address that takes one file for a while: of this type, of this length
     * when one is given, and kept as a download, so that nothing waiting in the
     * bucket ever opens as a page ({@see UploadSignature}).
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return array{url: string, headers: array<string, string>} with the headers the file has to be sent with
     */
    public function uploadAddress(array $credentials, string $key, string $type, ?int $bytes, DateTimeInterface $until): array
    {
        $client = $this->client($credentials, [
            'signature_provider' => static fn (string $version, string $service, string $region) => new UploadSignature($service, $region),
        ]);

        $command = $client->getCommand('PutObject', array_filter([
            'Bucket' => $credentials['bucket'],
            'Key' => $key,
            'ContentType' => $type,
            'ContentLength' => $bytes,
            'ContentDisposition' => self::AS_DOWNLOAD,
        ], fn ($value) => $value !== null));

        return [
            'url' => (string) $client->createPresignedRequest($command, $until)->getUri(),
            'headers' => ['Content-Type' => $type, 'Content-Disposition' => self::AS_DOWNLOAD],
        ];
    }

    /**
     * Reads one object into a file here, and never more than a byte past the
     * length it should have, however large somebody made it, also when it unpacks
     * to more than was sent. Says which version of the object was read, and only
     * when what was read is that version, byte for byte: a file in the bucket may
     * say of itself that it is packed, and would otherwise be judged unpacked and
     * kept packed.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     *
     * @throws RuntimeException
     */
    public function readInto(array $credentials, string $key, string $path, int $bytes): string
    {
        // Tried again from the start here, not by the library, which would write
        // the second try behind what the first one left.
        $client = $this->client($credentials, ['retries' => 0]);

        for ($try = 1; ; $try++) {
            $into = new CappedStream(Utils::streamFor(Utils::tryFopen($path, 'w+')), $bytes + 1);

            try {
                $version = (string) $client->getObject([
                    'Bucket' => (string) $credentials['bucket'],
                    'Key' => $key,
                    'Range' => "bytes=0-{$bytes}",
                    'SaveAs' => $into,
                    '@http' => ['decode_content' => false],
                ])->get('ETag');

                break;
            } catch (S3Exception $failure) {
                $status = (int) $failure->getStatusCode();

                // Too large, or refused: it would be the same again.
                if ($try === 3 || $into->isFull() || ($status >= 400 && $status < 500)) {
                    throw $failure;
                }

                usleep(200_000);
            } finally {
                $into->close();
            }
        }

        // For a file sent in one piece R2's version is the MD5 of its bytes.
        if (trim(preg_replace('#^W/#', '', $version) ?? '', '"') !== md5_file($path)) {
            throw new RuntimeException('What was read from R2 is not what is kept there.');
        }

        return $version;
    }

    /**
     * Which version of an object is in the bucket, how long it is and what it is
     * said to be.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return array{version: string, bytes: int, type: string}
     */
    public function about(array $credentials, string $key): array
    {
        $file = $this->client($credentials)->headObject(['Bucket' => (string) $credentials['bucket'], 'Key' => $key]);

        return ['version' => (string) $file->get('ETag'), 'bytes' => (int) $file->get('ContentLength'), 'type' => (string) $file->get('ContentType')];
    }

    /**
     * One range of an object, passed on as it arrives and never held whole.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return array{from: int, to: int, total: int, type: string, send: callable(): void}
     */
    public function part(array $credentials, string $key, string $range): array
    {
        $answer = $this->client($credentials)->getObject([
            'Bucket' => (string) $credentials['bucket'],
            'Key' => $key,
            'Range' => $range,
            '@http' => ['stream' => true, 'decode_content' => false],
        ]);

        if (preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', (string) $answer->get('ContentRange'), $match) !== 1) {
            throw new RuntimeException('R2 did not say which part it sent.');
        }

        $body = $answer->get('Body');

        return [
            'from' => (int) $match[1],
            'to' => (int) $match[2],
            'total' => (int) $match[3],
            'type' => (string) $answer->get('ContentType'),
            'send' => static function () use ($body): void {
                while (! $body->eof() && connection_aborted() === 0) {
                    echo $body->read(64 * 1024);
                    flush();
                }

                $body->close();
            },
        ];
    }

    /**
     * Copies an object inside the bucket, only if it is still the version that
     * was read. Asked of R2 itself: the filesystem's own copy first reads the
     * object's access list, which R2 does not have.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return bool false when it has changed since
     */
    public function copyVersion(array $credentials, string $from, string $version, string $to, string $type): bool
    {
        try {
            $this->client($credentials)->copyObject([
                'Bucket' => (string) $credentials['bucket'],
                'Key' => $to,
                'CopySource' => $credentials['bucket'].'/'.S3Client::encodeKey($from),
                'CopySourceIfMatch' => $version,
                // The type its bytes are, and no longer a download.
                'MetadataDirective' => 'REPLACE',
                'ContentType' => $type,
            ]);

            return true;
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 412) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * An address that saves one object under a name of its own for a while,
     * whatever it is called in the bucket. R2 sends it, in whole or in part, and
     * never through the server.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function downloadAddress(array $credentials, string $key, string $disposition, DateTimeInterface $until): string
    {
        $client = $this->client($credentials);

        return (string) $client->createPresignedRequest($client->getCommand('GetObject', [
            'Bucket' => (string) $credentials['bucket'],
            'Key' => $key,
            'ResponseContentDisposition' => $disposition,
        ]), $until)->getUri();
    }

    /**
     * Begins a file that is sent in parts, for one too large to send again from
     * the start when a connection drops.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return string what R2 calls this sending
     */
    public function beginParts(array $credentials, string $key, string $type): string
    {
        return (string) $this->client($credentials)->createMultipartUpload([
            'Bucket' => (string) $credentials['bucket'],
            'Key' => $key,
            'ContentType' => $type,
            'ContentDisposition' => self::AS_DOWNLOAD,
        ])->get('UploadId');
    }

    /**
     * An address that takes one part, of this length and no other.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function partAddress(array $credentials, string $key, string $sending, int $number, int $bytes, DateTimeInterface $until): string
    {
        $client = $this->client($credentials, [
            'signature_provider' => static fn (string $version, string $service, string $region) => new UploadSignature($service, $region),
        ]);

        return (string) $client->createPresignedRequest($client->getCommand('UploadPart', [
            'Bucket' => (string) $credentials['bucket'],
            'Key' => $key,
            'UploadId' => $sending,
            'PartNumber' => $number,
            'ContentLength' => $bytes,
        ]), $until)->getUri();
    }

    /**
     * The parts R2 has, as R2 says it: the browser is never asked.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return array<int, array{version: string, bytes: int}> by part number
     */
    public function partsThere(array $credentials, string $key, string $sending): array
    {
        $parts = [];

        foreach ($this->client($credentials)->getPaginator('ListParts', ['Bucket' => (string) $credentials['bucket'], 'Key' => $key, 'UploadId' => $sending]) as $page) {
            foreach ((array) $page->get('Parts') as $part) {
                $parts[(int) $part['PartNumber']] = ['version' => (string) $part['ETag'], 'bytes' => (int) $part['Size']];
            }
        }

        ksort($parts);

        return $parts;
    }

    /**
     * Makes one object of the parts, and says which version of it that is.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @param  array<int, array{version: string, bytes: int}>  $parts
     */
    public function joinParts(array $credentials, string $key, string $sending, array $parts): string
    {
        $this->client($credentials)->completeMultipartUpload([
            'Bucket' => (string) $credentials['bucket'],
            'Key' => $key,
            'UploadId' => $sending,
            'MultipartUpload' => ['Parts' => array_map(
                fn (int $number, array $part) => ['PartNumber' => $number, 'ETag' => $part['version']],
                array_keys($parts),
                array_values($parts),
            )],
        ]);

        return $this->about($credentials, $key)['version'];
    }

    /**
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function dropParts(array $credentials, string $key, string $sending): void
    {
        $this->client($credentials)->abortMultipartUpload(['Bucket' => (string) $credentials['bucket'], 'Key' => $key, 'UploadId' => $sending]);
    }

    /**
     * Files whose sending in parts began before a moment and never ended: their
     * parts take room and show in no list of files.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return list<array{key: string, sending: string}>
     */
    public function partsLeft(array $credentials, string $folder, DateTimeInterface $before): array
    {
        $left = [];

        foreach ($this->client($credentials)->getPaginator('ListMultipartUploads', ['Bucket' => (string) $credentials['bucket'], 'Prefix' => $folder.'/']) as $page) {
            foreach ((array) $page->get('Uploads') as $upload) {
                if ($upload['Initiated']->getTimestamp() < $before->getTimestamp()) {
                    $left[] = ['key' => (string) $upload['Key'], 'sending' => (string) $upload['UploadId']];
                }
            }
        }

        return $left;
    }

    /**
     * Sends a file from this server, in parts when it is large, and makes sure
     * all of it arrived.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     *
     * @throws RuntimeException
     */
    public function sendFile(array $credentials, string $path, string $key): void
    {
        $file = Utils::tryFopen($path, 'r');

        try {
            $this->client($credentials)->upload((string) $credentials['bucket'], $key, $file);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }

        if ($this->about($credentials, $key)['bytes'] !== filesize($path)) {
            throw new RuntimeException('Not all of the file arrived in R2.');
        }
    }

    /**
     * Saves one object to a file here, whatever its size.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function fetchFile(array $credentials, string $key, string $path): void
    {
        $this->client($credentials)->getObject(['Bucket' => (string) $credentials['bucket'], 'Key' => $key, 'SaveAs' => $path]);
    }

    /**
     * The names of everything in a folder of the bucket.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     * @return list<string>
     */
    public function keysIn(array $credentials, string $folder): array
    {
        $keys = [];

        foreach ($this->client($credentials)->getPaginator('ListObjectsV2', ['Bucket' => (string) $credentials['bucket'], 'Prefix' => $folder]) as $page) {
            foreach ((array) $page->get('Contents') as $object) {
                $keys[] = (string) $object['Key'];
            }
        }

        return $keys;
    }

    /**
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function deleteKey(array $credentials, string $key): void
    {
        $this->client($credentials)->deleteObject(['Bucket' => (string) $credentials['bucket'], 'Key' => $key]);
    }

    /**
     * Whether these keys can do all that a backup needs: put a file in the
     * bucket, see it there and delete it again. {@see testConnection()} only
     * looks, which a read-only key passes.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function testWriting(array $credentials): R2ConnectionTestResult
    {
        $key = 'banij-connection-check-'.bin2hex(random_bytes(6)).'.txt';

        try {
            $this->client($credentials)->putObject(['Bucket' => (string) $credentials['bucket'], 'Key' => $key, 'Body' => 'Banij']);
            $seen = $this->keysIn($credentials, $key) === [$key];
            $this->deleteKey($credentials, $key);

            return $seen ? R2ConnectionTestResult::success() : R2ConnectionTestResult::failure('The test file was not found in the bucket.');
        } catch (Throwable $exception) {
            return R2ConnectionTestResult::failure($this->sanitize($exception->getMessage()));
        }
    }

    /**
     * The start of an object: enough to say what kind of file it is.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function firstBytes(array $credentials, string $key, int $bytes): string
    {
        return (string) $this->client($credentials)->getObject([
            'Bucket' => (string) $credentials['bucket'],
            'Key' => $key,
            'Range' => 'bytes=0-'.($bytes - 1),
            '@http' => ['decode_content' => false],
        ])->get('Body');
    }

    /**
     * The CORS rule that lets a site's pages send files to the bucket, and read
     * them back (a frame of a learning video is taken in the browser).
     *
     * @return array{AllowedOrigins: list<string>, AllowedMethods: list<string>, AllowedHeaders: list<string>, MaxAgeSeconds: int}
     */
    public static function uploadRule(string $origin): array
    {
        return [
            'AllowedOrigins' => [$origin],
            'AllowedMethods' => ['GET', 'HEAD', 'PUT'],
            'AllowedHeaders' => ['content-type', 'content-disposition'],
            'MaxAgeSeconds' => 3600,
        ];
    }

    /**
     * Adds {@see uploadRule()} to the bucket's policy, before whatever rules it
     * has. False when there was nothing to add, or the key may not read or change
     * the policy (an R2 key for objects only may not): nothing is changed then,
     * because a policy that cannot be read would be overwritten unseen.
     *
     * @param  array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}  $credentials
     */
    public function allowUploadsFrom(array $credentials, string $origin): bool
    {
        $client = $this->client($credentials);
        $bucket = ['Bucket' => (string) $credentials['bucket']];
        $ours = self::uploadRule($origin);

        try {
            $rules = array_values(array_filter((array) $client->getBucketCors($bucket)->get('CORSRules'), is_array(...)));
        } catch (S3Exception $exception) {
            if ($exception->getAwsErrorCode() !== 'NoSuchCORSConfiguration') {
                return false;
            }

            $rules = [];
        } catch (Throwable) {
            return false;
        }

        $covers = function (array $rule) use ($ours): bool {
            $has = fn (string $part): array => array_map(strtolower(...), array_filter((array) ($rule[$part] ?? []), is_string(...)));

            return array_diff(array_map(strtolower(...), $ours['AllowedOrigins']), $has('AllowedOrigins')) === []
                && array_diff(array_map(strtolower(...), $ours['AllowedMethods']), $has('AllowedMethods')) === []
                && array_diff($ours['AllowedHeaders'], $has('AllowedHeaders')) === [];
        };

        // In its place already: a second copy would change nothing.
        if ($rules !== [] && $covers($rules[0])) {
            return false;
        }

        // Before the others, because the first rule that fits is the one that
        // counts: a looser one for the same site would hide it.
        $others = array_values(array_filter($rules, fn (array $rule): bool => array_diff_key($rule, ['ID' => true]) != $ours));

        try {
            $client->putBucketCors([...$bucket, 'CORSConfiguration' => ['CORSRules' => [$ours, ...$others]]]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Strip anything resembling a signed-request credential out of a
     * provider's error message before it reaches a screen or an audit log --
     * an AWS-SDK exception can echo back the request it tried to sign.
     */
    protected function sanitize(string $message): string
    {
        $message = preg_replace('/AWS4-HMAC-SHA256.*/is', '[request details redacted]', $message) ?? $message;
        $message = preg_replace('/Authorization:.*/i', '[request details redacted]', $message) ?? $message;

        return mb_strimwidth($message, 0, 500, '...');
    }
}
