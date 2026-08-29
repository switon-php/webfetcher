# WebFetcher Package {#webfetcher-package}

Use `switon/webfetcher` when a page needs JavaScript or an API expects a browser session. The application chooses what to request. The installed driver handles the browser. Use `Switon\HttpClient\HttpClientInterface` for direct HTTP, or `switon/search` to extract readable text from HTML.

**Key features:**

- Read a rendered document after waiting for an element.
- Send an API request from a page on the same site.
- Inspect the response before deciding whether to parse it, retry or request sign-in.

## Installation {#installation}

Use PHP 8.3+ and install one driver with the package.

```bash
composer require switon/webfetcher switon/cdp
```

For Playwright instead, install `switon/webfetcher` with `switon/mcp-client` and configure a [Playwright MCP server](faq.md#add-playwright).

## Quick Start {#quick-start}

Suppose a catalog loads its products after the initial HTML arrives. Pass a selector for a product card, not the surrounding page shell.

```php
use Switon\Core\Attribute\Autowired;
use Switon\Core\WebFetcherInterface;

class CatalogReader
{
    #[Autowired] protected WebFetcherInterface $fetcher;

    public function page(string $url): array
    {
        return $this->fetcher->fetch($url, options: [
            WebFetcherInterface::READY => 'article.product',
            WebFetcherInterface::TIMEOUT => 10,
        ]);
    }
}
```

Call `page()` with the catalog URL. Both adapters return `status` (integer), `headers` (string map), `body` (string) and `engine` (`cdp` or `playwright`). Check the status and look for the expected content. A sign-in page can also return HTTP 200.

## Core Concepts {#core-concepts}

### Which driver runs? {#driver}

The provider chooses a binding for `Switon\Core\WebFetcherInterface` when it registers.

| Available packages | Binding |
| --- | --- |
| `switon/cdp`, with or without MCP | `Switon\WebFetcher\CdpWebFetcher` |
| Only `switon/mcp-client` among the two drivers | `Switon\WebFetcher\McpWebFetcher` |
| Neither | This package leaves the interface unbound |

The choice depends on PHP classes being available. It does not test whether Chrome can launch or retry a failed Chrome request through Playwright.

### Am I reading a document or calling an API? {#call-shape}

A `GET` with no headers, a `null` body and no `origin` opens the URL as a document. The `ready` selector applies only here. Adding even one header, providing a body, setting `origin` or changing the method switches to an in-page request.

| Request | Chrome via CDP | Playwright via MCP |
| --- | --- | --- |
| HTML document | Rendered DOM | Rendered DOM |
| JSON or plain-text document | Browser document, possibly an HTML wrapper | Response text for an explicit non-HTML content type |
| In-page request | Response text | Response text |

Playwright treats a missing document content type as HTML. Both drivers return browser-decoded text. The response headers may still name the original charset, so do not transcode the body again based on that header.

For an API, open the site first with `ORIGIN`. For example, inside the same service, given a site root in `$siteUrl` and a same-site endpoint in `$apiUrl`, use the following call.

```php
$response = $this->fetcher->fetch($apiUrl, options: [
    WebFetcherInterface::ORIGIN => $siteUrl,
]);
```

The browser runs the request from that page. Without `origin`, an in-page request starts from `about:blank`. Browser restrictions still apply. Inspect `status` before decoding `body`.

### What happens to a login? {#playwright-login}

**Chrome.** The visible and background CDP services use separate profiles by default. Signing in to one does not sign the other in. See [CDP browser profiles](https://github.com/switon-php/cdp/blob/main/docs/README.md#two-chromes).

**Playwright.** The visible browser owns the interactive login. Background calls use fresh, isolated contexts initialized from saved browser state. An open profile refreshes that state before the request. An explicit export error or cancellation stops the call. A closed profile leaves the last saved copy in use. A new context does not guarantee an anonymous request. See [login continuity and its limits](design.md#core-choice).

### How long can a call take? {#timing}

`TIMEOUT` is in seconds. A missing or non-positive value uses Chrome’s configured timeout or 30 seconds for Playwright. Navigation, selector waiting and API requests can each consume a separate timeout. The setting is not a wall-clock deadline for the entire call.

`SHOULD_ABORT` accepts a callback returning `true` to request cancellation. Drivers check it at different points. An operation already in progress can take time to stop.

## Keep in Mind {#keep-in-mind}

- An HTTP error can be a valid response. Driver failures can throw before a response exists.
- Keep browser profiles and saved state private to their owner. Exclude browser state and raw MCP arguments from logs and traces.

## Next {#next}

- [FAQ](faq.md#webfetcher-faq) — Diagnose driver selection, missing content and sign-in problems.
- [Design rationale](design.md#design-rationale) — Understand the browser and login lifetimes.
