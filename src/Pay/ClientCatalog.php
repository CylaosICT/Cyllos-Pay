<?php

namespace App\Pay;

interface ClientCatalog
{
    /** An active client (Stripe or HelloAsso Checkout), or null (unknown or inactive). */
    public function findBySlug(string $slug): ?PayClient;
}
