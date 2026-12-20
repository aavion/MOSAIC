<?php

declare(strict_types=1);

namespace App\Transport;

use App\Version;

/** Render the bundled browser views inside the shared MOSAIC layout. */
enum HtmlPage: string
{
    case Status = 'status';
    case Consent = 'consent';
    case Credential = 'credential';
    case CredentialResult = 'credential-result';
    case AuthorizationError = 'authorization-error';

    /**
     * Only local templates supply markup. Substitute escaped text in one pass so client names cannot expand placeholders.
     *
     * @param array<string, string> $fields Placeholder to plain text
     */
    public function render(#[\SensitiveParameter] array $fields, bool $ldap = false): string
    {
        $directory = __DIR__.'/../../resources/';
        $layout = file_get_contents($directory.'page.html');
        $content = file_get_contents($directory.$this->value.'.html');
        $values = array_map(static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $fields);
        if (self::Consent === $this) {
            $values['{{login}}'] = $ldap ? file_get_contents($directory.'ldap.html') : '';
        }

        return strtr($layout, [
            '{{content}}' => strtr($content, $values),
            '{{version}}' => htmlspecialchars(Version::current(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]);
    }
}
