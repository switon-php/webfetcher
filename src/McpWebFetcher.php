<?php

declare(strict_types=1);

namespace Switon\WebFetcher;

use Switon\Core\Attribute\AiEntry;
use Switon\Core\Attribute\Autowired;
use Switon\Core\Path;
use Switon\Core\WebFetcherInterface;
use Switon\McpClient\ClientsInterface;

use function array_key_exists;
use function array_values;
use function dirname;
use function file_get_contents;
use function is_array;
use function is_callable;
use function is_dir;
use function is_file;
use function is_float;
use function is_int;
use function is_link;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strpos;
use function strtoupper;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Browser reads through Playwright MCP. Each call owns a temporary context and page.
 *
 * Guidance: the context starts with saved browser state. Its changes are discarded
 * when the call ends. The site's session can expire independently of the local copy.
 *
 * Road-signs:
 * - browser fetch contract: WebFetcherInterface
 * - MCP server registry and tool calls: ClientsInterface / ClientInterface
 * - Chrome driver: CdpWebFetcher
 * - readable page content: WebFetchInterface
 *
 * @see \Switon\Core\WebFetcherInterface
 * @see \Switon\McpClient\ClientsInterface
 * @see \Switon\McpClient\ClientInterface
 * @see \Switon\WebFetcher\CdpWebFetcher
 * @see \Switon\Search\WebFetchInterface
 */
#[AiEntry('playwright-fetch', 'mcp-fetch')]
class McpWebFetcher implements WebFetcherInterface
{
    #[Autowired] protected ClientsInterface $clients;

    /** Headed server that keeps the login profile. The headless id is this name plus `-webfetcher`. */
    #[Autowired] protected string $server = 'playwright';

    /** Headed profile directory from `--user-data-dir`. Empty when that server has none. */
    protected string $profileDir = '';

    /** Empty uses `~/.switon/playwright/webfetcher.json`. */
    #[Autowired] protected string $stateFile = '';

    /**
     * Navigation and the selector wait or API request each receive the configured timeout.
     * The browser returns decoded text alongside the original response headers.
     * The MCP arguments can contain private browser state. Avoid recording them verbatim.
     *
     * @return array{status: int, headers: array<string, string>, body: string, engine: 'playwright'}
     *
     * @throws Exception If the client cannot be derived or the tool reports an error or unreadable response.
     */
    public function fetch(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): array {
        $shouldAbort = $options[WebFetcherInterface::SHOULD_ABORT] ?? null;
        $shouldAbort = is_callable($shouldAbort) ? $shouldAbort : null;
        if ($shouldAbort !== null && $shouldAbort()) {
            Exception::raise('Playwright fetch cancelled.');
        }

        $this->ensureServer();
        $this->syncState($shouldAbort);
        if ($shouldAbort !== null && $shouldAbort()) {
            Exception::raise('Playwright fetch cancelled.');
        }

        $code = $this->code($url, $method, $headers, $body, $options);
        $result = $this->call($code, $shouldAbort);
        if (is_array($result) && isset($result['error'])) {
            $error = is_string($result['error']) ? $result['error'] : 'fetch failed';
            Exception::raise('Playwright fetch failed for "{url}": {error}', ['url' => $url, 'error' => $error]);
        }
        if (!is_string($result)) {
            Exception::raise('Playwright fetch failed for "{url}": {error}', ['url' => $url, 'error' => 'empty result']);
        }

        $decoded = $this->decode($result);
        $status = is_array($decoded) ? ($decoded['status'] ?? null) : null;
        $body = is_array($decoded) ? ($decoded['body'] ?? null) : null;
        if (!is_array($decoded) || !is_numeric($status) || !is_string($body)) {
            Exception::raise('Playwright fetch failed for "{url}": {error}', ['url' => $url, 'error' => 'unreadable result']);
        }

        $responseHeaders = [];
        if (is_array($decoded['headers'] ?? null)) {
            foreach ($decoded['headers'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $responseHeaders[$name] = $value;
                }
            }
        }

        return [
            'status' => (int) $status,
            'headers' => $responseHeaders,
            'body' => $body,
            'engine' => 'playwright',
        ];
    }

    protected function call(string $code, ?callable $shouldAbort): mixed
    {
        return $this->clients->get($this->headless())->callTool(
            'browser_run_code_unsafe',
            ['code' => $code],
            $shouldAbort,
            false,
        );
    }

    /**
     * A closed profile can reuse saved state. A failed refresh must stop the call
     * before the background browser can act under an earlier account.
     */
    protected function syncState(?callable $shouldAbort): void
    {
        if (!$this->headedBrowserOpen() || !$this->clients->has($this->server)) {
            return;
        }

        $dir = dirname($this->stateFile());
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            Exception::raise('Cannot create the Playwright state directory.');
        }

