<?php

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class HealthControllerTest extends WebTestCase
{
    public function testHealthReportsTheExpectedShape(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        $status = $client->getResponse()->getStatusCode();
        self::assertContains($status, [200, 503]);

        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayHasKey('status', $data);
        self::assertArrayHasKey('time', $data);
        self::assertArrayHasKey('database', $data['checks']);
    }

    public function testHealthIsDownWhenTheDatabaseIsUnreachable(): void
    {
        $client = static::createClient();
        $client->disableReboot();

        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willThrowException(new \RuntimeException('boom'));
        self::getContainer()->set(Connection::class, $connection);

        $client->request('GET', '/health');

        self::assertResponseStatusCodeSame(503);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame('down', $data['status']);
        self::assertSame('down', $data['checks']['database']['status']);
    }
}
