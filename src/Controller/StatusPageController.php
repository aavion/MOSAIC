<?php

declare(strict_types=1);

namespace App\Controller;

use App\Gateway\Readiness;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Render public readiness without authentication, personal data or upstream calls. */
final readonly class StatusPageController
{
    public function __construct(
        private Readiness $readiness,
        private ClockInterface $clock,
    ) {
    }

    /** The HTML page remains available during outages. Only fixed labels and UTC timestamps enter the template. */
    #[Route('/', name: 'status_page', methods: ['GET'])]
    public function __invoke(): Response
    {
        $ready = $this->readiness->isReady();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $html = strtr(file_get_contents(__DIR__.'/../../resources/status.html'), [
            '{{state}}' => $ready ? 'ready' : 'unavailable',
            '{{label}}' => $ready ? 'Ready' : 'Unavailable',
            '{{timestamp}}' => $now->format(DATE_ATOM),
            '{{time}}' => $now->format('H:i:s'),
        ]);

        return new Response($html, headers: [
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'self'; font-src 'self'; "
                ."base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
