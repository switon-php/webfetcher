# WebFetcher Package {#webfetcher-package}

`switon/webfetcher` fetches one raw browser response through `Switon\Core\WebFetcherInterface`. Choose it when the call needs a rendered page, site cookies, or a browser `fetch`, and the caller should not depend on Chrome or Playwright. Plain HTTP stays on `Switon\HttpClient\HttpClientInterface`.

**Key features:**

- **One response:** `status`, `headers`, and `body`. Browser engines also set `engine` to `cdp` or `playwright`.
- **Chrome first:** `switon/cdp` selects headless Chrome.
- **Playwright otherwise:** `switon/mcp-client` calls `browser_run_code_unsafe` on the headless MCP server `playwright-webfetcher`.
- **Call options:** `origin` carries a site's cookies, `ready` waits for a rendered selector, `timeout` and `should_abort` bound the call.

## Installation {#installation}

**Requirements:** PHP 8.3+, and either `switon/cdp` or `switon/mcp-client`.

```bash
composer require switon/webfetcher
```

With Chrome installed, the provider binds `Switon\WebFetcher\CdpWebFetcher`. Without it, and with `switon/mcp-client`, the provider binds `Switon\WebFetcher\McpWebFetcher`. `$server` defaults to `playwright`, and the headless id is that name plus `-webfetcher`. A fetch that finds that id missing copies the headed client's `command`, `env`, and `readTimeout`, then its other args after `--headless`, `--isolated`, and `--storage-state=~/.switon/playwright/webfetcher.json`. `--user-data-dir` stays on the headed profile. The copy stays in memory and is not written to `mcp.yml`. The next fetch adds it again after `discover()` drops it. An open headed browser is that profile's `--user-data-dir` `SingletonLock` symlink, or its `lockfile` on Windows.

## Quick Start {#quick-start}

Inject `Switon\Core\WebFetcherInterface` and read the body.

```php
use Switon\Core\Attribute\Autowired;
use Switon\Core\WebFetcherInterface;

class PageReader
{
    #[Autowired] protected WebFetcherInterface $webFetcher;

    public function html(string $url): string
    {
        return $this->webFetcher->fetch($url)['body'];
    }
}
```

A bare `GET` with no headers, body, or `origin` reads the document. Pass `origin` when `$url` is an API on that site. See [Call shape](#call-shape).

## Core Concepts {#core-concepts}

### Driver {#driver}

The provider picks one implementation at registration.

- `switon/cdp` is installed: headless Chrome.
- It is not, and `switon/mcp-client` is installed: Playwright through the MCP server id `playwright-webfetcher`.
- Neither is installed: `Switon\Core\WebFetcherInterface` stays unbound.

Chrome is preferred when both packages are installed. The Playwright server id is `{profile}-webfetcher`, so the default profile `playwright` yields `playwright-webfetcher`.

### Call shape {#call-shape}

`fetch($url, $method, $headers, $body, $options)` returns one response. `$headers` go with the request. A `Referer` applies to this call only. `$body` is the payload for `POST`, `PUT`, and `PATCH`.

A bare `GET` with no headers, body, or `origin` opens the URL as a document. On the Playwright path, HTML and a response with no content type come back as the rendered DOM. Any other type comes back as the response body, so markdown, plain text, and JSON are the bytes the server sent. Any other call opens `origin` when it is set, otherwise `about:blank`, then issues the request from that page. `ready` waits for a CSS selector before a document is captured. It does not apply to the in-page request.

`timeout` is a number of seconds. On the Playwright path, a missing or non-positive value is 30 seconds, and that budget covers navigation, the ready selector, and the in-page request. `should_abort` is polled while the call runs; `true` abandons it.

### Playwright login {#playwright-login}

`playwright` stays headed and keeps the login profile. `playwright-webfetcher` is the headless copy: `--isolated`, so it does not open that profile, plus the storage-state file. When that browser is already open, a fetch asks it over MCP to write session cookies back with a ten-year expiry and save `storageState` to `~/.switon/playwright/webfetcher.json`, leaving the window open. A closed window is not started. The headless browser then reads that file. The next search reads the same file when the window is closed.

A `playwright-webfetcher` entry already in the file is used as written. With no `playwright` command to copy, the error tells you to add that headed server.

## Keep in Mind {#keep-in-mind}

- Install `switon/cdp` or `switon/mcp-client`. The interface is not bound when both are absent.
- A same-site API needs `origin`. A bare `GET` of that URL is a document read.
- Curl, proxy, and user agent belong to `Switon\HttpClient\HttpClientInterface`, not this package.

## Next {#next}

- **To debug driver choice and failed fetches:** [FAQ](faq.md#webfetcher-faq)
- **To understand the trade-offs:** [Design Rationale](design.md#design-rationale)
