# Design Rationale {#design-rationale}

A person signs in once, reads a page and closes the window. A later background task may need the same account even though the original tab no longer exists. The important distinction is which state belongs to the tab, the browser profile and the website.

## See also {#see-also}

- [Guide](README.md#call-shape) — Choose document navigation or an in-page request.
- [FAQ](faq.md#persistent-profile) — Diagnose a login that did not carry over.

## Why offer two kinds of browser reads? {#core-problem}

A product list may appear only after a script updates the DOM. A catalog API can return the same data as JSON, but expect a request from the site. Reading the DOM solves the first problem. Running a request from an origin page solves the second.

## What does the interface standardize? {#primary-goal}

Callers describe one request and receive a status, headers and a body. The driver owns the temporary page. The application chooses how to interpret the response. Search can extract article text while an API client can decode JSON.

The installed package determines the driver. Switching drivers on failure could silently change the active account or the representation of the body. A failed call therefore stays with its original driver.

## Why preserve state across browser changes? {#core-choice}

Closing a page and ending a login are different events. A background task should be able to finish its work and release its page without requiring a person to sign in for every subsequent read.

| Lifetime | What survives |
| --- | --- |
| One fetch | The driver closes its temporary page after the operation. Playwright also closes the fresh context. |
| Browser profile or saved state | CDP relies on the selected Chrome profile. Playwright initializes each background context from a saved copy of the interactive state. |
| Website session | The site decides whether the account is still signed in. It can expire or revoke a session independently of local persistence. |

A browser normally treats session cookies as temporary. Switching browser instances can therefore lose a login even when the website would still accept it. The current Playwright adapter changes the expiry of session cookies in the open profile to ten years before saving state. This changes the visible profile too. The requested expiry is a local retention policy, **not a promise of ten years of access**.

## What does persistence cost? {#trade-off}

The saved copy can outlive a window or lag behind a login change. When the visible browser reports an export error, the current fetch stops. The previous copy can remain on disk and a later fetch with the window closed can still use it. The adapter does not save changes from each temporary context back into the visible browser.

Treat stored state as account data. Keep profiles and state files separate for independent users. Browser state can also appear in MCP tool arguments, so logging complete calls can expose sensitive data.
