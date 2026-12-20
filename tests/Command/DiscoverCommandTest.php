<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\DiscoverCommand;
use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Discovery\Discovery;
use App\Discovery\McpUpstream;
use App\Tests\Fixtures\Upstreams;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Yaml\Yaml;

/** Exercise the operator workflow without changing the project's YAML files. */
final class DiscoverCommandTest extends TestCase
{
    private string $directory;
    private ConfigLoader $loader;
    private CommandTester $tester;
    private const INPUT = ['service' => 'git', '--user' => 'alex'];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mosaic-'.bin2hex(random_bytes(8));
        (new Filesystem())->copy(__DIR__.'/../Fixtures/mcp.yaml', $this->directory.'/mcp.yaml');
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', str_repeat('a', 40));
        $clock = new MockClock();
        $cache = new ArrayAdapter();
        $upstream = new McpUpstream((new Upstreams($clock))->client());
        $discovery = new Discovery($upstream, $cache, new LockFactory(new InMemoryStore()), $clock);
        $this->loader = new ConfigLoader(new YamlFiles($this->directory, $cache), 'mcp.yaml');
        $this->tester = new CommandTester(new DiscoverCommand($this->loader, $discovery));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['TEST_ALEX_HASH']);
        (new Filesystem())->remove($this->directory);
    }

    /** A dry run must not change the baseline for the next diff. */
    public function testExportAndDiff(): void
    {
        $input = self::INPUT + ['--format' => 'json', '--diff' => true];
        $first = $this->tester->run($input + ['--dry-run' => true]);
        self::assertSame(0, $first->statusCode);
        self::assertSame(['create_issue', 'list_issues'], json_decode($first->getOutput(), true)['added']);
        self::assertSame($first->getOutput(), $this->tester->run($input)->getOutput());
        self::assertSame([], json_decode($this->tester->run($input)->getOutput(), true)['added']);
    }

    /** Preserve inherited restrictions when saving a glob as explicit names. */
    public function testReimport(): void
    {
        $this->addSelectors("    tools: [{match: 'list_*', state: hold}]\n");
        $result = $this->tester->run(self::INPUT);
        self::assertSame(0, $result->statusCode);
        self::assertSame(['tools' => [['name' => 'list_issues', 'state' => 'hold']]], Yaml::parse($result->getOutput()));
        file_put_contents($this->directory.'/tools.yaml', $result->getOutput());
        $this->addSelectors("    tools: [{file: tools.yaml}]\n");
        $options = $this->loader->load()->connections['git']->discovery;
        self::assertTrue($options->select('list_issues')->held);
        self::assertNull($options->select('create_issue'));
    }

    /** An empty allowlist would turn on automatic discovery at the next deployment. */
    public function testEmptyExportFailsClosed(): void
    {
        $this->addSelectors("    tools: [{name: missing}]\n");
        $result = $this->tester->run(self::INPUT);
        self::assertNotSame(0, $result->statusCode);
        self::assertStringNotContainsString('tools:', $result->getOutput());
    }

    /** Replace the selector section in the temporary fixture. */
    private function addSelectors(string $selectors): void
    {
        file_put_contents($this->directory.'/mcp.yaml', file_get_contents(__DIR__.'/../Fixtures/mcp.yaml').$selectors);
    }
}
