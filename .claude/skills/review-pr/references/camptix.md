# CampTix

Gateways follow `docs/camptix-payment-gateways.md` (`payment-lookup` via `reconcile_payment()`).

## Local setup

- A checkout needs a published ticket and a `[camptix]` page (Seattle 2023's page 13 is organizer copy: append, never replace), a central camp not `wcpt-closed` (`--post_status=wcpt-scheduled`, revert; cron recloses past camps), and an enabled payment method, even for free tickets and refunds.
- "Could not be processed" is Spam_Prevention: skip the `…-tos-required` honeypot and wait 2s; curl sends `camptix-fsp-attendee-info-dob-required=<recent unix time>`. Clear `form-spam-prevention-*` transients.
- The log is empty locally: a throwaway mu-plugin appending `camptix_log_raw` and `wp_mail` to a `chmod 666` file.
- `camptix-invoices` is inactive locally. The Payment tab is `&tix_section=payment`. Setup saves log every option, secrets included.

- Attendance UI seed: `update_option( 'camptix_options' )` runs the Setup sanitizer, which turns it off (`remove_all_filters( 'sanitize_option_camptix_options' )` first). `attendance-secret-generated` must be `Y-m-d H:i:s`: a Unix time reads as expired and wipes the secret. `sync-list` needs `camptix_filters[tickets][]`, else `[]`.
- Attendance JS PRs: stubbed-AJAX tests hide the row re-render on the save response (it drops focus, #2619). Plugin isn't an npm workspace, so CI runs no JS.

## Stubs

- Stripe: seed drafts, `record_checkout_session()`, stub `api.stripe.com` via `pre_http_request`, hit `?tix_action=payment_return|payment_cancel&tix_payment_token=…&tix_payment_method=stripe` as the buyer, run `wp cron event run tix_scheduled_every_ten_minutes`. `tix_access_token`s must be `ctype_alnum()`.
- PayPal: answer `api-3t…paypal.com/nvp` by `METHOD`, filter `wp_redirect` back to the camp.
- Any gateway: filter `camptix_get_payment_method_by_id` above 10 and proxy the real object, overriding only refund methods. Check `camptix_log_raw`. A `sleep()` makes races deterministic.
- An external gateway: `docker compose cp` it to `/tmp`, load per WP-CLI run with `--require` (`muplugins_loaded`), stub its API. Set `camptix_options` in an earlier run.
- Sweep tests: backdate `tix_timestamp` 24h05m to 30h. Older drafts hit the 30-hour give-up and time out whatever the gateway says.

## Traps

- Status changes outside `payment_result()` skip the `Attendee status has been changed to <status>` line (Ticket Revenue counts from it) and `camptix_payment_result` listeners.
- `camptix_pre_attendee_timeout` runs after `get_draft_release_at()`: "paid after release" checks keyed on it flag everything, and a failed lookup releases seats (#2289).
- The timeout sweep asks gateways only once a draft is due (expiry plus grace, else 24h): PayPal's 3h token is dead by then (#2310).
- An expired PayPal return URL, reopened, downgrades `publish` to `failed` (#2346 fixed only partial refunds).
- `REFUND_FAILED` after the money moved leaves tickets active: a retry refunds twice.
- Edit Attendee Status is `manage_sites` only; organizers use the front-end Refund Request. Test both.
- Require Login binds one attendee per account: open attendee 2's `tix_edit_token` as a second user.
- Writes to `tix_username` fire Profile Tickets' sync (`camptix-tweaks/addons/profile-tickets.php`), which copies the edit link: change `tix_edit_token` first. The claim link is also the claimer's own e-mailed link.

## Cleanup

- Snapshot `camptix_stats` and `invoice_current_number` before seeding; restore after. Refunds don't undo what payments, status changes and deletes move.
