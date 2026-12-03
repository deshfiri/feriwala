<?php

namespace App\Http\Requests\Mobile\Websites;

use App\Domain\Website\SocialLinks;
use Illuminate\Foundation\Http\FormRequest;

class UpdateWebsiteSocialRequest extends FormRequest
{
    /**
     * `social_links`: one https address per network (see `social_networks` on the
     * settings endpoint); WhatsApp also takes a Bangladeshi mobile number.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return SocialLinks::rules();
    }
}
