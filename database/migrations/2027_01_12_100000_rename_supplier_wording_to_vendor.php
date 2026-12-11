<?php

use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Models\KycBatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Suppliers are called Vendors (D63). Wording that was stored as data, such as
 * the default Vendor KYC batch's name and its groups, KYC requirements and a
 * fulfilment status label, is renamed in place. Every active batch whose
 * wording changed is published again so applicants see the new words. Earlier
 * versions are immutable and keep what they said.
 *
 * Only wording changes. Keys, codes and audiences stay as they are.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const COLUMNS = [
        'kyc_batches' => ['name', 'name_bn', 'description', 'description_bn'],
        'kyc_batch_groups' => ['name', 'name_bn', 'description', 'description_bn', 'selector_label', 'selector_label_bn'],
        'kyc_document_types' => ['name', 'name_bn', 'instructions', 'instructions_bn', 'value_label'],
        'order_fulfillment_statuses' => ['label'],
    ];

    public function up(): void
    {
        $touchedBatches = [];

        foreach (self::COLUMNS as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                $changes = [];

                foreach ($columns as $column) {
                    $value = $row->{$column} ?? null;

                    if (is_string($value) && ($renamed = self::vendorWording($value)) !== $value) {
                        $changes[$column] = $renamed;
                    }
                }

                if ($changes === []) {
                    continue;
                }

                DB::table($table)->where('id', $row->id)->update($changes);

                if ($table === 'kyc_batches') {
                    $touchedBatches[] = $row->id;
                } elseif (isset($row->kyc_batch_id)) {
                    $touchedBatches[] = $row->kyc_batch_id;
                }
            }
        }

        $publisher = app(PublishKycBatchVersion::class);

        foreach (array_unique($touchedBatches) as $batchId) {
            $batch = KycBatch::query()->whereKey($batchId)->first();

            if ($batch === null || ! $batch->is_active || $batch->published_version < 1) {
                continue;
            }

            try {
                $publisher->handle($batch);
            } catch (InvalidKycBatch) {
                // A batch that cannot be published as it stands keeps its
                // current version; staff see why when they next open it.
            }
        }
    }

    public function down(): void
    {
        // Wording only; nothing to undo structurally.
    }

    private static function vendorWording(string $text): string
    {
        $text = (string) preg_replace(
            ['/(?<![\w.:\-\/])Suppliers\b/u', '/(?<![\w.:\-\/])Supplier\b/u', '/(?<![\w.:\-\/])suppliers\b/u', '/(?<![\w.:\-\/])supplier\b/u'],
            ['Vendors', 'Vendor', 'vendors', 'vendor'],
            $text,
        );

        return (string) preg_replace_callback(
            '/(?:\x{09B8}\x{09BE}\x{09AA}\x{09CD}\x{09B2}\x{09BE}(?:\x{09DF}|\x{09AF}\x{09BC})\x{09BE}\x{09B0}|সরবরাহকারী)(দের|ের|র|কে)?/u',
            fn (array $match): string => 'ভেন্ডর'.match ($match[1] ?? '') {
                'দের' => 'দের',
                'ের', 'র' => 'ের',
                'কে' => 'কে',
                default => '',
            },
            $text,
        );
    }
};
