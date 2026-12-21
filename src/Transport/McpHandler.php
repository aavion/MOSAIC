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
    public function __construct(
        private Gateway $gateway,
        private Catalog $catalog,
        private string $name,
        private ?string $published = null,
    ) {
    }

    /** Provide structured content and the equivalent text for older clients. */
    public function execute(array $arguments, ClientGateway $gateway): CallToolResult
    {
        if (null !== $this->published) {
            $arguments = ['tool' => $this->published, 'arguments' => (object) $arguments];
        }
        try {
            $data = $this->gateway->run($this->catalog, $this->name, $arguments);
            $failed = false;
        } catch (ToolFailure $error) {
            $data = $error->payload();
            $failed = true;
        }

        // Text-only clients also need workflow progress and the personal credential setup action.
        $text = $failed
            && !in_array($data['error'], ['workflow_failed', 'credentials_required', 'credentials_rejected'], true)
            ? $data['error']
            : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return new CallToolResult([new TextContent($text)], $failed, $data);
    }
}
