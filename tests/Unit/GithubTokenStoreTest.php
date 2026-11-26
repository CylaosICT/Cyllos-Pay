<?php

namespace App\Tests\Unit;

use App\Update\GithubTokenStore;
use PHPUnit\Framework\TestCase;

class GithubTokenStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pay-token-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/var/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir.'/var');
        @rmdir($this->dir);
    }

    public function testNothingConfiguredByDefault(): void
    {
        $store = new GithubTokenStore($this->dir);

        self::assertFalse($store->isConfigured());
        self::assertSame([], $store->gitEnvironment());
    }

    public function testTokenIsPersistedAndHandedToGitThroughTheEnvironmentOnly(): void
    {
        $store = new GithubTokenStore($this->dir);
        $store->save('github_pat_abc', '2027-11-24T00:00:00+00:00');

        $reloaded = new GithubTokenStore($this->dir);
        self::assertSame('github_pat_abc', $reloaded->token());
        self::assertSame('2027-11-24T00:00:00+00:00', $reloaded->expiresAt());
        self::assertSame('Authorization: Basic '.base64_encode('x-access-token:github_pat_abc'), $reloaded->gitEnvironment()['GIT_CONFIG_VALUE_0']);

        $reloaded->clear();
        self::assertFalse((new GithubTokenStore($this->dir))->isConfigured());
    }

    public function testACorruptedFileIsTreatedAsNoToken(): void
    {
        mkdir($this->dir.'/var', 0777, true);
        file_put_contents($this->dir.'/var/github-token.json', 'not json');

        self::assertFalse((new GithubTokenStore($this->dir))->isConfigured());
    }
}
