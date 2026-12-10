<?php

namespace Database\Seeders;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Kyc\Actions\ManageKycBatches;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Actions\SaveKycBatchStructure;
use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Models\KycBatch;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The KYC a new Supplier is asked for, ready on every installation:
 *
 *   Supplier KYC (batch, Suppliers)
 *   ├─ Identity Verification (any one, required)
 *   │   ├─ National ID          → front, back
 *   │   ├─ Passport             → bio page
 *   │   └─ Driving Licence      → front, back
 *   └─ Business Verification (optional until a document is made required)
 *       ├─ Trade Licence        → number, licence copy     (optional)
 *       ├─ TIN                  → number, certificate      (optional)
 *       └─ BIN                  → number, certificate      (optional)
 *
 * Each business document can be set to required, optional or off from
 * Admin → KYC batches; nothing here decides that for staff after the first run.
 *
 * Safe in production, and run on every deploy through {@see SafeSeeder}:
 *
 * - **Never duplicated, never overwritten.** If the batch exists (by key, or a
 *   batch staff made with the same name), nothing about it is touched, so
 *   whatever staff changed survives every later run.
 * - **Never takes over.** It becomes the Supplier default only when no other
 *   batch already serves Suppliers by default. Otherwise it is created switched
 *   on but not the default, for staff to choose.
 * - **Never fails a deploy.** With no Super Admin yet to build it on behalf of,
 *   it says so and does nothing; the next run builds it.
 *
 * `php artisan db:seed --class=SupplierKycBatchSeeder`
 */
class SupplierKycBatchSeeder extends Seeder
{
    public const KEY = 'supplier_kyc';

    public const NAME = 'Supplier KYC';

    public function run(
        SaveKycBatchStructure $structure,
        PublishKycBatchVersion $publisher,
        ManageKycBatches $batches,
        AssignKycBatch $assign,
    ): void {
        if (KycBatch::query()->where('key', self::KEY)->orWhere('name', self::NAME)->exists()) {
            $this->command->info('Supplier KYC batch already exists — left as it is.');

            return;
        }

        $actor = User::role(PlatformRole::SuperAdmin->value)->orderBy('id')->first();

        if ($actor === null) {
            $this->command->warn('Supplier KYC batch not created yet: there is no Super Admin to create it on behalf of.');

            return;
        }

        $batch = KycBatch::create([
            'key' => self::KEY,
            'audience' => KycAudience::Supplier->value,
            'name' => self::NAME,
            'name_bn' => 'সাপ্লায়ার কেওয়াইসি',
            'description' => 'Who the Supplier is, and the papers of their business.',
            'description_bn' => 'সাপ্লায়ার কে, এবং তাদের ব্যবসার কাগজপত্র।',
            'selfie_mode' => 'disabled',
            'is_active' => false,
            'is_default' => false,
            'sort_order' => (int) KycBatch::query()->max('sort_order') + 1,
        ]);

        $structure->handle($batch, $this->groups(), $actor);

        // Published as version 1 and switched on in one step.
        $batch = $batches->activate($batch->refresh(), $actor);

        $takesDefault = $assign->defaultFor(KycAudience::Supplier) === null;

        if ($takesDefault) {
            $batches->setDefault($batch, true, $actor);
        }

        $this->command->info($takesDefault
            ? 'Supplier KYC batch created, published and made the Supplier default.'
            : 'Supplier KYC batch created and published; another batch stays the Supplier default.');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function groups(): array
    {
        return [
            [
                'name' => 'Identity Verification',
                'name_bn' => 'পরিচয় যাচাই',
                'description' => 'One document that proves who the Supplier is.',
                'description_bn' => 'সাপ্লায়ার কে তা প্রমাণ করে এমন একটি নথি।',
                'selector_label' => 'Select identification document',
                'selector_label_bn' => 'পরিচয়ের নথি বাছাই করুন',
                'rule' => 'any',
                'required' => true,
                'requirements' => [
                    [
                        'name' => 'National ID',
                        'name_bn' => 'জাতীয় পরিচয়পত্র',
                        'instructions' => 'Both sides, in colour, with all four corners visible.',
                        'instructions_bn' => 'দুই পাশ, রঙিন, চার কোণ দেখা যায় এমন।',
                        'required' => true,
                        'slots' => [
                            $this->image('Front image', 'সামনের ছবি'),
                            $this->image('Back image', 'পেছনের ছবি'),
                        ],
                    ],
                    [
                        'name' => 'Passport',
                        'name_bn' => 'পাসপোর্ট',
                        'instructions' => 'The page with the photo and personal details.',
                        'instructions_bn' => 'ছবি ও ব্যক্তিগত তথ্যসহ পাতা।',
                        'required' => true,
                        'slots' => [$this->file('Bio page image/PDF', 'বায়ো পাতার ছবি/পিডিএফ', true)],
                    ],
                    [
                        'name' => 'Driving Licence',
                        'name_bn' => 'ড্রাইভিং লাইসেন্স',
                        'instructions' => 'Both sides of a licence that has not expired.',
                        'instructions_bn' => 'মেয়াদ আছে এমন লাইসেন্সের দুই পাশ।',
                        'required' => true,
                        'slots' => [
                            $this->image('Front image', 'সামনের ছবি'),
                            $this->image('Back image', 'পেছনের ছবি'),
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Business Verification',
                'name_bn' => 'ব্যবসা যাচাই',
                'description' => 'Papers that show the business is registered.',
                'description_bn' => 'ব্যবসাটি নিবন্ধিত তা দেখায় এমন কাগজপত্র।',
                'rule' => 'all',
                'required' => true,
                'requirements' => [
                    $this->businessDocument('Trade Licence', 'ট্রেড লাইসেন্স', 'Trade licence number', 'ট্রেড লাইসেন্স নম্বর', 'Licence copy', 'লাইসেন্সের কপি'),
                    $this->businessDocument('TIN', 'টিআইএন', 'TIN', 'টিআইএন', 'TIN certificate', 'টিআইএন সনদ'),
                    $this->businessDocument('BIN', 'বিআইএন', 'BIN', 'বিআইএন', 'BIN certificate', 'বিআইএন সনদ'),
                ],
            ],
        ];
    }

    /**
     * A business document: its number, typed, and a copy of the paper. Optional
     * until staff make it required.
     *
     * @return array<string, mixed>
     */
    private function businessDocument(string $name, string $nameBn, string $valueLabel, string $valueLabelBn, string $copy, string $copyBn): array
    {
        return [
            'name' => $name,
            'name_bn' => $nameBn,
            'required' => false,
            'enabled' => true,
            'slots' => [
                [
                    'label' => $valueLabel, 'label_bn' => $valueLabelBn, 'evidence' => 'value',
                    'value_label' => $valueLabel, 'value_label_bn' => $valueLabelBn,
                    'required' => true, 'sensitive' => false,
                ],
                $this->file($copy, $copyBn, false),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function image(string $label, string $labelBn): array
    {
        return [
            'label' => $label, 'label_bn' => $labelBn, 'evidence' => 'image',
            'required' => true, 'mimes' => ['image/jpeg', 'image/png'], 'max_kb' => 5120,
        ];
    }

    /**
     * An image or a PDF.
     *
     * @return array<string, mixed>
     */
    private function file(string $label, string $labelBn, bool $required): array
    {
        return [
            'label' => $label, 'label_bn' => $labelBn, 'evidence' => 'file',
            'required' => $required, 'mimes' => ['image/jpeg', 'image/png', 'application/pdf'], 'max_kb' => 5120,
        ];
    }
}
