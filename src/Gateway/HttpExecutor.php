<?php

declare(strict_types=1);

namespace App\Gateway;

use App\Catalog\Entry;
use App\Catalog\Operation;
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
    public function execute(Entry $entry, \stdClass $arguments, ?Deadline $deadline = null): array
    {
        $service = $entry->service;
        $options = ['max_redirects' => 0, 'max_duration' => $deadline?->remaining() ?? 10, 'timeout' => 5, 'buffer' => false];
        if (null !== $service->bearer) {
            $options['auth_bearer'] = $service->bearer;
        }

        try {
            $tool = $entry->operation;
            $path = $tool->mapping?->path($tool->path, $arguments) ?? $tool->path;
            $options += $this->parameters($tool, $arguments);
            $response = $this->client->request($tool->method, rtrim($service->server, '/').$path, $options);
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

    /** Declared HTTP tools pass through the full input. Imported operations map each location separately. */
    private function parameters(Operation $tool, \stdClass $arguments): array
    {
        if (null === $tool->mapping) {
            return 'GET' === $tool->method ? ['query' => (array) $arguments] : ['json' => $arguments];
        }

        $options = ['query' => $tool->mapping->query($arguments)];
        if ($tool->mapping->hasBody && property_exists($arguments, 'body')) {
            // The HttpClient json option treats a null value as an omitted request body.
            $options['body'] = json_encode($arguments->body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $options['headers']['Content-Type'] = 'application/json';
        }

        return $options;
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
