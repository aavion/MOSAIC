<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Catalog\Entry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Execute fixed HTTPS mappings without forwarding client headers, redirects or retries. */
final readonly class HttpExecutor
{
    private const MAX_BYTES = 1_048_576;

    public function __construct(
        #[Autowire(service: 'mosaic.upstream_client')] private HttpClientInterface $client,
    ) {
    }

    /** Send validated arguments once and return only a successful JSON response. */
    public function execute(Entry $entry, \stdClass $arguments): array
    {
        $tool = $entry->operation;
        $service = $entry->service;
        $options = ['max_redirects' => 0, 'max_duration' => 10, 'timeout' => 5, 'buffer' => false];
        if (null !== $service->bearer) {
            $options['auth_bearer'] = $service->bearer;
        }
        if ('GET' === $tool->method) {
            $options['query'] = (array) $arguments;
        } else {
            $options['json'] = $arguments;
        }

        try {
            $response = $this->client->request($tool->method, rtrim($service->server, '/').$tool->path, $options);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                $response->cancel();
                throw new ToolFailure('upstream_rejected', 502);
            }
            $body = $this->read($response);
            $result = '' === $body ? null : json_decode($body, depth: 64, flags: JSON_THROW_ON_ERROR);

            return $service->response($result);
        } catch (ExceptionInterface|\JsonException) {
            throw new ToolFailure('upstream_failure', 502);
        }
    }

    /** Bound decompressed bytes even when no content length is available. */
    private function read(ResponseInterface $response): string
    {
        $body = '';
        foreach ($this->client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (strlen($body) > self::MAX_BYTES) {
                $response->cancel();
                throw new ToolFailure('response_too_large', 502);
            }
        }

        return $body;
    }
}
