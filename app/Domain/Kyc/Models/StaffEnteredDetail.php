<?php

namespace App\Domain\Kyc\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An identity or business number staff typed in by hand (D134), for a partner
 * or a vendor whose KYC never asked for it or is closed. Encrypted at rest,
 * shown masked, revealed only through the recorded route. One that corrects a
 * number the KYC holds (D164) keeps that number in `corrects`.
 *
 * @property int|null $business_account_id
 * @property int|null $supplier_id
 * @property string $field
 * @property string|null $document
 * @property string $value
 * @property string|null $corrects
 * @property int|null $entered_by
 */
class StaffEnteredDetail extends Model
{
    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['value', 'corrects'];

    protected function casts(): array
    {
        return [
            'value' => 'encrypted',
            'corrects' => 'encrypted',
        ];
    }

    /** The value with all but its last four characters hidden (§36 masking). */
    public function masked(): string
    {
        return self::mask((string) $this->value);
    }

    public static function mask(string $value): string
    {
        $length = mb_strlen($value);

        if ($length <= 4) {
            return str_repeat('•', $length);
        }

        return str_repeat('•', $length - 4).mb_substr($value, -4);
    }
}