        $result = $this->clients->get($this->server)->callTool(
            'browser_run_code_unsafe',
            ['code' => $this->syncStateCode($this->stateFile())],
            $shouldAbort,
            false,
        );
        if (is_array($result) && ($result['cancelled'] ?? false) === true) {
            Exception::raise('Playwright state refresh cancelled.');
        }
        if (is_array($result) && array_key_exists('error', $result)) {
            Exception::raise('Playwright state refresh failed.');
        }
    }

    /**
     * True when the profile's `--user-data-dir` already has a browser.
     *
     * Linux and macOS leave a `SingletonLock` symlink. Windows leaves a `lockfile`
     * that disappears when the process exits. Searching does not launch a browser.
     */
    protected function headedBrowserOpen(): bool
    {
        if ($this->profileDir === '') {
            return false;
        }

        return is_link($this->profileDir . '/SingletonLock') || is_file($this->profileDir . '/lockfile');
    }

    /** Headless catalog id derived from {@see $server}. */
    protected function headless(): string
    {
        return $this->server . '-webfetcher';
    }

    protected function profileDirectory(mixed $source): string
    {
        if (!is_array($source) || !is_array($source['args'] ?? null)) {
            return '';
        }
        foreach ($source['args'] as $index => $arg) {
            if ($arg === '--user-data-dir') {
                $dir = $source['args'][$index + 1] ?? '';
            } elseif (is_string($arg) && str_starts_with($arg, '--user-data-dir=')) {
                $dir = substr($arg, strlen('--user-data-dir='));
            } else {
                continue;
            }
            if (!is_string($dir) || $dir === '') {
                return '';
            }
            $dir = Path::tilde($dir);
            if (!Path::isAbsolute($dir) && is_string($source['cwd'] ?? null) && $source['cwd'] !== '') {
                $dir = $source['cwd'] . '/' . $dir;
            }

            return Path::absolute($dir);
        }

        return '';
    }

    /**
     * Keep a launchable server definition in memory without sharing the interactive profile directory.
     *
     * @param array<string, mixed> $parameters
     *
     * @return array{command: string, args: list<string>, cwd?: string, env?: array<array-key, mixed>, readTimeout?: int|float}|null
     */
    protected function derivedFrom(array $parameters): ?array
    {
        $command = $parameters['command'] ?? null;
        if (!is_string($command) || $command === '') {
            return null;
        }

        // Keep launcher arguments (e.g. node server.js) ahead of Playwright options.
        $args = [];
        $skipValue = false;
        foreach (is_array($parameters['args'] ?? null) ? $parameters['args'] : [] as $arg) {
            if ($skipValue || !is_string($arg)) {
                $skipValue = false;
                continue;
            }
            if ($arg === '--user-data-dir' || $arg === '--storage-state') {
                $skipValue = true;
                continue;
            }
            if (str_starts_with($arg, '--user-data-dir=') || str_starts_with($arg, '--storage-state=')
                || $arg === '--headless' || $arg === '--isolated') {
                continue;
            }
            $args[] = $arg;
        }
        $args[] = '--headless';
        $args[] = '--isolated';
        $args[] = '--storage-state=' . $this->stateFile();
        $entry = ['command' => $command, 'args' => $args];
        if (is_string($parameters['cwd'] ?? null) && $parameters['cwd'] !== '') {
            $entry['cwd'] = $parameters['cwd'];
        }
        if (isset($parameters['env']) && is_array($parameters['env']) && $parameters['env'] !== []) {
            $entry['env'] = $parameters['env'];
        }
        if (isset($parameters['readTimeout']) && is_numeric($parameters['readTimeout'])) {
            $entry['readTimeout'] = $parameters['readTimeout'] + 0;
        }

        return $entry;
    }

    protected function ensureServer(): void
    {
        $headless = $this->headless();
        $missing = !$this->clients->has($headless);
        if (!$this->clients->has($this->server)) {
            if ($missing) {
                $this->missingServer($headless);
            }

            return;
        }
        $parameters = $this->clients->get($this->server)->serverParameters();
        $this->profileDir = $this->profileDirectory($parameters);
        if (!$missing) {
            return;
        }
        $entry = $this->derivedFrom($parameters);
        if ($entry === null) {
            $this->missingServer($headless);
        }
        $this->clients->add($headless, $entry);
    }

    protected function missingServer(string $headless): never
    {
        Exception::raise(
            'MCP server "{headless}" is not registered. Add a headed `{server}` server to ~/.switon/mcp.yml; a headless copy is added when {headless} is missing.',
            ['headless' => $headless, 'server' => $this->server],
        );
    }

    protected function stateFile(): string
    {
        if ($this->stateFile !== '') {
            return $this->stateFile;
        }

        return Path::absolute('~/.switon/playwright/webfetcher.json');
    }

    /** @return array{cookies: list<mixed>, origins: list<mixed>} */
    protected function storageState(): array
    {
        $empty = ['cookies' => [], 'origins' => []];
        $file = $this->stateFile();
        if (!is_file($file)) {
            return $empty;
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded)) {
            return $empty;
        }

        return [
            'cookies' => is_array($decoded['cookies'] ?? null) ? array_values($decoded['cookies']) : [],
            'origins' => is_array($decoded['origins'] ?? null) ? array_values($decoded['origins']) : [],
        ];
    }

    /** @return array<string, mixed>|null */
    protected function decode(string $result): ?array
    {
        $result = str_replace("\r\n", "\n", $result);
        $payload = $result;
        $start = strpos($result, "### Result\n");
        if ($start !== false) {
            $start += strlen("### Result\n");
            $end = strpos($result, "\n### ", $start);
            $payload = $end === false ? substr($result, $start) : substr($result, $start, $end - $start);
        }
        $decoded = json_decode(trim($payload), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $options
     */
    protected function code(
        string $url,
        string $method,
        array $headers,
        ?string $body,
        array $options,
    ): string {
        $origin = is_string($options[WebFetcherInterface::ORIGIN] ?? null)
            ? trim($options[WebFetcherInterface::ORIGIN])
            : '';
        $ready = is_string($options[WebFetcherInterface::READY] ?? null)
            ? trim($options[WebFetcherInterface::READY])
            : '';
        $timeout = $options[WebFetcherInterface::TIMEOUT] ?? null;
        $timeout = (is_int($timeout) || is_float($timeout)) && $timeout > 0 ? (float) $timeout : 30.0;
        $document = $origin === '' && strtoupper($method) === 'GET' && $body === null && $headers === [];
        $referer = '';
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Referer') === 0) {
                $referer = $value;
                unset($headers[$name]);
            }
        }
        $request = json_encode([
            'referer' => $referer,
            'url' => $url,
            'method' => $method,
            'headers' => $headers,
            'body' => $body,
            'origin' => $origin,
            'ready' => $ready,
            'timeout' => $timeout * 1000,
            'document' => $document,
        ], JSON_THROW_ON_ERROR);

        $state = json_encode($this->storageState(), JSON_THROW_ON_ERROR);

        return <<<JS
        async (page) => {
            const request = {$request};
            const browser = page.context().browser();
            if (!browser) {
                throw new Error('Playwright fetch needs a headless browser to open a fresh context.');
            }
            const fresh = await browser.newContext({ storageState: {$state} });
            try {
                const page2 = await fresh.newPage();
                try {
                    if (request.document) {
                        const response = await page2.goto(request.url, { timeout: request.timeout, waitUntil: 'domcontentloaded' });
                        if (request.ready) {
                            await page2.waitForSelector(request.ready, { timeout: request.timeout });
                        }
                        const headers = response ? response.headers() : {};
                        const mime = String(headers['content-type'] || '').split(';')[0].trim().toLowerCase();
                        const html = mime === '' || mime === 'text/html' || mime === 'application/xhtml+xml';
                        return {
                            status: response ? response.status() : 0,
                            headers,
                            body: !response || html ? await page2.content() : await response.text(),
                        };
                    }
                    await page2.goto(request.origin || 'about:blank', { timeout: request.timeout, waitUntil: 'domcontentloaded' });
                    if (request.referer) {
                        await page2.setExtraHTTPHeaders({ Referer: request.referer });
                    }
                    return await page2.evaluate(async ({ url, method, headers, body, timeout }) => {
                        const response = await fetch(url, {
                            method,
                            headers,
                            body: body == null ? undefined : body,
                            credentials: 'include',
                            signal: AbortSignal.timeout(timeout),
                        });
                        const out = {};
                        response.headers.forEach((value, name) => { out[name] = value; });
                        return { status: response.status, headers: out, body: await response.text() };
                    }, {
                        url: request.url,
                        method: request.method,
                        headers: request.headers,
                        body: request.body,
                        timeout: request.timeout,
                    });
                } finally {
                    await page2.close();
                }
            } finally {
                await fresh.close();
            }
        }
        JS;
    }

    protected function syncStateCode(string $path): string
    {
        $pathJson = json_encode($path, JSON_THROW_ON_ERROR);
        $promote = $this->promoteSessions();

        return <<<JS
        async (page) => {
            await ({$promote})(page);
            await page.context().storageState({ path: {$pathJson} });
            return {$pathJson};
        }
        JS;
    }

    /**
     * Preserve local login continuity across browser restarts. This changes the open
     * profile before export and cannot extend the website's own session lifetime.
     */
    protected function promoteSessions(): string
    {
        return <<<'JS'
        async (page) => {
            const context = page.context();
            const expires = Math.floor(Date.now() / 1000) + 10 * 365 * 24 * 60 * 60;
            const sessions = (await context.cookies()).flatMap((cookie) => {
                if (cookie.expires && cookie.expires > 0) {
                    return [];
                }
                const promoted = {
                    name: cookie.name,
                    value: cookie.value,
                    domain: cookie.domain,
                    path: cookie.path,
                    expires,
                    httpOnly: cookie.httpOnly,
                    secure: cookie.secure,
                    sameSite: cookie.sameSite,
                };
                if (cookie.partitionKey) {
                    promoted.partitionKey = cookie.partitionKey;
                }
                return [promoted];
            });
            if (sessions.length) {
                await context.addCookies(sessions);
            }
            return sessions.length;
        }
        JS;
    }
}
