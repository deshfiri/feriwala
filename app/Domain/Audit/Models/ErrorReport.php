<?php

namespace App\Domain\Audit\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One technical error, under the reference its pop-up showed. Written by the
 * exception handler (bootstrap/app.php) and read on Admin → Error reports;
 * the full stack trace stays in the log, this keeps enough to find it.
 *
 * @property int $id
 * @property string $reference
 * @property int $status
 * @property string $exception
 * @property string|null $message
 * @property string|null $location
 * @property string|null $trace
 * @property string|null $method
 * @property string|null $url
 * @property string|null $route
 * @property int|null $user_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property CarbonImmutable $created_at
 * @property-read User|null $user
 */
class ErrorReport extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', CarbonImmutable::now()->subDays(90));
    }
}
