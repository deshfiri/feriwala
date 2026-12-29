<?php

namespace App\Concerns;

use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use App\Support\StateMachine\TransitionableState;

/**
 * The one way out of an end state: a closed partner or vendor account opened
 * again by authorised staff (D148).
 *
 * For a model with {@see HasStateMachine}, and kept apart from its
 * `transitionTo()` on purpose. Closed still
 * lists nowhere to go, so nothing that moves an account by itself (a late
 * payment, a top-up, a deadline sweep) can bring a closed one back.
 */
trait ReopensWhenClosed
{
    /**
     * Back to a state it could have been closed from. Does not persist, like
     * `transitionTo()`.
     *
     * @throws IllegalStateTransition
     */
    public function reopenTo(TransitionableState $to): static
    {
        $closed = $this->currentState();

        if (! $closed->isTerminal() || ! in_array($closed, $to->transitionsTo(), true)) {
            throw IllegalStateTransition::between(static::class, $closed, $to);
        }

        $this->setAttribute($this->stateAttribute(), $to);

        return $this;
    }
}
