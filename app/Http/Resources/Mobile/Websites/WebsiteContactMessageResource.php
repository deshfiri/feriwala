<?php

namespace App\Http\Resources\Mobile\Websites;

use App\Domain\Website\Models\WebsiteContactMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message a customer left on the storefront's contact page.
 *
 * @property WebsiteContactMessage $resource
 */
class WebsiteContactMessageResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array{id: string, name: string, email: string, phone: string|null, subject: string, message: string, read: bool, emailed: bool, received_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** Public identifier (ULID). */
            'id' => $this->resource->public_id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            'phone' => $this->resource->phone,
            'subject' => $this->resource->subject,
            'message' => $this->resource->message,
            'read' => $this->resource->read_at !== null,
            /** Also emailed to the shop's contact address. */
            'emailed' => $this->resource->emailed_at !== null,
            'received_at' => $this->resource->created_at->toIso8601String(),
        ];
    }
}
