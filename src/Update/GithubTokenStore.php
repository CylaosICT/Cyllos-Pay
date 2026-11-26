<?php

namespace App\Update;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * GitHub access token this site uses to pull its own (private) repository.
 * It is pushed from the Cyllos back-office ("Mises à jour" page) and kept in
 * var/github-token.json (mode 0600, readable only by the PHP-FPM user, not
 * served by the web server and ignored by git).
 *
 * The token is handed to git through environment variables only: it never
 * appears in a command line, a log or .git/config.
 */
class GithubTokenStore
{
    private readonly string $file;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
    ) {
        $this->file = $projectDir . '/var/github-token.json';
    }

    public function save(#[\SensitiveParameter] string $token, ?string $expiresAt): void
    {
        $dir = \dirname($this->file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $payload = json_encode(['token' => $token, 'expiresAt' => $expiresAt], \JSON_THROW_ON_ERROR);
        $temporary = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temporary, $payload);
        chmod($temporary, 0600);
        rename($temporary, $this->file);
    }

    public function clear(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function token(): ?string
    {
        return $this->read()['token'] ?? null;
    }

    public function isConfigured(): bool
    {
        return $this->token() !== null;
    }

    /** ISO 8601 expiry of the token as reported by GitHub, when known. */
    public function expiresAt(): ?string
    {
        return $this->read()['expiresAt'] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function gitEnvironment(): array
    {
        $token = $this->token();
        if ($token === null) {
            return [];
        }

        return [
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://github.com/.extraheader',
            'GIT_CONFIG_VALUE_0' => 'Authorization: Basic ' . base64_encode('x-access-token:' . $token),
        ];
    }

    /**
     * @return array{token?: string, expiresAt?: ?string}
     */
    private function read(): array
    {
        if (!is_file($this->file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($this->file), true);
        if (!\is_array($data) || !\is_string($data['token'] ?? null) || $data['token'] === '') {
            return [];
        }

        return ['token' => $data['token'], 'expiresAt' => \is_string($data['expiresAt'] ?? null) ? $data['expiresAt'] : null];
    }
}
