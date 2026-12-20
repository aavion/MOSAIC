<?php

declare(strict_types=1);

namespace App\Identity;

use App\Access\Principal;

/** External login boundary. Discard vendor exceptions because they can contain credentials. */
final readonly class Providers
{
    public function __construct(private OAuthLogin $oauth, private LdapLogin $directory)
    {
    }

    /**
     * The caller stores the context privately and consumes the matching state exactly once.
     *
     * @return array{url: string, context: array<string, string>}
     */
    public function begin(#[\SensitiveParameter] array $config, string $callback, string $state): array
    {
        try {
            return $this->oauth->begin($config, $callback, $state);
        } catch (\Throwable) {
            throw new IdentityFailure();
        }
    }

    /** Exchange the authorization code only after the caller has validated state. */
    public function finish(
        #[\SensitiveParameter] array $config,
        string $callback,
        #[\SensitiveParameter] string $code,
        #[\SensitiveParameter] array $context,
    ): Principal {
        try {
            return $this->oauth->finish($config, $callback, $code, $context);
        } catch (\Throwable) {
            throw new IdentityFailure();
        }
    }

    /** Verify the submitted password with the directory without retaining it. */
    public function ldap(
        #[\SensitiveParameter] array $config,
        #[\SensitiveParameter] string $username,
        #[\SensitiveParameter] string $password,
    ): Principal {
        try {
            return $this->directory->authenticate($config, $username, $password);
        } catch (\Throwable) {
            throw new IdentityFailure();
        }
    }

    /** Fetch a new profile for the exact issuer and subject, including any removed permissions. */
    public function renew(#[\SensitiveParameter] array $config, #[\SensitiveParameter] Principal $identity): Principal
    {
        try {
            if ($identity->issuer !== Profile::issuer($config) || ($identity->expiresAt ?? PHP_INT_MAX) <= time()) {
                throw new IdentityFailure();
            }
            $fresh = 'ldap' === $config['type']
                ? $this->directory->renew($config, $identity->id)
                : $this->oauth->renew($config, $identity);
            if ($identity->id !== $fresh->id) {
                throw new IdentityFailure();
            }

            return $fresh;
        } catch (\Throwable) {
            throw new IdentityFailure(true);
        }
    }
}
