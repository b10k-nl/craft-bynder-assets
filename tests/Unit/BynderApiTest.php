<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\api\BynderApi;
use b10k\bynderassets\fs\BynderFs;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BynderApiTest extends TestCase
{
    public function testClientCredentialsToken(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'abc', 'token_type' => 'bearer', 'expires_in' => 3600])),
        ]));
        $stack->push(Middleware::history($history));

        $result = BynderApi::clientCredentialsToken('acme.bynder.com', 'id-1', 'secret-1', BynderFs::SCOPES, new Client(['handler' => $stack]));

        $this->assertSame(['token' => 'abc', 'expiresIn' => 3600], $result);

        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://acme.bynder.com/v6/authentication/oauth2/token', (string)$request->getUri());
        parse_str((string)$request->getBody(), $body);
        $this->assertSame('client_credentials', $body['grant_type']);
        $this->assertSame('id-1', $body['client_id']);
        $this->assertSame('secret-1', $body['client_secret']);
        $this->assertSame('asset:read collection:read meta.assetbank:read asset.usage:write', $body['scope']);
    }

    public function testRejectedCredentials(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(401, [], '{"error":"invalid_client"}')]))]);

        $this->expectException(RuntimeException::class);
        BynderApi::clientCredentialsToken('acme.bynder.com', 'id', 'wrong', BynderFs::SCOPES, $client);
    }

    public function testMissingCredentials(): void
    {
        $this->expectException(RuntimeException::class);
        BynderApi::clientCredentialsToken('acme.bynder.com', '', '', BynderFs::SCOPES);
    }

    public function testOldTokenOnlyFilesystemsKeepWorking(): void
    {
        $this->assertSame(BynderFs::AUTH_TOKEN, (new BynderFs(['token' => '$BYNDER_TOKEN']))->authMethod);
        $this->assertSame(BynderFs::AUTH_OAUTH, (new BynderFs([]))->authMethod);
    }

    public function testCollections(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                ['id' => 'C1', 'name' => 'Bikes', 'collectionCount' => 12],
                ['id' => 'C2', 'name' => '', 'collectionCount' => 0],
                ['name' => 'No ID'],
            ])),
            new Response(200, [], json_encode(['A1', 'A2'])),
        ]));
        $stack->push(Middleware::history($history));
        $api = new BynderApi('acme.bynder.com', 'token', new Client(['handler' => $stack, 'base_uri' => 'https://acme.bynder.com/']));

        $this->assertSame([
            ['id' => 'C1', 'name' => 'Bikes', 'count' => 12],
            ['id' => 'C2', 'name' => 'C2', 'count' => 0],
        ], $api->collections(2, 50));
        $this->assertSame(['A1', 'A2'], $api->collectionMediaIds('C1'));

        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame(['page' => '2', 'limit' => '50', 'orderBy' => 'name asc'], $query);
        $this->assertStringEndsWith('/api/v4/collections/C1/media/', $history[1]['request']->getUri()->getPath());
    }

    public function testCollectionsOnlyWhenNotLimitedToOne(): void
    {
        $this->assertTrue((new BynderFs([]))->hasCollections());
        $this->assertFalse((new BynderFs(['collectionId' => 'C1']))->hasCollections());
        $this->assertFalse((new BynderFs(['showCollections' => false]))->hasCollections());
    }

    public function testMissingEnvVars(): void
    {
        $fs = new BynderFs(['portalUrl' => '$B10K_TEST_UNSET_PORTAL', 'clientId' => '$B10K_TEST_UNSET_ID', 'clientSecret' => 'literal']);
        $this->assertSame(['B10K_TEST_UNSET_PORTAL', 'B10K_TEST_UNSET_ID'], $fs->missingEnvVars());

        putenv('B10K_TEST_SET_PORTAL=acme.bynder.com');
        $fs = new BynderFs(['portalUrl' => '$B10K_TEST_SET_PORTAL', 'authMethod' => 'token', 'token' => '$B10K_TEST_UNSET_TOKEN']);
        $this->assertSame(['B10K_TEST_UNSET_TOKEN'], $fs->missingEnvVars());
        putenv('B10K_TEST_SET_PORTAL');
    }
}
