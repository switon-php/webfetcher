<?php

declare(strict_types=1);

namespace Switon\WebFetcher;

use Switon\Cdp\HeadlessChromeInterface;
use Switon\Core\Attribute\AiEntry;
use Switon\Core\Attribute\Autowired;
use Switon\Core\WebFetcherInterface;

/**
 * Fetch through headless Chrome.
 *
 * Bound when `switon/cdp` is installed. The profile and the page stay in that package.
 *
 * Road-signs:
 * - Chrome lifecycle: HeadlessChromeInterface
 * - document and API reads: PageInterface
 * - Playwright driver: McpWebFetcher
 *
 * @see \Switon\Cdp\HeadlessChromeInterface
 * @see \Switon\Cdp\PageInterface
 * @see \Switon\WebFetcher\McpWebFetcher
 */
#[AiEntry('cdp-fetch', 'chrome-fetch')]
class CdpWebFetcher implements WebFetcherInterface
{
    #[Autowired] protected HeadlessChromeInterface $chrome;

    /**
     * Chrome owns navigation, selector waits and page cleanup. A document read
     * can return rendered HTML even for a JSON URL. The body is browser-decoded text.
     *
     * @return array{status: int, headers: array<string, string>, body: string, engine: 'cdp'}
     *
     * @throws Exception If the selected Chrome service lacks the fetch contract.
     */
    public function fetch(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): array {
        $chrome = $this->chrome;
        if (!$chrome instanceof WebFetcherInterface) {
            Exception::raise('Headless Chrome does not implement web fetch.');
        }

        $result = $chrome->fetch($url, $method, $headers, $body, $options);
        $result['engine'] = 'cdp';

        return $result;
    }
}
