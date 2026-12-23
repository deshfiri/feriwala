<?php

namespace App\Console\Commands;

use App\Domain\Account\Actions\AdvanceOnboarding;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\OnboardingStep;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingState;
use Illuminate\Console\Command;

/**
 * `php artisan onboarding:reconcile` — every partner still being set up, the
 * step their records put them on, and whether their status is behind (D109).
 *
 * A dry run unless `--apply`. With it, each account's status is brought up to
 * its records by {@see AdvanceOnboarding}, the same action a partner's visit to
 * their status page runs: recorded status moves only, forward along the
 * funnel, never activating anybody. Nothing is deleted or reset: no package,
 * payment, identity document or completed step. Safe to run again: an account
 * already where its records say is left as it is.
 *
 * Activated, suspended and closed accounts are not touched.
 */
class ReconcileOnboardingCommand extends Command
{
    protected $signature = 'onboarding:reconcile
        {--apply : Bring each account\'s status up to its records (otherwise only report)}';

    protected $description = 'Line up partners still being set up with their records (dry run unless --apply)';

    public function handle(OnboardingState $state, AdvanceOnboarding $advance): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $moved = 0;
        $seen = 0;

        BusinessAccount::query()
            ->whereNotIn('status', $this->notOnboarding())
            ->with('owner')
            ->chunkById(200, function ($accounts) use ($state, $advance, $apply, &$rows, &$moved, &$seen): void {
                foreach ($accounts as $account) {
                    $seen++;
                    $facts = $state->facts($account);
                    $byRecords = $facts->currentStep();
                    $byStatus = OnboardingStep::forStatus($account->status);
                    $before = $account->status;

                    if ($apply) {
                        $advance->handle($account, 'Onboarding brought up to date with its records (D109).');
                        $account->refresh();
                    }

                    if ($byRecords === $byStatus && $account->status === $before) {
                        continue;
                    }

                    if ($account->status !== $before) {
                        $moved++;
                    }

                    $rows[] = [
                        $account->partner_number ?? '—',
                        $account->name,
                        $before->value,
                        $apply ? $account->status->value : '—',
                        $byStatus->value,
                        $byRecords->value,
                    ];
                }
            });

        $this->components->twoColumnDetail('Partners being set up', (string) $seen);

        if ($rows === []) {
            $this->components->info('Every partner being set up is already on the step their records show.');
        } else {
            $this->table(['Partner', 'Business', 'Status', 'Status now', 'Step by status', 'Step by records'], $rows);
        }

        if ($apply) {
            $this->components->info("{$moved} account(s) moved forward. Nothing was deleted, and nobody was activated.");
        } else {
            $this->components->info('Dry run: nothing was written. Run again with --apply to bring these statuses up to their records.');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    protected function notOnboarding(): array
    {
        return array_values(array_map(
            fn (AccountStatus $status) => $status->value,
            array_filter(AccountStatus::cases(), fn (AccountStatus $status) => ! $status->isOnboarding()),
        ));
    }
}
