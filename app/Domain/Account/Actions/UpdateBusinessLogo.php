<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Storage\Actions\DeleteManagedFile;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;

/**
 * Setting or removing a business's logo. Only someone who may change the
 * business itself (`account:update`, the owner's by default) does it, and only
 * for their own business. The logo is a managed file — JPG, PNG or WebP read
 * from its own bytes, held to the size limit, stored where every managed file
 * goes — and the previous one is removed once the change has committed.
 */
class UpdateBusinessLogo
{
    public function __construct(
        protected StoreManagedFile $files,
        protected DeleteManagedFile $delete,
        protected DatabaseManager $database,
    ) {}

    public function mayChange(User $user): bool
    {
        return $user->businessAccount !== null
            && ($user->accountRole()?->hasPermission(AccountPermission::UpdateAccount) ?? false);
    }

    public function handle(User $user, UploadedFile $logo): void
    {
        $account = $this->account($user);

        $stored = $this->files->handle(
            $logo,
            'business-logos',
            StorageVisibility::Public,
            array_keys(UpdateProfilePhoto::MIME_TYPES),
            UpdateProfilePhoto::MAX_BYTES,
            fileable: $account,
            createdBy: $user->id,
            extensionsByMime: UpdateProfilePhoto::MIME_TYPES,
        );

        $this->replace($account, $stored->id);
    }

    public function remove(User $user): void
    {
        $this->replace($this->account($user), null);
    }

    protected function account(User $user): BusinessAccount
    {
        if (! $this->mayChange($user)) {
            throw new AuthorizationException(__('common.settings.profile.logo_not_allowed'));
        }

        /** @var BusinessAccount */
        return $user->businessAccount;
    }

    protected function replace(BusinessAccount $account, ?int $storedFileId): void
    {
        $previous = $this->database->transaction(function () use ($account, $storedFileId) {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->logo_stored_file_id;

            $locked->forceFill(['logo_stored_file_id' => $storedFileId])->save();

            return $previous;
        });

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
