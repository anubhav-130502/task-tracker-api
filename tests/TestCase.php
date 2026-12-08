<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request;
use Slim\Psr7\Uri;

/**
 * Boots the real application and dispatches requests through the full
 * middleware pipeline, so tests exercise routing, error handling and the
 * response envelope exactly as production does.
 */
abstract class TestCase extends PHPUnitTestCase
{
    private ?App $app = null;

    /**
     * Cached for the lifetime of one test so every request in it shares a single
     * container -- and therefore a single PDO connection, which database tests
     * rely on for consistent state.
     */
    protected function app(): App
    {
        if ($this->app instanceof App) {
            return $this->app;
        }

        /** @var callable(): App $bootstrap */
        $bootstrap = require dirname(__DIR__) . '/config/bootstrap.php';

        return $this->app = $bootstrap();
    }

    /**
     * @param array<string, mixed> $serverParams e.g. ['REMOTE_ADDR' => '203.0.113.5'] to act from a given client IP.
     */
    protected function request(
        string $method,
        string $path,
        ?array $body = null,
        array $headers = [],
        array $serverParams = [],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost' . $path, $serverParams);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $request->getBody()->write((string) json_encode($body));
            $request->getBody()->rewind();
            $request = $request->withHeader('Content-Type', 'application/json');
        }

        return $this->app()->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(ResponseInterface $response): array
    {
        $response->getBody()->rewind();

        return (array) json_decode((string) $response->getBody(), true);
    }

    /**
     * Every response must carry exactly the four envelope keys.
     */
    protected function assertEnvelope(ResponseInterface $response, bool $success): array
    {
        $payload = $this->decode($response);

        self::assertSame(
            ['success', 'message', 'data', 'errors'],
            array_keys($payload),
            'Response does not match the API envelope contract.',
        );
        self::assertSame($success, $payload['success']);
        self::assertIsString($payload['message']);
        self::assertIsArray($payload['errors']);
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));

        return $payload;
    }
}
