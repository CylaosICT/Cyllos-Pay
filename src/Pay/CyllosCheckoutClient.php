<?php

namespace App\Pay;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The only way this site acts on Cyllos (site A). It holds no Stripe key and
 * no Cyclos access: every call is authenticated by an HMAC-SHA256 of
 * "{timestamp}.{raw body}" with the secret shared with Cyllos
 * (PAY_INTERNAL_SECRET), and Cyllos re-validates everything.
 */
class CyllosCheckoutClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl,
        private readonly string $secret,
    ) {
    }

    /**
     * "Confirm your account" step: does this e-mail match a Cyclos account that
     * can be credited, and of which kind?
     *
     * @return 'professional'|'individual'
     *
     * @throws CheckoutRefused     business refusal (unknown account...)
     * @throws CheckoutUnavailable technical failure
     */
    public function checkAccount(string $clientSlug, string $email, string $payerIp): string
    {
        $data = $this->call('/internal/account-check', ['clientSlug' => $clientSlug, 'email' => $email, 'clientIp' => $payerIp]);

        return ($data['accountType'] ?? null) === 'professional' ? 'professional' : 'individual';
    }

    /**
     * A member arrives from Cyclos with a signed link: Cyllos verifies it (signature, validity,
     * single use) and answers who the member is and the id of the entry authorizing the payments.
     *
     * @throws CheckoutRefused     the link is not acceptable (reason "launch_invalid") or the account cannot be credited
     * @throws CheckoutUnavailable technical failure
     */
    public function redeemLaunch(string $clientSlug, string $token, string $payerIp): LaunchEntry
    {
        $data = $this->call('/internal/launch-redeem', ['clientSlug' => $clientSlug, 'token' => $token, 'clientIp' => $payerIp]);

        if (!\is_string($data['launchId'] ?? null) || !\is_string($data['email'] ?? null)) {
            throw new CheckoutUnavailable('Cyllos answered the launch without usable data.');
        }

        return new LaunchEntry($data['launchId'], $data['email'], \is_string($data['name'] ?? null) ? $data['name'] : null, ($data['accountType'] ?? null) === 'professional' ? 'professional' : 'individual');
    }

    /**
     * Starts the hosted checkout (Stripe or HelloAsso) for a top-up.
     *
     * @return string the URL to redirect the payer to
     *
     * @throws CheckoutRefused     business refusal (bad amount, unknown account...)
     * @throws CheckoutUnavailable technical failure
     */
    public function start(string $clientSlug, string $email, int $amountCents, string $payerIp, ?string $launchId = null): string
    {
        $payload = ['clientSlug' => $clientSlug, 'email' => $email, 'amountCents' => $amountCents, 'clientIp' => $payerIp];
        if ($launchId !== null) {
            $payload['launchId'] = $launchId;
        }
        $data = $this->call('/internal/checkout', $payload);

        $url = $data['redirectUrl'] ?? null;
        if (!\is_string($url) || !str_starts_with($url, 'https://')) {
            throw new CheckoutUnavailable('Cyllos answered without a usable redirect URL.');
        }

        return $url;
    }

    /**
     * HelloAsso Checkout only: the payer is back, ask Cyllos to read the order back from
     * HelloAsso and settle it if it was paid (so the follow-up page need not wait for HelloAsso's
     * notification). Best effort: any failure is ignored, the page simply asks again.
     */
    public function verify(string $clientSlug, string $reference, string $payerIp): void
    {
        try {
            $this->call('/internal/checkout-verify', ['clientSlug' => $clientSlug, 'reference' => $reference, 'clientIp' => $payerIp]);
        } catch (CheckoutRefused|CheckoutUnavailable) {
            // Nothing to tell the payer: the status shown comes from the database anyway.
        }
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the decoded body of a successful (HTTP 200) answer
     */
    private function call(string $path, array $payload): array
    {
        if ($this->secret === '') {
            throw new CheckoutUnavailable('PAY_INTERNAL_SECRET is not configured.');
        }

        $body = json_encode($payload, \JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        try {
            $response = $this->httpClient->request('POST', rtrim($this->baseUrl, '/') . $path, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Cyllos-Timestamp' => $timestamp,
                    'X-Cyllos-Signature' => hash_hmac('sha256', $timestamp . '.' . $body, $this->secret),
                ],
                'body' => $body,
                'timeout' => 20,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new CheckoutUnavailable('Cyllos unreachable: ' . $e->getMessage(), 0, $e);
        }

        if ($status === 200) {
            return $data;
        }

        $error = \is_string($data['error'] ?? null) ? $data['error'] : '';
        if ($status === 422) {
            throw new CheckoutRefused($error);
        }
        if ($status === 429) {
            throw new CheckoutRefused('rate_limited');
        }

        throw new CheckoutUnavailable(\sprintf('Unexpected Cyllos answer (HTTP %d, %s).', $status, $error));
    }
}
