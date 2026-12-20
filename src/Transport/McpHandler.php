<?php

declare(strict_types=1);

namespace App\Transport;

use App\Catalog\Catalog;
use App\Gateway\Gateway;
use App\Gateway\ToolFailure;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;

/** Bind one SDK tool to the authenticated catalog for this request only. */
final readonly class McpHandler implements ToolHandlerInterface
{
    public function __construct(private Gateway $gateway, private Catalog $catalog, private string $name)
    {
    }

    /** Provide structured content and the equivalent text for older clients. */
    public function execute(array $arguments, ClientGateway $gateway): CallToolResult
    {
        try {
            $data = $this->gateway->run($this->catalog, $this->name, $arguments);
        } catch (ToolFailure $error) {
            $data = ['error' => $error->getMessage()];
            if ('discovery_in_progress' === $error->getMessage()) {
                $data['retry_after'] = 5;
            }

            return new CallToolResult([new TextContent($error->getMessage())], true, $data);
        }

        return new CallToolResult(
            [new TextContent(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))],
            structuredContent: $data,
        );
    }
}
