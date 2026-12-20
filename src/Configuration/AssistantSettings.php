<?php

declare(strict_types=1);

namespace App\Configuration;

/** Request-local, operator-approved model endpoint and disclosure settings. */
final readonly class AssistantSettings
{
    private const DEFAULT_PROMPT_BYTES = 65_536;
    private const DEFAULT_CANDIDATES = 32;

    /**
     * @param array<string|int, string> $groupMap PHP stores decimal group names as integer keys.
     * @param array<string, string> $deniedSummaries Exact qualified tool names mapped to public summaries.
     */
    public function __construct(
        public string $endpoint,
        public string $model,
        #[\SensitiveParameter] public ?string $apiKey = null,
        public array $groupMap = [],
        public array $deniedSummaries = [],
        public string $context = '',
        public int $maxPromptBytes = self::DEFAULT_PROMPT_BYTES,
        public int $maxCandidates = self::DEFAULT_CANDIDATES,
        public bool $inlineTool = false,
        public ?string $reasoningEffort = null,
    ) {
    }

    /** Resolve secrets and context only after explicit activation, outside the YAML cache. */
    public static function fromConfig(?\stdClass $node, YamlFiles $files): ?self
    {
        if (true !== ($node->enabled ?? false)) {
            return null;
        }
        $url = $node->endpoint;
        if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://')
            || strpbrk($url, "\\@?#") || 0 === parse_url($url, PHP_URL_PORT)) {
            throw new InvalidConfiguration('Invalid assistant endpoint. Use a fixed HTTPS URL.');
        }
        $key = isset($node->api_key) ? Environment::secret($node->api_key) : null;
        if (null !== $key && !preg_match('#\A[A-Za-z0-9._~+/-]+=*\z#', $key)) {
            throw new InvalidConfiguration('Invalid assistant API key.');
        }

        return new self(
            $url, $node->model, $key,
            (array) ($node->group_map ?? []),
            (array) ($node->denied_summaries ?? []),
            isset($node->context_file) ? $files->context($node->context_file) : '',
            (int) ($node->max_prompt_bytes ?? self::DEFAULT_PROMPT_BYTES),
            (int) ($node->max_candidates ?? self::DEFAULT_CANDIDATES),
            $node->inline_tool ?? false,
            $node->reasoning_effort ?? null,
        );
    }
}
