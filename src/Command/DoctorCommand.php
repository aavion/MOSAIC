<?php

declare(strict_types=1);

namespace App\Command;

use App\Storage\Vault;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/** Check the deployment under the current account without contacting upstream services. */
#[AsCommand(name: 'mosaic:doctor', description: 'Check configuration, application cache, locks and the optional vault.')]
final readonly class DoctorCommand
{
    public function __construct(
        private ValidateCommand $validate,
        private CacheItemPoolInterface $cache,
        #[Autowire(lazy: true)] private LockFactory $locks,
        private Vault $vault,
        #[Autowire(env: 'defined:MOSAIC_VAULT_KEYS')] private bool $keysPresent,
    ) {
    }

    /** Report all failed checks. Backend exception messages can contain credentials and private paths. */
    public function __invoke(OutputInterface $output): int
    {
        $checks = [
            ['Configuration', $this->configuration(...), 'Run mosaic:validate for details.'],
            ['Application cache', $this->cacheRoundTrip(...), 'Check cache permissions and available space.'],
            ['Lock store', $this->exclusiveLock(...), 'Check LOCK_DSN and lock permissions.'],
        ];
        if ($this->keysPresent) {
            $checks[] = ['Vault', $this->vaultRoundTrip(...), 'Check MOSAIC_VAULT_KEYS and var/data permissions.'];
        }
        $status = Command::SUCCESS;
        foreach ($checks as [$label, $check, $hint]) {
            try {
                $passed = $check();
            } catch (\Exception) {
                $passed = false;
            }
            if ($passed) {
                $output->writeln("<info>[OK]</info> $label");
            } else {
                $output->writeln("<error>[FAIL]</error> $label. $hint");
                $status = Command::FAILURE;
            }
        }
        if (!$this->keysPresent) {
            $output->writeln('[SKIP] Vault. MOSAIC_VAULT_KEYS is unset.');
        }

        return $status;
    }

    /** Include validation of local OpenAPI documents. Keep file and service names out of deployment logs. */
    private function configuration(): bool
    {
        $silent = new SymfonyStyle(new ArrayInput([]), new NullOutput());

        return Command::SUCCESS === ($this->validate)($silent);
    }

    /** Check reads as well as writes because a disabled cache may acknowledge a discarded write. */
    private function cacheRoundTrip(): bool
    {
        $key = 'mosaic.doctor.'.bin2hex(random_bytes(16));
        try {
            $item = $this->cache->getItem($key)->set($key)->expiresAfter(60);
            $passed = $this->cache->save($item) && $key === $this->cache->getItem($key)->get();
        } finally {
            $deleted = $this->cache->deleteItem($key);
        }

        return $passed && $deleted;
    }

    /** Reuse one probe name so file-based stores do not accumulate a lock file per run. */
    private function exclusiveLock(): bool
    {
        $owner = $this->locks->createLock('mosaic.doctor');
        if (!$owner->acquire()) {
            return false;
        }
        try {
            $contender = $this->locks->createLock('mosaic.doctor');
            if (!$contender->acquire()) {
                return true;
            }
            $contender->release();

            return false;
        } finally {
            $owner->release();
        }
    }

    /** Consume a unique encrypted record immediately. An interrupted probe expires after one minute. */
    private function vaultRoundTrip(): bool
    {
        $id = bin2hex(random_bytes(16));
        $this->vault->put('doctor', $id, [$id], time() + 60);

        return [$id] === $this->vault->pull('doctor', $id);
    }
}
