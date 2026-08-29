# Design Rationale {#design-rationale}

`switon/webfetcher` keeps browser fetch behind one interface so application code does not choose the engine.

## See also {#see-also}

- [WebFetcher Package](README.md) — usage and the public contract
- [FAQ](faq.md#webfetcher-faq) — driver choice and failed fetches

---

## Core Problem {#core-problem}

Page reads were splitting across call sites.

- One caller opened Chrome directly.
- Another pasted a Playwright script.
- A third used curl and then failed on a page that only renders in a browser.

The framework needs one fetch boundary for a raw browser response.

## Primary Goal {#primary-goal}

`switon/webfetcher` standardizes `Switon\Core\WebFetcherInterface` first, then binds one engine.

- **Benefit:** callers name the fetch without depending on Chrome or Playwright.
- **Benefit:** Chrome remains the default when `switon/cdp` is installed.
- **Cost:** Playwright is a fallback that needs an MCP server entry, not a second public API.

## Core Choice {#core-choice}

The provider selects the engine once.

- **Chrome** handles the call when `switon/cdp` is installed.
- **Playwright** handles it otherwise, through the headless id `{profile}-webfetcher` (`playwright-webfetcher` when the profile is `playwright`). That profile is copied in memory when the derived id is absent.
- **A bare GET** is a document read. On the Playwright path, HTML is the rendered DOM and every other content type is the response body. Any other call runs from `origin`, or from `about:blank`.

That keeps the call site on `fetch()` and leaves engine setup in package installation.

## Trade-Off {#trade-off}

The package does not absorb curl.

- **Benefit:** proxy, user agent, and non-browser HTTP stay on `Switon\HttpClient\HttpClientInterface`.
- **Benefit:** a missing browser stack fails at injection instead of silently downgrading to curl.
- **Cost:** an app that has neither `switon/cdp` nor `switon/mcp-client` has no `Switon\Core\WebFetcherInterface` binding.

## Deliberate Simplicity {#deliberate-simplicity}

One call returns one response.

- **Options** are the four keys on `Switon\Core\WebFetcherInterface`: `origin`, `ready`, `timeout`, and `should_abort`.
- **Login state** stays in the headed Playwright profile. A fetch saves `storageState` while that browser is open, and the headless `playwright-webfetcher` server reads the file.
- **The next step** for a missing Playwright server is to add the headed profile entry. The headless copy is not a second fetch API and is not written into `mcp.yml`.
