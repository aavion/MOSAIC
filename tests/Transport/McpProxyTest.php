<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Discovery\OpenApi\OpenApiUpstream;
use App\Tests\Fixtures\Upstreams;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** A large upstream catalog must stay behind the same small MCP interface. */
final class McpProxyTest extends WebTestCase
{
    /** A cold search fetches the catalog once. The result is reused by both transports. */
    public function testLargeCatalog(): void
    {
        $client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer '.str_repeat('a', 40)]);
        $client->disableReboot();
        $clock = new MockClock();
        $fixtures = new Upstreams($clock);
        $fixtures->largeCatalog = true;
        $http = $fixtures->client();
        $upstream = new McpUpstream($http);
        $files = new YamlFiles(__DIR__.'/../Fixtures', new ArrayAdapter());
        $discovery = new Discovery($upstream, new OpenApiUpstream($http), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock);
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'mcp.yaml'));
        self::getContainer()->set(Discovery::class, $discovery);
        self::getContainer()->set(McpUpstream::class, $upstream);
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        try {
            $client->jsonRequest('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
            self::assertResponseIsSuccessful();
            self::assertCount(5, json_decode($client->getResponse()->getContent(), true)['result']['tools']);
            self::assertSame(0, $fixtures->requests);
            $client->jsonRequest('POST', '/api/list', ['service' => 'git', 'limit' => 3]);
            $page = json_decode($client->getResponse()->getContent(), true);
            self::assertSame(1001, $page['total']);
            self::assertCount(3, $page['items']);
            $count = $fixtures->requests;
            $client->jsonRequest('POST', '/mcp', [
                'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
                'params' => ['name' => 'list', 'arguments' => ['search' => 'item_1001']],
            ]);
            $result = json_decode($client->getResponse()->getContent(), true)['result']['structuredContent'];
            self::assertSame('gh_item_1001', $result['items'][0]['name']);
            self::assertSame($count, $fixtures->requests);
            $client->request('POST', '/api/tools/gh_item_1001', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
            self::assertResponseIsSuccessful();
            self::assertSame('Done', json_decode($client->getResponse()->getContent(), true)['result'][0]['text']);
        } finally {
            unset($_SERVER['TEST_ALEX_HASH']);
        }
    }
}
