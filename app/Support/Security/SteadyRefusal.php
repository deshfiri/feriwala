<?php

namespace App\Support\Security;

use Closure;
use Illuminate\Support\Timebox;

/**
 * Checks a sign-in so that every refusal takes the same time
 * (`auth.timebox_duration`).
 *
 * An address with an account costs a slow password check and one without costs
 * nothing, so the wait alone would tell them apart. Getting in does not wait.
 */
class SteadyRefusal
{
    public function __construct(
        protected Timebox $timebox,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $check  throws to refuse
     * @return T
     */
    public function run(Closure $check): mixed
    {
        return $this->timebox->call(function (Timebox $timebox) use ($check) {
            $result = $check();

            $timebox->returnEarly();

            return $result;
        }, config()->integer('auth.timebox_duration'));
    }
}
