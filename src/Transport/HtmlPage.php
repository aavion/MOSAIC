<?php

declare(strict_types=1);

namespace App\Transport;

use App\Update\UpdateNotice;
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
     * Escape text in one pass so inserted values cannot expand placeholders. Only the status page accepts release notes.
     *
     * @param array<string, string> $fields Placeholder to plain text
     */
    public function render(
        #[\SensitiveParameter] array $fields,
        bool $ldap = false,
        ?UpdateNotice $update = null,
    ): string {
        $directory = __DIR__.'/../../resources/';
        $layout = file_get_contents($directory.'page.html');
        $content = file_get_contents($directory.$this->value.'.html');
        $values = array_map(static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $fields);
        if (self::Consent === $this) {
            $values['{{login}}'] = $ldap ? file_get_contents($directory.'ldap.html') : '';
        } elseif (self::Status === $this) {
            $values['{{update}}'] = $update ? UpdatePanel::render($update) : '';
        }

        return strtr($layout, [
            '{{content}}' => strtr($content, $values),
            '{{version}}' => htmlspecialchars(Version::current(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]);
    }
}
