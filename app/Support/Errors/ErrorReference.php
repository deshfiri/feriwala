<?php

namespace App\Support\Errors;

use Illuminate\Support\Str;
use WeakMap;

/**
 * The reference a technical error is quoted by: shown in the pop-up, written
 * to the log and the error report, so support can find exactly what happened
 * from what the person reads out. One per request — kept against the request
 * itself, so a long-lived process never hands two requests the same one.
 */
final class ErrorReference
{
    /** @var WeakMap<object, string> */
    private WeakMap $values;

    public function __construct()
    {
        $this->values = new WeakMap;
    }

    public function get(): string
    {
        return $this->values[$this->current()] ??= 'ERR-'.Str::upper(Str::random(4)).'-'.Str::upper(Str::random(4));
    }

    public function issued(): ?string
    {
        return $this->values[$this->current()] ?? null;
    }

    private function current(): object
    {
        return app()->bound('request') ? app('request') : $this;
    }
}
