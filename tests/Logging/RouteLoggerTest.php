<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Log\Logger;

/** Inspect the PSR-3 context emitted by the configured Symfony routing listener. */
final class RouteLoggerTest extends KernelTestCase
{
    /** OAuth query parameters must still reach the controller but never the routing log. */
    public function testOAuthRoutes(): void
    {
        $kernel = self::bootKernel();
        $records = [];
        $logger = new Logger(
            LogLevel::INFO,
            'php://memory',
            static function (string $level, string $message, array $context) use (&$records): string {
                $records[] = [$level, $message, $context];

                return '';
            }
        );
        self::getContainer()->set('logger', $logger);
        $listener = self::getContainer()->get('router_listener');
        $routes = [
            '/oauth/authorize' => 'authorize',
            '/oauth/callback' => 'callback',
            '/credentials' => 'credentials',
            '/mcp' => 'mcp'
        ];
        foreach ($routes as $path => $route) {
            $url = 'https://gateway.example.org' . $path;
            $query = 'mcp' === $route ? 'check=public' : 'code=fixture-code&state=fixture-state';
            $request = Request::create($url . '?' . $query);
            $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            self::assertSame($query, $request->server->get('QUERY_STRING'));
            self::assertSame($route, $request->attributes->get('_route'));
            [$level, , $context] = end($records);
            self::assertSame('info', $level);
            self::assertSame($route, $context['route']);
            self::assertSame('GET', $context['method']);
            self::assertSame('mcp' === $route ? $url . '?' . $query : $url, $context['request_uri']);
        }
        self::assertStringNotContainsString('fixture-code', serialize($records));
        self::assertStringNotContainsString('fixture-state', serialize($records));
    }
}
