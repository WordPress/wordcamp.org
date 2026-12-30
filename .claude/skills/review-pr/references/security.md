# Security traps

## Probing

- A REST 403/400 can come before the permission check: a missing nonce (`admin-ajax.php?action=rest-nonce`) or arg validation. Send a full valid payload and look for `rest_forbidden`. `admin-post.php` nonces need the session: create them with `$_COOKIE[LOGGED_IN_COOKIE]` set to the minted cookie. A capability 403 shows the handler's message, not "link expired".
- The classic editor always posts `post_author`: remove `#post_author`, or use REST `author`.

## Input

- `add_query_arg()` doesn't encode: user text in a GET to a payment API injects parameters, and `#` truncates (#2312). Use `rawurlencode_deep()` or POST. Browser-supplied refund IDs need the gateway to confirm the order (#2311).
- `$_POST`-keyed capability grants fire on form-encoded REST too, under other names (`author`): replay against `/wp/v2/<rest_base>/<id>`. Re-reading core fields needs core's precedence and cast: `post_author_override` only when `! empty()`, `(int)`.
- MySQL `_ci` collations fold case, PHP doesn't; `GET_LOCK` names are case-sensitive. Key locks on the stored value (#2217).
- Filters added in a `wp` callback miss `wp-comments-post.php`, `xmlrpc.php`, REST and admin-ajax (#2292).
- A `rest_prepare_*` gate leaves the collection: stubs and `X-WP-Total` still enumerate. Filter the `rest_*_query` too. Return a `WP_REST_Response` (`rest_convert_error_to_response()`): GatherPress calls `get_data()` on it.
- A notice shown instead of public content is page-cached for anonymous GETs with query strings (WP Super Cache, `$wp_cache_no_cache_for_get = 0`): set `DONOTCACHEPAGE`.
- Superglobal answers can be arrays (`field[]=x`): an array offset or `isset( $a[ $answer ] )` throws a TypeError, and a cache filled after it never fills.
- REST slug guards compare `sanitize_title( $request['slug'] )` (`HEADER` passed, #2379).
- `WP::parse_request()` lets query vars beat the path: a `/group/wp-json/<route>` exemption also serves `?rest_route=<any>`, and plain-permalink roots render `?feed=` and `?s=` (#2277).

## Gated content

- Coming Soon swaps the template and, since #2636, resets the main query on `wp` (so `is_page()` is false on `template_redirect`); it also blocks local REST, feeds and sitemaps. `blog_public` stays 1: WP.com Search can still answer anonymously.
- Core drops password-protected posts from `?s=` only for logged-out users: logged-in search matches their `post_content` (block attributes too) one prefix at a time (#146).
- A `posts_search`/`posts_where` fix misses production `?s=`, which Jetpack answers from the WP.com index. Jetpack isn't connected locally: say unverified, or filter Jetpack too (#2343).
- A password gate on a block doesn't gate linked data: check `post_class`, REST `class_list`, term fields and links, `?<taxonomy>=`, the `?post=` terms route, term archives and feeds, RSS excerpts, `<head>` feed links, reverse links. Venue passwords: `get_public_venue_information()` (#2525).
- A swapped template still prints `wp_head` and headers (canonical, shortlink, oEmbed, REST `alternate`, `Link:`). A stopped redirect hides nothing if the page prints the URL. Old-slug redirects bypass `redirect_canonical`.
- `lock: { remove }` doesn't stop Hide (`metadata.blockVisibility: false`), and the Groups Gutenberg plugin ignores theme.json `blockVisibility.allowEditing`: test editor settings in the browser (#2379). The Site Editor skips `block_editor_settings_all`.
