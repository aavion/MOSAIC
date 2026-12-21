<?php

declare(strict_types=1);

namespace App\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/** Keep OAuth codes, state and PKCE parameters out of Symfony's route match context. */
final class RouteLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /** Preserve the route and path while leaving the actual request and other log events untouched. */
    public function log(mixed $level, string|\Stringable $message, #[\SensitiveParameter] array $context = []): void
    {
        $route = $context['route'] ?? '';
        if (
            isset($context['request_uri']) && (str_starts_with($route, 'oauth_')
            || in_array($route, ['authorize', 'consent', 'callback', 'credentials'], true))
        ) {
            $context['request_uri'] = explode('?', $context['request_uri'], 2)[0];
        }

        $this->logger->log($level, $message, $context);
    }
}
