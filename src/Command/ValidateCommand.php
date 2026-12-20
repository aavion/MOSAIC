<?php

declare(strict_types=1);

namespace App\Command;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Validate a deployment locally without contacting upstream services. */
#[AsCommand(name: 'mosaic:validate', description: 'Validate the gateway configuration and environment references.')]
final readonly class ValidateCommand
{
    /** Return a nonzero exit code for invalid deployments. */
    public function __invoke(ConfigLoader $loader, SymfonyStyle $io): int
    {
        try {
            $config = $loader->load();
        } catch (InvalidConfiguration $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }
        $io->success(sprintf('Valid configuration (%d connections).', count($config->connections)));

        return Command::SUCCESS;
    }
}
