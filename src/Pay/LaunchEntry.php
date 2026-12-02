<?php

namespace App\Pay;

/** What Cyllos answers when a member arrives from Cyclos with a signed link (nothing secret). */
final readonly class LaunchEntry
{
    /**
     * @param 'professional'|'individual' $accountType
     */
    public function __construct(
        public string $launchId,
        public string $email,
        public ?string $name,
        public string $accountType,
    ) {
    }
}
