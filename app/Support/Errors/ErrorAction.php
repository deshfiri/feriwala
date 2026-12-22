<?php

namespace App\Support\Errors;

/**
 * The one button an error pop-up offers besides closing it: where to go to
 * put things right. Named so the screen can show the right icon; the link is
 * worked out on the server, for the person who hit the error.
 */
final class ErrorAction
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly ?string $href = null,
        /** `post` for a button that changes something, such as ending a visit. */
        public readonly string $method = 'get',
    ) {}

    /**
     * @return array{key: string, label: string, href: string|null, method: string}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'href' => $this->href, 'method' => $this->method];
    }
}
