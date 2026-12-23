<?php

namespace App\Console\Commands;

use App\Domain\Kyc\Actions\AlignIdentityDocuments;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Models\KycBatch;
use Illuminate\Console\Command;

/**
 * `php artisan kyc:identity-documents` — what the switched-on requirement
 * sets' identity documents lack of the number and dates Banij asks for
 * (Project Owner, 2026-12-23; D106), and `--apply` to add it and publish each
 * set as its next version. The same for Partners and Vendors.
 *
 * Applicants already part-way through keep the version they started on; the
 * next round opened uses the new one. A repeat changes nothing.
 */
class AlignIdentityDocumentsCommand extends Command
{
    protected $signature = 'kyc:identity-documents {--apply : Add what is missing and publish each set}';

    protected $description = 'Give the identity documents their number and date fields, in every switched-on requirement set';

    public function handle(AlignIdentityDocuments $align): int
    {
        $sets = KycBatch::query()->available()->orderBy('audience')->orderBy('name')->get();

        if ($sets->isEmpty()) {
            $this->components->info('No requirement set is switched on. Nothing to do.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($sets as $set) {
            $plan = $align->plan($set);
            $this->line($set->name.' ('.$set->audience->value.', version '.($set->published_version ?: '—').'):');

            if ($plan['group'] === null) {
                $this->line('  • No "any one" identity group: left as it is.');

                continue;
            }

            foreach ($plan['absent'] as $document) {
                $this->line('  • '.$document.' is not in this set: add it in Verification requirements if it should be.');
            }

            if ($plan['documents'] === []) {
                $this->line('  • Its identity documents already ask for everything.');
                $this->moveUnsent($align, $set);

                continue;
            }

            foreach ($plan['documents'] as $document) {
                $added = array_map(fn (array $slot) => (string) $slot['label'], $document['add']);
                $dated = array_map(fn ($slot) => $slot->label, $document['to_date']);
                $renamed = array_map(fn ($slot) => $slot->label, $document['rename']);
                $this->line('  • '.$document['name'].': '.implode('; ', array_filter([
                    $added === [] ? null : 'add '.implode(', ', $added),
                    $dated === [] ? null : 'ask as a date: '.implode(', ', $dated),
                    $renamed === [] ? null : 'rename: '.implode(', ', $renamed),
                ])));
            }

            if ($plan['waiting']) {
                $this->components->warn('It has other changes nobody has published yet: left as it is. Publish or undo those in Verification requirements first.');
                $failed = true;

                continue;
            }

            if (! $this->option('apply')) {
                $this->line('  Would be published as version '.($set->published_version + 1).'. Nothing was changed.');

                continue;
            }

            try {
                $version = $align->apply($set);
            } catch (InvalidKycBatch $invalid) {
                $this->components->error('Not changed: '.implode(' ', $invalid->problems));
                $failed = true;

                continue;
            }

            $this->components->info($set->name.' is published as version '.$version.'.');
            $this->moveUnsent($align, $set->refresh());
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Verifications still being filled in, on an older version, move onto the
     * newest and keep what was given; reported first, moved with --apply.
     */
    private function moveUnsent(AlignIdentityDocuments $align, KycBatch $set): void
    {
        $apply = (bool) $this->option('apply');
        $moved = $align->moveUnsentRounds($set, $apply);

        if ($moved['partners'] + $moved['vendors'] === 0) {
            return;
        }

        $this->line(sprintf(
            '  • %s %d verification(s) not yet sent onto version %d, keeping what was given.',
            $apply ? 'Moved' : 'Would move',
            $moved['partners'] + $moved['vendors'],
            $set->published_version,
        ));
    }
}
