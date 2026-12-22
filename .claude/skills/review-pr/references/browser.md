# Browser

## claude-in-chrome

- `javascript_tool` blocks results containing `?`, `=` or `&`: strip them.
- Click by `find` ref; re-`find` before each `form_input`. A below-fold click may only scroll. Login no-ops: press Return, else set `#user_login`/`#user_pass` and call `loginform.submit()`.
- Never click a `window.confirm()` button (the event modal's Cancel after edits): submit directly. Editor and Customizer tabs with unsaved state block `navigate` and hang `tabs_close_mcp`: use fresh tabs. A page's `beforeunload` guard: override `Event.prototype.preventDefault` and make `BeforeUnloadEvent.prototype.returnValue` a no-op setter.
- XSS probes never `alert()`: `onerror="document.body.dataset.xss=1;console.log('XSS-FIRED')"`, then read the dataset and console (check timestamps). Focus payloads need a real click.
- Budgets edit screens (payments, reimbursements) and the Reports forms: ref clicks on Update / "Show results" often send no POST (check the nginx log). Set the fields, append a hidden `wcb-update`, call `HTMLFormElement.prototype.submit.call(form)`; drive Reports with curl and a minted cookie (#2600, #2655).
- Block assets ship `?ver=1.0.0`: hard-reload after a rebuild.
- `filemtime()` versions collide across worktrees made in the same second: Chrome reuses the last PR's CSS. Check `cssRules` for the new selector, or re-fetch with `cache:'reload'` (#2668).
- MES and agreement edit screens (block editor + meta boxes): Save may send no request locally. Collect the `.metabox-base-form` and `.metabox-location-*` forms into one `FormData`, `fetch()` it to `/wp-admin/post.php`, and check the DB, not the response (#2668).
- WordCamp edit screen (classic editor): Update sends nothing locally (classic-editor `post.min.js` timestamp check fails). Append a hidden `save=Update` input and call `HTMLFormElement.prototype.submit.call(form)`; check the DB (#2670).
- "Your submission failed" is the PWA service worker hiding a failed POST; it also fakes 200 for wp-admin `fetch()` replays: replay with curl.
- Extension down: Playwright on the installed Chrome (`executablePath`, `addCookies`), or jsdom for a tracker's `admin.js` (strip scripts, eval WP's jQuery, stub `datepicker`/`autocomplete`/`window.wordCampPostType`, check the handler is bound and count jsdom errors).

## Layout

- `resize_window` may not apply: measure in a same-origin iframe (`max-width:none`; click real buttons via `contentDocument`). `min-width` counts a classic scrollbar: test the breakpoint plus 15px. Chrome serializes `calc((100% - 1280px) / 2)` as `calc(50% - 640px)`.
- A capped modal width clips `nowrap` rows on desktop: double the font size, check the last item (#2432).
- New `sizes` values vs group subsizes (300/480/768/1024w): 486px loads 768w at 1x (#2431).
- `word-break: auto-phrase` without `overflow-wrap` overflows: try `八王子ワードプレス勉強会` at card width (#2260).
- `position: sticky` sticks to the nearest scrolling ancestor: find it with `scrollHeight > clientHeight` (#2261).
- Badge fit: every badge and variant (QR or not), real-length names; children's `getBoundingClientRect().bottom` vs the badge's, lines via `Range.getClientRects()` (#2278). Badge CSS passes `esc_html()`, losing `>` and quotes: confirm with `getComputedStyle`.

## Output

- Block markup: `wp.blocks.parse()`, `isValid` on every inner block (it's lenient). Run new tests against pre-fix code: text-only assertions pass broken markup.
- QR codes: decode with `BarcodeDetector` (SVG drawn to a canvas).
- DomPDF breaks lines only at spaces and hyphens, and never splits a table row: render a long unbroken value (an address with commas, CJK) and a 30+ line one (#2608).
- One-page fit: headless Chrome `--print-to-pdf`; `gs -sDEVICE=png16m` to look, `txtwrite` for glyph order (RTL).
- Un-awaited refetches reorder lists: delay the first matching response in a wrapped `window.fetch`, then cancel and re-RSVP (#2456). Rebuild from the save response.

## Customizer

- Opening it on a camp whose theme is missing (Seattle, shinynew) switches it to `twentytwentyfour`.
- Coming Soon preview on a non-default port: `wp.customize.previewer.previewUrl.set()` with `?wccsp-preview`.
- Unsaved tabs leave `auto-draft` changesets: check saved state via WP-CLI or curl.
- `invalid_nonce` or "not allowed to customize": page and admin-ajax saw different sessions. Mint `logged_in` and `secure_auth` from one `WP_Session_Tokens::create()` token; log out a winning httponly cookie from the admin bar.
- Headless save: `$GLOBALS['wp_customize'] = new WP_Customize_Manager`, fire `customize_register`, `set_post_value()`, `save_changeset_post( array( 'status' => 'publish' ) )`. Without the global nothing saves.
- Clicks land nowhere when the screenshot frame and `innerWidth` differ (1439 vs 1649): compare them first, then `element.click()` from the JS tool (#2593).
