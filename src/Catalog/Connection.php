<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Access\Policy;
use App\Credentials\CredentialPlan;
use App\Gateway\ToolFailure;

/** Operator-owned target. Only explicitly selected fields may reach clients. */
final readonly class Connection
{
    /** @param array<string, Operation> $tools Indexed by qualified name. */
    public function __construct(
        public string $id,
        public string $name,
        public string $prefix,
        public ?string $server,
        public Policy $policy,
        public array $tools,
        #[\SensitiveParameter] public ?string $credential,
        public ?DiscoveryOptions $discovery = null,
        public ?OpenApiSource $openApi = null,
        public bool $published = false,
        public ?CredentialPlan $auth = null,
    ) {
    }

    /** Personal tokens never follow an edited destination or a changed header. */
    public function targetKey(): string
    {
        return hash('sha256', serialize([$this->id, $this->server, $this->auth?->type, $this->auth?->header]));
    }

    /** Create a request-local target, without modifying the configuration snapshot. */
    public function resolved(#[\SensitiveParameter] string $credential): self
    {
        $this->auth->headers($credential);

        return new self($this->id, $this->name, $this->prefix, $this->server, $this->policy, $this->tools,
            $credential, $this->discovery, $this->openApi, $this->published, $this->auth);
    }

    /** @return array<string,string> Only the selected service credential may leave the gateway. */
    public function headers(): array
    {
        if (null === $this->credential) {
            return [];
        }

        return $this->auth?->headers($this->credential) ?? ['Authorization' => 'Bearer '.$this->credential];
    }

    /** @return list<string> Guard against cleartext and Basic-encoded credential echoes. */
    public function secrets(): array
    {
        if (null === $this->credential) {
            return [];
        }
        if ('basic' === $this->auth?->type) {
            $login = $this->auth->login($this->credential);

            return [$this->credential, base64_encode($login), explode(':', $login, 2)[1]];
        }

        return [$this->credential];
    }

    /** Separate catalog and availability data across target or credential changes. */
    public function version(): string
    {
        return hash('sha256', serialize([$this->targetKey(), $this->credential, $this->openApi?->location]));
    }

    /** Reject clear-text credential echoes after decoding JSON escapes. */
    public function response(mixed $result): array
    {
        if ($secrets = $this->secrets()) {
            $json = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (CredentialPlan::echoed($json, $secrets)) {
                throw new ToolFailure('unsafe_response', 502);
            }
        }

        return ['result' => $result];
    }
}
