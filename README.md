# Switon WebFetcher Package

[![WebFetcher CI](https://img.shields.io/github/actions/workflow/status/switon-php/webfetcher/ci.yml?branch=main&label=WebFetcher%20CI)](https://github.com/switon-php/webfetcher/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

Read a catalog after JavaScript renders the products, or query the catalog API from a browser page. Your service makes one `fetch()` call with either Chrome or Playwright.

## Highlights

- Wait for a CSS selector before reading a document.
- Use a site’s own page as the starting point for an API request.
- Inspect the HTTP status, headers, body and browser driver together.

## Installation

For Chrome, install the adapter and its CDP driver.

```bash
composer require switon/webfetcher switon/cdp
```

For Playwright, see [driver selection](docs/README.md#driver).

## Quick Start

Inject the fetcher into a Switon service. Replace `article.product` with a selector from the page you read.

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

On a successful product page, `$response['body']` contains rendered HTML. Check `$response['status']` and the expected content before extracting records.

## Documentation

- [Guide](docs/README.md) — When does a request navigate to a page or run inside it?
- [Design](docs/design.md) — What happens to login state when the browser changes?
- [FAQ](docs/faq.md) — Why did a request return HTML, a sign-in page or an empty result?

## License

MIT.
