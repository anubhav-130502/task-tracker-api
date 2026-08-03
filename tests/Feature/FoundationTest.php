<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ValidationException;
use App\Services\TokenService;
use App\Validators\Validator;
use Tests\TestCase;

/**
 * Verifies the foundation: routing, the response envelope, error handling,
 * CORS, validation and JWT infrastructure.
 */
final class FoundationTest extends TestCase
{
    public function testRootReturnsDiscoveryDocument(): void
    {
        $response = $this->request('GET', '/');

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, true);
        self::assertArrayHasKey('endpoints', $payload['data']);
    }

    public function testPingReturnsSuccessEnvelope(): void
    {
        $response = $this->request('GET', '/api/v1/ping');

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, true);
        self::assertTrue($payload['data']['pong']);
        self::assertSame('pong', $payload['message']);
    }

    public function testUnknownRouteReturns404Envelope(): void
    {
        $response = $this->request('GET', '/api/v1/does-not-exist');

        self::assertSame(404, $response->getStatusCode());
        $this->assertEnvelope($response, false);
    }

    public function testMethodNotAllowedReturns405WithAllowHeader(): void
    {
        $response = $this->request('DELETE', '/api/v1/ping');

        self::assertSame(405, $response->getStatusCode());
        self::assertStringContainsString('GET', $response->getHeaderLine('Allow'));
        $this->assertEnvelope($response, false);
    }

    public function testMalformedJsonBodyReturns400(): void
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('GET', 'http://localhost/api/v1/ping')
            ->withHeader('Content-Type', 'application/json');

        $request->getBody()->write('{"broken":');
        $request->getBody()->rewind();

        $response = $this->app()->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, false);
        self::assertNotEmpty($payload['errors']);
    }

    public function testPreflightRequestIsAnsweredWithCorsHeaders(): void
    {
        $response = $this->request('OPTIONS', '/api/v1/ping', null, ['Origin' => 'http://localhost:4200']);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('http://localhost:4200', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertStringContainsString('POST', $response->getHeaderLine('Access-Control-Allow-Methods'));
    }

    public function testDisallowedOriginGetsNoCorsHeader(): void
    {
        $response = $this->request('GET', '/api/v1/ping', null, ['Origin' => 'http://evil.example']);

        self::assertSame('', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testResponseCarriesRequestId(): void
    {
        $response = $this->request('GET', '/api/v1/ping');

        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
    }

    public function testEmptyDataSerialisesAsObjectNotArray(): void
    {
        $payload = \App\Helpers\ApiResponse::payload(true, 'ok');

        self::assertStringContainsString('"data":{}', $payload);
        self::assertStringContainsString('"errors":[]', $payload);
    }

    public function testDebugDetailsAreExposedOnlyOutsideProduction(): void
    {
        // The suite runs with APP_DEBUG=true, so internals ride inside `data`.
        $payload = $this->decode($this->request('GET', '/api/v1/does-not-exist'));

        self::assertArrayHasKey('debug', $payload['data']);
        self::assertSame('The requested endpoint does not exist.', $payload['message']);
    }

    public function testValidatorCollectsFieldErrors(): void
    {
        $validator = Validator::make(
            ['title' => 'ab', 'status' => 'unknown'],
            [
                'title'  => 'required|string|min:3',
                'status' => 'required|in:todo,doing,done',
                'owner'  => 'required|string',
            ],
        );

        self::assertTrue($validator->fails());

        $fields = array_column($validator->errors(), 'field');
        self::assertContains('title', $fields);
        self::assertContains('status', $fields);
        self::assertContains('owner', $fields);
    }

    public function testValidatorReturnsValidatedSubsetAndSkipsNullable(): void
    {
        $validated = Validator::make(
            ['title' => 'Write docs', 'notes' => null, 'extra' => 'ignored'],
            ['title' => 'required|string|max:255', 'notes' => 'nullable|string'],
        )->validate();

        self::assertSame(['title' => 'Write docs', 'notes' => null], $validated);
        self::assertArrayNotHasKey('extra', $validated);
    }

    public function testValidatorThrowsValidationExceptionWith422(): void
    {
        $this->expectException(ValidationException::class);

        Validator::make([], ['email' => 'required|email'])->validate();
    }

    public function testTokenServiceRoundTripsAToken(): void
    {
        /** @var TokenService $tokens */
        $tokens = $this->app()->getContainer()->get(TokenService::class);

        $payload = $tokens->decode($tokens->issueAccessToken(['sub' => 42]));

        self::assertSame(42, $payload['sub']);
        self::assertSame(TokenService::TYPE_ACCESS, $payload['type']);
    }

    public function testTokenServiceRejectsARefreshTokenUsedAsAccessToken(): void
    {
        /** @var TokenService $tokens */
        $tokens = $this->app()->getContainer()->get(TokenService::class);

        $this->expectException(\App\Exceptions\UnauthorizedException::class);

        $tokens->decode($tokens->issueRefreshToken(['sub' => 1]));
    }
}
