<?php

namespace App\Pay;

use Doctrine\DBAL\Connection;

/** Reads Cyllos' pay_order_view: reference, amount and statuses only (no e-mail). */
final readonly class DbalOrderStatusReader implements OrderStatusReader
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(string $clientSlug, string $reference): ?PayOrder
    {
        $row = $this->connection->fetchAssociative(
            'SELECT reference, amount_cents, credit_amount_cents, status, credit_status, return_url FROM pay_order_view WHERE client_slug = :slug AND reference = :reference',
            ['slug' => $clientSlug, 'reference' => $reference],
        );

        if ($row === false) {
            return null;
        }

        return new PayOrder(
            (string) $row['reference'],
            (int) $row['amount_cents'],
            (string) $row['status'],
            $row['credit_status'] === null ? null : (string) $row['credit_status'],
            isset($row['credit_amount_cents']) ? (int) $row['credit_amount_cents'] : null,
            self::httpsUrl($row['return_url'] ?? null),
        );
    }

    /** Only an https address can become a redirection target, whatever the database holds. */
    private static function httpsUrl(mixed $url): ?string
    {
        return \is_string($url) && str_starts_with($url, 'https://') && filter_var($url, \FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
