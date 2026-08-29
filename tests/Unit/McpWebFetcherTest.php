<?php

declare(strict_types=1);

namespace Switon\WebFetcher\Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Switon\Core\WebFetcherInterface;
use Switon\McpClient\ClientInterface;
use Switon\McpClient\ClientsInterface;
use Switon\WebFetcher\Exception;
use Switon\WebFetcher\McpWebFetcher;

class McpWebFetcherTest extends TestCase
{
    public function testFetchReadsTheToolResult(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('callTool')
            ->with('browser_run_code_unsafe', $this->anything(), null, false)
            ->willReturn("### Result\n{\"status\":200,\"headers\":{\"content-type\":\"text/html\"},\"body\":\"ok\"}\n### Ran Playwright code\n");
        $clients = $this->createMock(ClientsInterface::class);
        $clients->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === 'playwright-webfetcher',
        );
        $clients->expects($this->once())->method('get')->with('playwright-webfetcher')->willReturn($client);

        $this->assertSame(
            ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => 'ok', 'engine' => 'playwright'],
            $this->fetcher($clients)->fetch('https://example.com/a'),
        );
    }

    public function testWrappedResultWithWindowsLineEndings(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('callTool')->willReturn("### Result\r\n{\"status\":200,\"body\":\"a\\r\\nb\"}\r\n### Details\r\n");
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturnCallback(static fn (string $id): bool => $id === 'playwright-webfetcher');
        $clients->method('get')->willReturn($client);

        $result = $this->fetcher($clients)->fetch('https://example.com/a');

        $this->assertSame("a\r\nb", $result['body']);
    }

    public function testRefererIsSeparatedFromFetchHeadersRegardlessOfCase(): void
    {
        $code = $this->script('/api', headers: ['REFERER' => 'https://example.com/', 'X-Page' => '2']);
        $this->assertStringContainsString('"headers":{"X-Page":"2"}', $code);
        $this->assertStringContainsString('"referer":"https:\/\/example.com\/"', $code);
        $this->assertStringContainsString('"document":false', $code);
    }

    public function testApiPathIsFetchedFromThePage(): void
    {
        $code = $this->script(
            '/api/v4/search_v3?q=1',
            'GET',
            ['Referer' => 'https://www.zhihu.com/search'],
            null,
            [WebFetcherInterface::ORIGIN => 'https://www.zhihu.com/'],
        );

        $this->assertStringContainsString('page2.evaluate', $code);
        $this->assertStringContainsString('AbortSignal.timeout(timeout)', $code);
        $this->assertStringContainsString('storageState:', $code);
        $this->assertStringContainsString('fresh.newPage()', $code);
        $this->assertStringNotContainsString('browserType().launch', $code);
        $this->assertStringNotContainsString('request.fetch', $code);
        $this->assertStringContainsString('search_v3', $code);
    }

    public function testNonPositiveTimeoutUsesThirtySeconds(): void
    {
        $code = $this->script('https://example.com/a', 'GET', [], null, [
            WebFetcherInterface::TIMEOUT => 0,
        ]);

        $this->assertStringContainsString('"timeout":30000', $code);
        $this->assertStringContainsString('"document":true', $code);
        $this->assertStringContainsString('text/html', $code);
        $this->assertStringContainsString('await response.text()', $code);
        $this->assertStringContainsString('await page2.content()', $code);
    }

    public function testPositiveTimeoutIsKept(): void
    {
        $code = $this->script('https://example.com/a', 'POST', [], '{}', [
            WebFetcherInterface::TIMEOUT => 0.5,
        ]);

        $this->assertStringContainsString('"timeout":500', $code);
        $this->assertStringContainsString('"document":false', $code);
    }

    public function testToolErrorIncludesTheUrl(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('callTool')->willReturn(['error' => 'navigation timeout']);
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturn($client);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Playwright fetch failed for "https://example.com/a": navigation timeout');
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    public function testUnreadableResultIsRejected(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('callTool')->willReturn("### Result\n{\"status\":200,\"body\":1}\n");
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturn($client);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Playwright fetch failed for "https://example.com/a": unreadable result');
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    public function testOpenHeadedBrowserSyncsStateBeforeFetch(): void
    {
        $stateFile = tempnam(sys_get_temp_dir(), 'switon-state-');
        $this->assertIsString($stateFile);
        file_put_contents($stateFile, '{"cookies":[{"name":"z_c0","value":"token"}],"origins":[]}');

        $fetchCode = null;
        $fetch = $this->createMock(ClientInterface::class);
        $fetch->expects($this->once())
            ->method('callTool')
            ->with('browser_run_code_unsafe', $this->anything(), null, false)
            ->willReturnCallback(function (string $name, array $arguments) use (&$fetchCode): string {
                $fetchCode = $arguments['code'] ?? '';

                return "### Result\n{\"status\":200,\"headers\":{},\"body\":\"ok\"}\n";
            });
        $headed = $this->createMock(ClientInterface::class);
        $headed->expects($this->once())
            ->method('callTool')
            ->with(
                'browser_run_code_unsafe',
                $this->callback(function (array $arguments) use ($stateFile): bool {
                    $code = $arguments['code'] ?? '';

                    return is_string($code)
                        && str_contains($code, 'context.addCookies(sessions)')
                        && str_contains($code, 'storageState')
                        && str_contains($code, (string) json_encode($stateFile));
                }),
                null,
                false,
            )
            ->willReturn('1');
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturnCallback(
            static fn (string $id): ClientInterface => $id === 'playwright' ? $headed : $fetch,
        );

        $this->assertSame(
            ['status' => 200, 'headers' => [], 'body' => 'ok', 'engine' => 'playwright'],
            $this->fetcher($clients, true, $stateFile)->fetch('https://example.com/a'),
        );
        $this->assertIsString($fetchCode);
        $this->assertStringContainsString('z_c0', $fetchCode);
        unlink($stateFile);
    }

    #[TestWith([['error' => 'export failed']])]
    #[TestWith([['error' => 'cancelled', 'cancelled' => true]])]
    public function testFailedSyncStopsBeforeBackgroundFetch(array $failure): void
    {
        $headed = $this->createMock(ClientInterface::class);
        $headed->expects($this->once())->method('callTool')->willReturn($failure);
        $background = $this->createMock(ClientInterface::class);
        $background->expects($this->never())->method('callTool');
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturnCallback(
            static fn (string $id): ClientInterface => $id === 'playwright' ? $headed : $background,
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('state');
        $this->fetcher($clients, true)->fetch('https://example.com/');
    }

    public function testCancelledFetchSkipsServerSetup(): void
    {
        $clients = $this->createMock(ClientsInterface::class);
        $clients->expects($this->never())->method('has');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('cancelled');
        $this->fetcher($clients)->fetch('https://example.com/', options: [
            WebFetcherInterface::SHOULD_ABORT => static fn (): bool => true,
        ]);
    }

    public function testMissingServerTellsHowToAddIt(): void
    {
        $clients = $this->createMock(ClientsInterface::class);
        $clients->expects($this->exactly(2))->method('has')->willReturn(false);
        $clients->expects($this->never())->method('add');
        $clients->expects($this->never())->method('get');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage(
            'MCP server "playwright-webfetcher" is not registered. Add a headed `playwright` server to ~/.switon/mcp.yml; a headless copy is added when playwright-webfetcher is missing.',
        );
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    public function testFetchCopiesTheHeadedServersParameters(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('callTool')->willReturn("### Result\n{\"status\":200,\"headers\":{},\"body\":\"ok\"}\n");
        $headed = $this->createMock(ClientInterface::class);
        $headed->expects($this->once())->method('serverParameters')->willReturn([
            'command' => 'node',
            'cwd' => '/tmp/demo',
            'args' => [
                'server.js',
                '--user-data-dir', '/tmp/profile',
                '--storage-state=old.json',
                '--storage-state', 'another.json',
                '--isolated',
                '--headless',
                '--proxy-server=http://127.0.0.1:9',
            ],
            'env' => ['PLAYWRIGHT_BROWSERS_PATH' => '0'],
            'readTimeout' => 120,
        ]);
        $clients = $this->createMock(ClientsInterface::class);
        $clients->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === 'playwright',
        );
        $clients->expects($this->exactly(2))->method('get')->willReturnCallback(
            static function (string $id) use ($headed, $client): ClientInterface {
                return $id === 'playwright' ? $headed : $client;
            },
        );
        $clients->expects($this->once())->method('add')->with(
            'playwright-webfetcher',
            $this->callback(function (array $entry): bool {
                return $entry['command'] === 'node'
                    && $entry['cwd'] === '/tmp/demo'
                    && $entry['env'] === ['PLAYWRIGHT_BROWSERS_PATH' => '0']
                    && $entry['args'] === [
                        'server.js', '--proxy-server=http://127.0.0.1:9', '--headless', '--isolated',
                        '--storage-state=' . sys_get_temp_dir() . '/switon-webfetcher-no-state.json',
                    ]
                    && $entry['readTimeout'] === 120;
            }),
        );

        $fetched = $this->fetcher($clients)->fetch('https://example.com/a');
        self::assertSame(200, $fetched['status']);
    }

    public function testHeadedServerWithoutACommandIsNotCopied(): void
    {
        $headed = $this->createMock(ClientInterface::class);
        $headed->expects($this->once())->method('serverParameters')->willReturn([
            'url' => 'http://127.0.0.1:9/mcp',
        ]);
        $clients = $this->createMock(ClientsInterface::class);
        $clients->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === 'playwright',
        );
        $clients->expects($this->once())->method('get')->with('playwright')->willReturn($headed);
        $clients->expects($this->never())->method('add');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('MCP server "playwright-webfetcher" is not registered.');
        $this->fetcher($clients)->fetch('https://example.com/a');
    }

    public function testHeadedBrowserOpenFollowsTheProfileUserDataDir(): void
    {
        $dir = sys_get_temp_dir() . '/switon-profile-' . uniqid('', true);
        mkdir($dir);
        symlink(sys_get_temp_dir(), $dir . '/SingletonLock');
        try {
            $open = $this->profileFetcher([
                'command' => 'playwright-mcp',
                'args' => ['--user-data-dir=' . $dir],
            ]);
            $split = $this->profileFetcher(['args' => ['--user-data-dir', $dir]]);
            self::assertTrue($split->open());
            $closed = $this->profileFetcher([
                'command' => 'playwright-mcp',
                'args' => ['--isolated'],
            ]);

            self::assertTrue($open->open());
            self::assertFalse($closed->open());
            unlink($dir . '/SingletonLock');
            self::assertFalse($open->open());
            touch($dir . '/lockfile');
            self::assertTrue($open->open());
        } finally {
            @unlink($dir . '/SingletonLock');
            @unlink($dir . '/lockfile');
            @rmdir($dir);
        }
    }

    /** @param array<string, mixed> $options */
    private function script(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): string {
        $code = null;
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('callTool')
            ->with(
                'browser_run_code_unsafe',
                $this->callback(function (array $arguments) use (&$code): bool {
                    $code = $arguments['code'] ?? null;

                    return is_string($code);
                }),
                null,
                false,
            )
            ->willReturn("### Result\n{\"status\":200,\"headers\":{},\"body\":\"ok\"}\n");
        $clients = $this->createMock(ClientsInterface::class);
        $clients->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === 'playwright-webfetcher',
        );
        $clients->expects($this->once())->method('get')->with('playwright-webfetcher')->willReturn($client);

        $this->fetcher($clients)->fetch($url, $method, $headers, $body, $options);
        $this->assertIsString($code);

        return $code;
    }

    /** @param array<string, mixed> $parameters */
    private function profileFetcher(array $parameters): McpWebFetcher
    {
        $headed = $this->createStub(ClientInterface::class);
        $headed->method('serverParameters')->willReturn($parameters);
        $clients = $this->createStub(ClientsInterface::class);
        $clients->method('has')->willReturn(true);
        $clients->method('get')->willReturn($headed);

        return new class ($clients) extends McpWebFetcher {
            public function __construct(ClientsInterface $clients)
            {
                $this->clients = $clients;
            }

            public function open(): bool
            {
                $this->ensureServer();

                return $this->headedBrowserOpen();
            }
        };
    }

    private function fetcher(ClientsInterface $clients, bool $owned = false, string $stateFile = ''): McpWebFetcher
    {
        return new class ($clients, $owned, $stateFile) extends McpWebFetcher {
            public function __construct(
                ClientsInterface $clients,
                private readonly bool $owned,
                string $stateFile,
            ) {
                $this->clients = $clients;
                $this->stateFile = $stateFile !== ''
                    ? $stateFile
                    : sys_get_temp_dir() . '/switon-webfetcher-no-state.json';
            }

            protected function headedBrowserOpen(): bool
            {
                return $this->owned;
            }
        };
    }
}
