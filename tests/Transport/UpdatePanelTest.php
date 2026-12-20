<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\BrowserPage;
use App\Version;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Exercise the public update panel through Symfony without connecting to a live release service. */
#[BackupGlobals(true)]
final class UpdatePanelTest extends WebTestCase
{
    private const DOWNLOAD = 'https://docs.example.org/download?a=1&b=2';
    private MockHttpClient $http;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mosaic-releases-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove($this->directory);
    }

    /** Probes stay local. Even in the test environment, a missing channel selects stable releases. */
    #[WithEnvironmentVariable('MOSAIC_UPDATE_CHANNEL')]
    public function testPublicPage(): void
    {
        unset($_SERVER['MOSAIC_UPDATE_CHANNEL']);
        $client = $this->browser();
        foreach (['/healthz', '/readyz'] as $probe) {
            $client->request('GET', $probe);
            self::assertResponseIsSuccessful();
        }
        self::assertSame(0, $this->http->getRequestsCount());

        $page = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($client);
        self::assertCount(1, $page->filterXPath('//details[not(@open)]/summary'));
        self::assertSame(['91.0.0', '90.0.0'], $page->filterXPath('//details//h3')->extract(['_text']));
        self::assertSame([self::DOWNLOAD], $page->filterXPath('//section//a')->extract(['href']));
        self::assertCount(1, $page->filterXPath('//details//li/strong'));
        self::assertCount(0, $page->filterXPath('//details//script | //details//img | //details//a | //details//form'));
        self::assertStringNotContainsString('Private beta', $page->text());
        self::assertStringContainsString('Ready', $page->text());
        self::assertStringContainsString('MOSAIC v'.Version::current(), $page->text());
        self::assertStringNotContainsString('internal-reference', $page->text());

        $page = $client->submit($page->selectButton('Check again')->form());
        self::assertCount(1, $page->filterXPath('//details'));
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** A separate channel can select a release before its optional landing page exists. */
    public function testChannelOverride(): void
    {
        $_ENV['MOSAIC_UPDATE_CHANNEL'] = 'beta';
        $page = $this->browser()->request('GET', '/');
        self::assertSame(['92.0.0'], $page->filterXPath('//details//h3')->extract(['_text']));
        self::assertStringContainsString('Private beta', $page->text());
        self::assertCount(0, $page->filterXPath('//section//a'));
    }

    /** Never borrow a release from another channel. */
    public function testNoChannel(): void
    {
        $_ENV['MOSAIC_UPDATE_CHANNEL'] = 'prod';
        $page = $this->browser()->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filterXPath('//details'));
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** Use a known configuration, empty cache and one simulated public feed per client. */
    private function browser(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', 'fixture-token');
        $files = new YamlFiles(__DIR__.'/../Fixtures', new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'mcp.yaml'));
        self::getContainer()->set('cache.app', new FilesystemAdapter(directory: $this->directory));
        $project = ['project' => 'MOSAIC', 'active' => true, 'latest' => [
            'stable' => [
                'version' => '91.0.0', 'from_version' => '90.0.0', 'download' => self::DOWNLOAD,
                'commit_hash' => 'internal-reference',
                'changelog' => "### 91.0.0\n\n<script>alert(1)</script>\n\n![tracker](/readyz) [fake](javascript:alert(1)) "
                    ."<form></form>\n\n### 90.0.0\n\n- **Earlier** update.",
            ],
            'beta' => ['version' => '92.0.0', 'changelog' => "### 92.0.0\n\nPrivate beta"],
        ]];
        $response = new JsonMockResponse(['schema' => 1, 'projects' => ['dbce7bc7024007af8beb11b5f7f2a4d7' => $project]]);
        self::getContainer()->set('mosaic.upstream_client', $this->http = new MockHttpClient([$response]));

        return $client;
    }
}
