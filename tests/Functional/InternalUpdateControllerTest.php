<?php

namespace App\Tests\Functional;

use App\Update\GithubTokenStore;
use App\Update\SelfUpdater;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class InternalUpdateControllerTest extends WebTestCase
{
    private const SECRET = 'test-internal-secret-0123456789abcdef0123456789abcdef';

    private KernelBrowser $browser;
    private SelfUpdater&MockObject $updater;
    private GithubTokenStore $tokens;

    protected function setUp(): void
    {
        $this->browser = static::createClient();
        $this->browser->disableReboot();
        $this->updater = $this->createMock(SelfUpdater::class);
        self::getContainer()->set(SelfUpdater::class, $this->updater);
        $this->tokens = self::getContainer()->get(GithubTokenStore::class);
        $this->tokens->clear();
    }

    private function call(string $path, ?string $signature = null, ?int $timestamp = null, string $body = '{}'): void
    {
        $timestamp ??= time();
        $this->browser->request('POST', $path, server: [
            'HTTP_X_CYLLOS_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_CYLLOS_SIGNATURE' => $signature ?? hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);
    }

    public function testStatusIsReturnedForASignedRequest(): void
    {
        $this->updater->expects(self::once())->method('status')->willReturn([
            'commit' => 'abc', 'branch' => 'main', 'remoteCommit' => 'def', 'remoteDate' => null,
            'behind' => 2, 'ahead' => 0, 'state' => 'never', 'running' => false, 'log' => '', 'error' => null, 'tokenConfigured' => false, 'tokenExpiresAt' => null,
        ]);

        $this->call('/internal/update/status');

        self::assertResponseIsSuccessful();
        self::assertSame(2, json_decode((string) $this->browser->getResponse()->getContent(), true)['behind']);
    }

    public function testDeployStartsTheUpdate(): void
    {
        $this->updater->expects(self::once())->method('start')->willReturn(true);

        $this->call('/internal/update/deploy');

        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode((string) $this->browser->getResponse()->getContent(), true)['started']);
    }

    public function testBadSignatureAndStaleTimestampAreRejectedWithoutRunningAnything(): void
    {
        $this->updater->expects(self::never())->method('start');
        $this->updater->expects(self::never())->method('status');

        $this->call('/internal/update/deploy', 'forged');
        self::assertResponseStatusCodeSame(401);

        $this->call('/internal/update/deploy', null, time() - 3600);
        self::assertResponseStatusCodeSame(401);
    }

    public function testASignedRequestStoresAndThenClearsTheGithubToken(): void
    {
        $this->call('/internal/update/token', body: '{"token":"github_pat_abc","expiresAt":"2027-11-24T00:00:00+00:00"}');

        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode((string) $this->browser->getResponse()->getContent(), true)['configured']);
        self::assertSame('github_pat_abc', $this->tokens->token());
        self::assertSame('2027-11-24T00:00:00+00:00', $this->tokens->expiresAt());

        $this->call('/internal/update/token', body: '{"token":""}');

        self::assertFalse(json_decode((string) $this->browser->getResponse()->getContent(), true)['configured']);
        self::assertNull($this->tokens->token());
    }

    public function testTheTokenEndpointRejectsUnsignedAndMalformedTokens(): void
    {
        $this->call('/internal/update/token', 'forged', null, '{"token":"github_pat_abc"}');
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->tokens->token());

        $this->call('/internal/update/token', body: '{"token":"has a space"}');
        self::assertSame('invalid_token', json_decode((string) $this->browser->getResponse()->getContent(), true)['error']);
        self::assertNull($this->tokens->token());
    }
}
