<?php

namespace App\Domain\Kyc;

/**
 * The three documents that prove who someone is, and what each asks for
 * (Project Owner, 2026-12-23; D106). The same for Partners and Vendors.
 *
 *   National ID       → front, back, National ID number, date of birth
 *   Passport          → bio page, passport number, date of birth, issue and expiry dates
 *   Driving Licence   → front, back, licence number, date of birth, issue and expiry dates
 *
 * Shaped as the KYC builder's options ({@see Actions\SaveKycBatchStructure}),
 * so a seeder and the command that brings a live set up to date build the same
 * thing. Numbers are sensitive (masked on screen); dates are picked from
 * Banij's calendar.
 */
final class IdentityDocuments
{
    public const NATIONAL_ID = 'National ID';

    public const PASSPORT = 'Passport';

    public const DRIVING_LICENCE = 'Driving Licence';

    /** Business documents: a licence's expiry date, the TIN's and BIN's numbers (Project Owner, 2026-12-23). */
    public const TRADE_LICENCE = 'Trade Licence';

    public const TIN = 'TIN';

    public const BIN = 'BIN';

    /**
     * Items Banij once named otherwise, by document, and their names now:
     * "National ID", never "NID"; a number called by what it is (Project
     * Owner, 2026-12-23).
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    public const RENAMED = [
        self::NATIONAL_ID => ['NID number' => ['National ID number', 'জাতীয় পরিচয়পত্র নম্বর']],
        self::TIN => ['TIN' => ['TIN number', 'টিআইএন নম্বর']],
        self::BIN => ['BIN' => ['BIN number', 'বিআইএন নম্বর']],
    ];

    /**
     * Every identity document, as builder options.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function options(): array
    {
        return [
            [
                'name' => self::NATIONAL_ID,
                'name_bn' => 'জাতীয় পরিচয়পত্র',
                'required' => true,
                'slots' => self::slots(self::NATIONAL_ID),
            ],
            [
                'name' => self::PASSPORT,
                'name_bn' => 'পাসপোর্ট',
                'required' => true,
                'slots' => self::slots(self::PASSPORT),
            ],
            [
                'name' => self::DRIVING_LICENCE,
                'name_bn' => 'ড্রাইভিং লাইসেন্স',
                'required' => true,
                'slots' => self::slots(self::DRIVING_LICENCE),
            ],
        ];
    }

    /**
     * What one document asks for, in order.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function slots(string $document): array
    {
        return match ($document) {
            self::NATIONAL_ID => [
                self::image('Front image', 'সামনের ছবি'),
                self::image('Back image', 'পেছনের ছবি'),
                self::number('National ID number', 'জাতীয় পরিচয়পত্র নম্বর'),
                self::date('Date of birth', 'জন্ম তারিখ'),
            ],
            self::PASSPORT => [
                [
                    'label' => 'Bio page image/PDF', 'label_bn' => 'বায়ো পাতার ছবি/পিডিএফ', 'evidence' => 'file',
                    'required' => true, 'mimes' => ['image/jpeg', 'image/png', 'application/pdf'], 'max_kb' => 5120,
                ],
                self::number('Passport number', 'পাসপোর্ট নম্বর'),
                self::date('Date of birth', 'জন্ম তারিখ'),
                self::date('Issue date', 'ইস্যুর তারিখ'),
                self::date('Expiry date', 'মেয়াদ শেষের তারিখ'),
            ],
            self::DRIVING_LICENCE => [
                self::image('Front image', 'সামনের ছবি'),
                self::image('Back image', 'পেছনের ছবি'),
                self::number('Licence number', 'লাইসেন্স নম্বর'),
                self::date('Date of birth', 'জন্ম তারিখ'),
                self::date('Issue date', 'ইস্যুর তারিখ'),
                self::date('Expiry date', 'মেয়াদ শেষের তারিখ'),
            ],
            // A business document keeps the copy staff asked for; these are
            // the details it is asked for beside it.
            self::TRADE_LICENCE => [
                self::number('Trade licence number', 'ট্রেড লাইসেন্স নম্বর', sensitive: false),
                self::date('Expiry date', 'মেয়াদ শেষের তারিখ'),
            ],
            self::TIN => [self::number('TIN number', 'টিআইএন নম্বর', sensitive: false)],
            self::BIN => [self::number('BIN number', 'বিআইএন নম্বর', sensitive: false)],
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function image(string $label, string $labelBn): array
    {
        return [
            'label' => $label, 'label_bn' => $labelBn, 'evidence' => 'image',
            'required' => true, 'mimes' => ['image/jpeg', 'image/png'], 'max_kb' => 5120,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function number(string $label, string $labelBn, bool $sensitive = true): array
    {
        return [
            'label' => $label, 'label_bn' => $labelBn, 'evidence' => 'value',
            'required' => true, 'value_label' => $label, 'value_label_bn' => $labelBn,
            'format' => 'text', 'sensitive' => $sensitive,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function date(string $label, string $labelBn): array
    {
        return [
            'label' => $label, 'label_bn' => $labelBn, 'evidence' => 'value',
            'required' => true, 'value_label' => $label, 'value_label_bn' => $labelBn,
            'format' => 'date', 'sensitive' => false,
        ];
    }
}
