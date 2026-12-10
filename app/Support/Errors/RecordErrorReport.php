<?php

namespace App\Support\Errors;

use App\Domain\Audit\Models\ErrorReport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes a technical error down under its reference. Never throws: when the
 * database is the thing that failed, the log line (which carries the same
 * reference) is the record.
 */
class RecordErrorReport
{
    public function __construct(protected ErrorReference $reference) {}

    public function handle(Throwable $e, int $status, ?Request $request): void
    {
        try {
            $user = $request?->user();

            $write = fn () => ErrorReport::query()->create([
                'reference' => $this->reference->get(),
                'status' => $status,
                'exception' => Str::limit($e::class, 250, ''),
                'message' => Str::limit($e->getMessage(), 2000),
                'location' => Str::limit(str_replace(base_path().'/', '', $e->getFile()).':'.$e->getLine(), 250, ''),
                'trace' => Str::limit(str_replace(base_path().'/', '', $e->getTraceAsString()), 8000),
                'method' => $request?->method(),
                'url' => $request === null ? null : Str::limit($request->fullUrl(), 1990, ''),
                'route' => $request?->route()?->getName(),
                'user_id' => $user instanceof User ? $user->id : null,
                'ip' => $request?->ip(),
                'user_agent' => $request === null ? null : Str::limit((string) $request->userAgent(), 250, ''),
                'created_at' => now(),
            ]);

            // Inside an open transaction the row gets its own savepoint, so a
            // failed write cannot leave the surrounding work unusable.
            DB::transactionLevel() > 0 ? DB::transaction($write) : $write();
        } catch (Throwable) {
            // The log has it; a failing database must not turn one error into two.
        }
    }
}
