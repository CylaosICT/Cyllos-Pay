<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Unauthenticated liveness/readiness probe for external monitoring, same JSON
 * shape as Cyllos' /health. Cyllos Pay is stateless and owns no queue or payment
 * table: it only reads Cyllos' database views and signs calls to Cyllos. So it
 * reports on the database connection, the views it depends on, and whether the
 * shared secret is configured. It deliberately does NOT call Cyllos over HTTP.
 *
 * 200 = ok or degraded (details in the body), 503 = down (database unreachable).
 */
class HealthController extends AbstractController
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(PAY_INTERNAL_SECRET)%')]
        private readonly string $secret,
    ) {
    }

    #[Route(path: '/health', name: 'health', methods: ['GET'])]
    public function __invoke(): Response
    {
        $checks = ['database' => $this->checkDatabase()];
        if ($checks['database']['status'] === 'down') {
            return $this->respond('down', $checks, Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $checks['views'] = $this->checkViews();
        $checks['internalSecret'] = ['status' => $this->secret === '' ? 'degraded' : 'ok'];

        $overall = 'ok';
        foreach ($checks as $check) {
            if ($check['status'] === 'degraded') {
                $overall = 'degraded';
            }
        }

        return $this->respond($overall, $checks, Response::HTTP_OK);
    }

    /**
     * @param array<string, array<string, mixed>> $checks
     */
    private function respond(string $status, array $checks, int $httpStatus): JsonResponse
    {
        return new JsonResponse([
            'status' => $status,
            'time' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'checks' => $checks,
        ], $httpStatus);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDatabase(): array
    {
        try {
            $this->connection->executeQuery('SELECT 1');

            return ['status' => 'ok'];
        } catch (\Throwable $e) {
            $this->logger->error('Health check: database unreachable: {message}', ['message' => $e->getMessage()]);

            return ['status' => 'down'];
        }
    }

    /**
     * The Cyllos views this site reads must exist and be queryable.
     *
     * @return array<string, mixed>
     */
    private function checkViews(): array
    {
        try {
            $this->connection->executeQuery('SELECT 1 FROM pay_client_view LIMIT 1');
            $this->connection->executeQuery('SELECT 1 FROM pay_order_view LIMIT 1');

            return ['status' => 'ok'];
        } catch (\Throwable $e) {
            $this->logger->error('Health check: Cyllos views unavailable: {message}', ['message' => $e->getMessage()]);

            return ['status' => 'degraded', 'error' => 'probe failed'];
        }
    }
}
