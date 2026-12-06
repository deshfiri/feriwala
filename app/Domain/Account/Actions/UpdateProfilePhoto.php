<?php

namespace App\Domain\Account\Actions;

use App\Domain\Storage\Actions\DeleteManagedFile;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;

/**
 * A person setting or removing their own profile photo.
 *
 * The photo is a managed file: its type read from its own bytes (JPG, PNG or
 * WebP only), its size held to the limit, stored where every managed file goes
 * (R2 when it is on), and attached to the person so it goes with them. The
 * previous photo is removed once the new one is in place, after the change has
 * committed, so a failed upload never leaves someone without one.
 */
class UpdateProfilePhoto
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** @var array<string, string> */
    public const MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        protected StoreManagedFile $files,
        protected DeleteManagedFile $delete,
        protected DatabaseManager $database,
    ) {}

    public function handle(User $user, UploadedFile $photo): void
    {
        $stored = $this->files->handle(
            $photo,
            'profile-photos',
            StorageVisibility::Public,
            array_keys(self::MIME_TYPES),
            self::MAX_BYTES,
            fileable: $user,
            createdBy: $user->id,
            extensionsByMime: self::MIME_TYPES,
        );

        $this->replace($user, $stored->id);
    }

    public function remove(User $user): void
    {
        $this->replace($user, null);
    }

    protected function replace(User $user, ?int $storedFileId): void
    {
        $previous = $this->database->transaction(function () use ($user, $storedFileId) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->avatar_stored_file_id;

            $locked->forceFill(['avatar_stored_file_id' => $storedFileId])->save();

            return $previous;
        });

        $user->forceFill(['avatar_stored_file_id' => $storedFileId]);

        if ($previous !== null && $previous !== $storedFileId) {
            $this->database->afterCommit(function () use ($previous) {
                $file = StoredFile::query()->find($previous);

                if ($file !== null) {
                    $this->delete->handle($file);
                }
            });
        }
    }
}
