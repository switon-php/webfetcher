# WebFetcher FAQ {#webfetcher-faq}

## Getting Started {#getting-started}

### Why did Chrome run when I configured Playwright? {#which-driver}

The provider checks for `switon/cdp` first. Installing a Playwright server does not override that choice. Check `engine` on a successful response and see [driver selection](README.md#driver).

### Why did a JSON URL return HTML? {#fetch-one-page}

A bare `GET` navigates to a document. Chrome may render JSON inside an HTML page. If you need the API response text, use an [in-page request](README.md#call-shape) with the site’s `origin`. A login or challenge page can also explain an unexpected response.

### Why did adding a header change the response? {#bare-get}

Even `Referer` makes the request run inside a page. The `ready` selector only applies to document navigation. Use [the call shape table](README.md#call-shape) to check the path.

## Playwright {#playwright}

### Which server must be configured? {#add-playwright}

The default visible server ID is `playwright`. The background ID is `playwright-webfetcher`. An existing background entry takes precedence. Otherwise the adapter derives an in-memory entry from the visible server’s command, arguments, working directory, environment and read timeout. A URL-only server has no command to copy.

The derived entry is not written to `~/.switon/mcp.yml`. After client discovery clears it, a later fetch can recreate it. The server must support `browser_run_code_unsafe`.

### Why does Node report a bad option? {#launcher-options}

Keep the launcher first, such as `node server.js`. The adapter appends Playwright options after the script or package name. It removes the visible profile and replaces any existing storage state. Both `--user-data-dir=/path` and `--user-data-dir /path` work, as do both forms of `--storage-state`.

### Why does the error mention a different ID? {#custom-server-id}

The `server` setting on `Switon\WebFetcher\McpWebFetcher` names the visible server. The background ID appends `-webfetcher`. An error naming `catalog-webfetcher` therefore refers to the background entry for `catalog`.

### Why did the account change or disappear between calls? {#persistent-profile}

Check the driver first. CDP and Playwright use independent state. For Playwright, the default saved copy is `~/.switon/playwright/webfetcher.json`. A missing or invalid copy gives the fresh context empty state. A reported export failure stops the call but can leave the previous copy in place for later use with the browser closed. The site can also invalidate a login. See [state lifetimes](design.md#core-choice).

### Why did Playwright report an unreadable result? {#unreadable-result}

Check the tool output for a JSON object with a numeric `status` and a string `body`. The adapter accepts plain JSON or a `### Result` section with LF or CRLF line endings.

## Behavior {#behavior}

### Why did the selector wait finish without the expected records? {#origin-and-ready}

CDP can reach the end of the wait and return the current document without a match. Playwright can raise a selector timeout. Check the returned document before treating an empty extraction as a valid empty list.

### Why did the request exceed the configured timeout? {#timeout}

The timeout can apply separately to navigation and the next operation. A ten-second navigation budget followed by a ten-second selector wait can take nearly twenty seconds plus startup and transport overhead. See [timing and cancellation](README.md#timing).

### Where do proxy and user agent settings belong? {#proxy-and-user-agent}

Configure the browser or its launcher for browser traffic. For ordinary curl requests use `Switon\HttpClient\HttpClientInterface`. The browser fetch options do not include per-call proxy or user agent settings.
