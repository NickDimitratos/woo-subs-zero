# Changelog

All notable changes to this project are documented in this file.

## [0.1.64] - 2026-12-15

### Fixed

- Verify legacy PAY.nl card renewal notifications against the provider before settling the order and subscription. Ignore stale expirations.
- Allow managers to recover an orphaned first card retry once after verifying the expired PAY.nl order. Block automatic follow-up attempts.
- Prefer the original checkout IP for PAY.nl card renewals when the customer matches, avoiding the staff IP captured during an admin run.
- Stop automatic retries for an order that returned PAY-1001. The provider may still have an open payment. Check its WSZ-R reference before collecting again.
- Show PAY-1001 in order notes and log only recognized provider field names when supplied.

## [0.1.63] - 2026-12-14

### Added

- Allow storage integrations to prepare combined manual renewal orders and display the covered instalments in payment emails.
- Support optional SEPA authorisation on eligible first-payment pages for the signed-in order owner.

### Fixed

- Count all covered instalments once when a combined manual renewal settles.

## [0.1.62] - 2026-12-01

### Fixed

- Recover missing PAY.nl card tokens for paid subscription orders by verifying PAY.nl's merchant exchange history. Legacy GET notifications queue a check without storing their token or changing payment status.

## [0.1.61] - 2026-11-05

### Added

- Let merchants make iDEAL SEPA signup optional when manual renewals are enabled; customers can then leave all SEPA fields empty and receive renewal payment links by email.

### Security

- Keep SEPA mandatory by default, require valid details and explicit consent whenever SEPA details are entered, and clear stale unpaid authorization when the customer chooses manual renewals.

## [0.1.60] - 2026-11-05

### Fixed

- Mark the classic checkout's iDEAL SEPA account holder, IBAN, BIC and consent fields as required when rendered, while keeping card checkout free of SEPA requirements.

## [0.1.59] - 2026-10-31

### Added

- Added an Unpaid Renewals admin list and an individual payment-email action with eligibility checks for existing manual renewal orders.
- Added customer account access to manual renewals, configurable renewal and reminder emails, optional finite-plan payment progress and a generic contract reference integration hook.
- Added Dutch translations for renewal and reminder email text and a compatibility fallback for email previews.
- Show the stored payment method on subscription and unpaid-renewal lists, and record timestamped manual payment-email and reminder attempts for the unpaid-renewal history.
- Allow administrators to switch eligible failed renewals with exhausted retries to manual renewal before separately sending a payment email; block ambiguous or in-progress payment cases.

### Notes

- Reminder delivery depends on Action Scheduler and the store's email transport. Failed reminder sends are retried up to three times at one-hour intervals; exhausted retries and scheduling failures are recorded on the renewal order.
- Mailer acceptance does not confirm inbox delivery. Earlier email activity may be incomplete; switching a subscription to manual changes its future renewal mode.

## [0.1.58] - 2026-10-27

### Fixed

- Recheck locked renewal and bank-payment state before dispatch, reject stale schedule keys, refresh gateway fallback state, preserve paid manual renewals, and preserve suspended PAY.nl SEPA subscriptions when a late bank confirmation arrives. Explicit reactivation schedules the next cycle; Stripe/Mollie and retry behavior are retained.
- Resolve first bank callbacks without the provider's optional `extra1` using an untrusted order hint plus authenticated debit and mandate checks. Recognize rejection 97, hold late success after failure for review, and avoid declaring a 404 mandate deletion successful.
- Bind bank authorizations to the parent order’s actual subscription IDs, and bind requests and reconciliation to the authorized Sales Location and environment. Test mode blocks status/revocation requests to live mandates as well as collection requests. PAY.nl's cached option 137 controls new iDEAL-to-SEPA checkout availability when the native gateway provides it.
- Do not present disabled PAY.nl card-token adapters as automatic gateways. Explicit custom token adapters remain supported. Merchant-approved SEPA consent wording can be customized and empty wording disables checkout.
- Encrypt partial Checkout Blocks draft bank details, restore them through WooCommerce field defaults, and record authorization only on final checkout. Switching away from iDEAL removes the encrypted draft.
- Authenticate PAY.nl card-token callbacks before storing a reusable token, bind them to the originating order and Sales Location, and resolve the distinct order/transaction identifiers in the documented callback. Reject customer-order-key-only PAY.nl payment notifications; signed order notifications must match service, reference, amount, currency and final status. Valid late card-token callbacks still complete pending automatic setup.
- Keep untrusted provider error text, unexpected transaction identifiers, recurring tokens and bank details out of payment diagnostics. PAY.nl JSON exchanges receive JSON acknowledgements and are marked processed only after the corresponding order update.

### Added

- Added a read-only, paginated WP-CLI PAY.nl subscription audit with no bank details, tokens, credentials, provider requests or subscription writes. Documented manual/card recovery and the boundary of legacy SEPA enrollment. The automatic capability filter also includes the enabled WSZ test gateway without treating it as a card-token adapter.

### Tests

- Added before/after regressions for stale workers and jobs, suspension, rejection 97, ambiguous first callbacks, merchant-context mismatch, 404 revocation, delayed contradictory statuses, test/live separation, disabled card adapters, provider option 137, read-only audit pagination, unverified card callbacks and sensitive diagnostic values. All requests in automated tests are mocked.

## [0.1.57] - 2026-10-22

### Fixed

- Separated completion of finite subscription payments from expiry of prepaid service. The final required payment clears the next-payment date and collection jobs, while the subscription stays active until its existing end date. Payment at or after that date expires normally without extending the term.
- Shared idempotent cycle completion between ordinary, asynchronous and successful retry payments. Fully paid plans reject stale renewal/retry dispatch and early renewal, including one-payment plans; cancelled subscriptions are not reactivated by late callbacks.
- Revoked a completed PAY.nl SEPA mandate without expiring the remaining service period. Replayed callbacks do not submit another collection or repeat successful mandate revocation. Existing expired records are not bulk-reactivated.

### Tests

- Reproduced the defect with ten failing regression cases before the fix, covering all three completion paths, future/due/overdue end dates and one-payment activation. Added coverage for native date clearing, stale retries, direct dispatch, early renewal and SEPA mandate completion; retained existing gateway and open-ended scheduling checks.

- Verified a real hosted PAY.nl iDEAL sandbox signup through local WooCommerce checkout: EUR 50, provider PAID/test mode, native local processing and subscription activation. Public webhook delivery and automatic SEPA settlement remain staging acceptance requirements.

## [0.1.56] - 2026-10-22

### Added

- Added an opt-in PAY.nl SEPA integration for iDEAL signup followed by bank renewals. Checkout collects explicit mandate consent, account holder, IBAN and BIC; encrypted authorization is bound to the paid initial order and customer. Existing iDEAL subscriptions are not enrolled automatically.
- Added classic checkout and WooCommerce 9.9+ Checkout Block consent fields, with server-side validation and a separate automatic-renewal capability filter. iDEAL remains excluded from the card-token adapter.
- Used flexible PAY.nl mandates so WSZ retains ownership of WooCommerce amounts, billing intervals and finite payment counts. The first bank renewal creates the mandate and its initial debit; later renewals add one debit after the first has settled. No fixed customer, price, product or term is embedded.
- Added collection notices, advance preparation, an internal SEPA renewal gateway, authenticated bank-status verification, polling, refusal/reversal handling and mandate revocation on cancellation or payment-method change. Bank collection requests are blocked in PAY.nl/WSZ test modes; tests use mocked HTTP.

### Fixed

- Replaced the encrypted SEPA authorization blob in the subscription admin profile with a short storage-status label.
- Kept asynchronous bank renewals on hold while pending or uncertain, prevented duplicate renewal dispatch and card retry attempts, and completed billing cycles once after verified settlement. Late settlement does not reactivate cancelled subscriptions.
- Excluded SEPA orders and their authorized signup orders from the generic webhook's order-key/card-verifier path; only the native initial-payment verification and dedicated authenticated SEPA reconciliation apply.

### Tests

- Added mocked SEPA coverage for varied renewal totals, consent and encrypted ownership, classic/Store API checkout, first versus subsequent debits, pending/uncertain responses, forged exchanges, cancellations, returns, recovery and gateway separation. Added monthly/annual/fortnightly asynchronous accounting and finite-term checks; retained card, Stripe, Mollie and existing gateway regressions.

## [0.1.55] - 2026-10-22

### Fixed

- Separated PAY.nl provider identification from card recurring capability. Only the supported Visa/Mastercard gateway IDs and explicitly registered extensions use the built-in card-token adapter; the `pay_gateway_` prefix alone no longer opts in iDEAL or other payment methods.
- Prevented automatic-renewal activation from gateway registration or an unvalidated numeric token ID. PAY.nl cards require a saved, customer-owned token for the same gateway with a documented `VY-XXXX-XXXX-XXXX` recurring ID.
- Started PAY.nl subscriptions in manual mode until reusable context is validated. Initial card checkout remains available before token creation; token exchanges and delayed checks safely complete automatic setup, including after the delayed check has already run.
- Prevented late parent-order callbacks from replacing a different payment method, customer, or newer saved card.
- Hid unsupported PAY.nl payment methods at subscription checkout when manual renewals are disabled, added classic and Store API validation, and disclosed manual payment expectations in payment method titles/descriptions when allowed. Ordinary product checkout is unchanged.
- Converted legacy unsupported PAY.nl renewal dispatch to pending manual payment without card-token charges. Existing automatic retries stop after manual fallback; paid renewal orders remain paid. No SEPA mandate integration or bulk subscription migration is included.

### Tests

- Added mocked regressions for iDEAL classification, zero/invalid/mismatched tokens, legacy renewal and retry dispatch, paid-order preservation, supported cards and explicit extensions, checkout policy, and asynchronous token recovery. Retained Stripe, Mollie, and other gateway coverage.

## [0.1.54] - 2026-05-15

### Changed

- Allowed PAY.nl tokenized renewals for any PAY.nl gateway ID using the `pay_gateway_*` prefix, so future PAY.nl card gateway IDs do not need plugin updates.

### Tests

- Added regression coverage for dynamic PAY.nl gateway callback routing and tokenized renewal dispatch.

## [0.1.53] - 2026-05-15

### Fixed

- Added PAY.nl individual Visa and Mastercard gateway IDs (`pay_gateway_visa`, `pay_gateway_mastercard`) to the recurring authorize token charge path.

### Tests

- Added regression coverage that PAY.nl individual Visa renewal orders receive the recurring charge callback.

## [0.1.52] - 2026-05-15

### Changed

- Cleaned up PAY.nl recurring token handling to only accept documented recurring-id fields instead of generic token, mandate, or alias values.
- Required an explicit approved PAY.nl authorize transaction status before completing automatic renewals.
- Required documented `request.result=1`, approved `transaction.state/stateName`, positive cent amounts, and `VY-XXXX-XXXX-XXXX` recurring IDs for PAY.nl authorize handling while only reading transaction identifiers from documented response fields.
- Removed `options.tokenization` from recurring authorize token charges because the documented existing-token charge shape uses `payment.method=token` with `payment.token.id`.
- Removed the legacy Sales Location secret fallback from PAY.nl recurring authorize credentials so the request path uses the documented `AT-code:API token` authentication.
- Updated the PAY.nl recurring curl test payload and compatibility notes to match the current authorize token-payment documentation.

### Tests

- Added regression coverage for rejecting undocumented PAY.nl token aliases, ambiguous authorize responses, and non-documented credential fallback.

## [0.1.51] - 2026-05-15

### Changed

- Bumped the plugin version to publish a follow-up release for the PAY.nl recurring authorize alignment.

## [0.1.50] - 2026-05-15

### Fixed

- Aligned PAY.nl recurring authorize requests with the Card Payment API schema by including a valid transaction IP address and language alongside the MIT token payment payload.

### Tests

- Added regression coverage for the PAY.nl authorize token payload fields required by the official documentation.

## [0.1.49] - 2026-05-15

### Changed

- Bumped the plugin version to publish a release containing the PAY.nl Visa/Mastercard recurring renewal fix.

## [0.1.48] - 2026-05-15

### Fixed

- Added PAY.nl Visa/Mastercard gateway ID support for tokenized recurring renewals, so subscriptions created with `pay_gateway_visamastercard` use the PAY.nl authorize token charge path.

### Tests

- Added regression coverage for PAY.nl Visa/Mastercard gateway callback registration.

## [0.1.47] - 2026-05-15

### Changed

- Bumped the plugin version to validate the deduplicated Build and Release Package workflow on `main`.

## [0.1.46] - 2026-05-15

### Fixed

- Switched PAY.nl recurring card renewals to the Card Payment authorize endpoint using a token payload with the stored `recurring_id` and `MIT` transaction type.
- Expanded the PAY.nl manual curl test payload to mirror the authorize request body sections, including transaction, options, payment, stats, customer, and order data.
- Added PAY.nl authorize request context to recurring failure diagnostics, including endpoint, API, transaction type, payment method, amount, currency, reference, token-presence, and tokenization status without logging the token value.

### Tests

- Added regression coverage for PAY.nl authorize endpoint requests, JSON transport, token payment payload shape, and authorize diagnostics.

## [0.1.44] - 2026-05-13

### Added

- Added a guarded PAY.nl recurring curl test script for validating tokenized renewal requests against PAY.nl without committing credentials.

### Fixed

- Switched PAY.nl automatic renewals to the `transaction/byRecurringId` endpoint using stored `recurring_id` values and `AT-code:API token` authentication.
- Logged declined PAY.nl recurring responses with status code, response keys, and PAY.nl request error details such as `PAY-1404` for support/debugging.

### Tests

- Added regression coverage for PAY.nl `byRecurringId` payloads, API-token authentication, and declined-response diagnostics.

## [0.1.43] - 2026-05-09

### Added

- Added an opt-in Stripe tokenized renewal integration for saved Stripe payment methods.
- Added a Stripe toggle to the WSZ Payment Gateways settings tab.
- Added an opt-in Mollie tokenized renewal integration for saved Mollie customer mandate context.
- Added a Mollie toggle to the WSZ Payment Gateways settings tab.

### Fixed

- Kept provider-pending recurring charges as pending renewal orders instead of marking them failed immediately.

### Tests

- Added Stripe renewal coverage for PaymentIntent payloads, idempotency, zero-decimal currencies, SCA-required failures, and missing customer context.
- Added Mollie renewal coverage for customer payment payloads, idempotency, pending statuses, and missing customer context.

## [0.1.42] - 2026-05-08

### Fixed

- Preferred PAY.nl sales-location credentials (`SL-code:secret`) for recurring Card Payment authorize calls when a service secret is available.
- Kept `AT-code:API token` authentication as a fallback for installations that do not expose a sales-location secret.

### Tests

- Added regression coverage for PAY.nl service-secret authorize authentication and API-token fallback behavior.

## [0.1.41] - 2026-05-08

### Fixed

- Parsed PAY.nl Card Payment authorize responses using the documented `transaction.transactionId` field before falling back to order/session identifiers.
- Treated PAY.nl authorize responses with `request.result=0` as failed instead of paid, preserving the PAY.nl error message.
- Included PAY.nl `request`, `transaction`, and `payment` diagnostic fields on empty-transaction warnings when available.

### Tests

- Added regression coverage for documented PAY.nl authorize responses, `request.result=0` failures, and request-only diagnostic context.

## [0.1.40] - 2026-05-08

### Fixed

- Resolved PAY.nl renewal exchange callbacks back to renewal orders when PAY.nl sends the plugin reference format `WSZ-R{id}`.
- Applied PAY.nl renewal exchange transaction IDs to already-paid renewal orders and updated the existing blank renewal card transaction row.
- Treated PAY.nl exchange status code `100` as paid during fallback exchange verification.

### Tests

- Added regression coverage for PAY.nl renewal exchange order resolution, exchange transaction repair, and status code `100` handling.

## [0.1.39] - 2026-05-08

### Fixed

- Added a PAY.nl diagnostic when a recurring charge is approved but the response does not expose a transaction identifier, including response keys and renewal/subscription context.

### Tests

- Added regression coverage for paid PAY.nl recurring responses that lack a parsed transaction ID.

## [0.1.38] - 2026-05-08

### Fixed

- Preferred PAY.nl token-exchange callback identifiers such as `transactionid` over the WooCommerce order transaction ID when logging the initial card transaction row.

### Tests

- Added regression coverage for PAY.nl token-exchange transaction IDs when WooCommerce already has a different order transaction ID.

## [0.1.37] - 2026-05-08

### Fixed

- Stopped copying one-off transaction IDs from parent/subscription payment context into renewal orders.
- Cleared inherited transaction ID metadata when finalizing renewal orders, so renewals do not reuse the initial payment transaction number.
- Avoided using an existing renewal order transaction ID as a PAY.nl renewal transaction fallback when PAY.nl does not provide a fresh renewal identifier.

### Tests

- Added regression coverage for transaction ID inheritance prevention on payment-context copies and renewal order creation.

## [0.1.36] - 2026-05-08

### Fixed

- Recorded PAY.nl renewal card transactions after the renewal order completes so the subscription transaction row shows the completed order status instead of the pre-completion pending status.
- Accepted additional PAY.nl response ID aliases, including `id` and nested payment/transaction identifiers, so renewal transaction IDs are less likely to appear blank.

### Tests

- Added regression coverage for post-completion PAY.nl renewal transaction logging and PAY.nl response ID alias parsing.

## [0.1.35] - 2026-05-08

### Added

- Added PAY.nl card transaction logging for initial token capture and recurring renewal charges.
- Renamed the subscription admin transaction panel to Card Transactions and combined WSZ Test Card and PAY.nl card rows in one subscription view.

### Tests

- Added regression coverage for PAY.nl initial/renewal transaction logging and combined subscription transaction rendering.

## [0.1.34] - 2026-05-08

### Fixed

- Delayed the PAY.nl missing recurring-token warning for paid parent orders so the separate PAY.nl token exchange can arrive before diagnostics are emitted.
- Added a delayed PAY.nl parent-order token check that syncs a late-arriving recurring token to linked subscriptions.
- Prevented internal PAY.nl diagnostic marker metadata from being considered chargeable recurring-token metadata.

### Tests

- Added regression coverage for delayed PAY.nl missing-token checks, late token sync, and internal marker metadata handling.

## [0.1.33] - 2026-05-08

### Fixed

- Read PAY.nl recurring credentials from the official PAY.nl WooCommerce plugin helper, `PAYNL_*` constants, and global `paynl_*` options so tokenized renewals do not fail with “PAY.nl recurring credentials are not configured” when PAY.nl itself is configured.
- Kept renewal failure cleanup running when payment dispatch hooks throw format-string exceptions, so failed renewal orders still move through failure handling and retry queueing.

### Tests

- Added regression coverage for PAY.nl plugin credential resolution and dispatch exceptions during renewal payment processing.

## [0.1.32] - 2026-05-05

### Fixed

- Prevented retry queueing, retry notifications, and non-critical renewal failure hooks from surfacing `Unknown format specifier ","` after a renewal payment token failure.
- Added an earlier PAY.nl diagnostic when a paid parent order has no WooCommerce payment token and no captured PAY.nl `recurring_id`, so missing token context is visible before the first renewal.
- Cleared the one-time missing PAY.nl token diagnostic marker if a later token exchange successfully saves the `recurring_id`.
- Added PAY.nl token setting state to missing-token renewal diagnostics.

### Tests

- Added regression coverage for retry notification failures during retry queueing and missing PAY.nl recurring context logging after initial parent payment.

## [0.1.31] - 2026-05-05

### Fixed

- Added PAY.nl `options.tokenization` to recurring token authorize requests to match the recurring payments documentation payload.
- Stopped treating PAY.nl `recurring_token` hashes as chargeable recurring IDs when `recurring_id` is missing.

### Tests

- Added regression coverage for PAY.nl recurring authorize tokenization options and ignoring non-chargeable `recurring_token` hash fields.

## [0.1.30] - 2026-05-05

### Fixed

- Recovered PAY.nl recurring tokens just-in-time from parent order payment metadata when an active subscription reaches renewal without a stored WooCommerce payment token.
- Cached normalized PAY.nl recurring references on parent orders using `_wsz_paynl_recurring_id`, `_wsz_paynl_recurring_source`, and `_wsz_paynl_recurring_captured_at` for renewal recovery.
- Prevented subscription status hook format exceptions from escaping failed renewal processing and masking the underlying missing-token failure.
- Added parent-order token and PAY.nl recurring metadata diagnostics to missing-token renewal logs.

### Tests

- Added regression coverage for PAY.nl parent-order token recovery during renewal token lookup and failed renewal retry queuing when subscription status hooks throw `Unknown format specifier ","`.

## [0.1.29] - 2026-05-05

### Fixed

- Associated reusable payment tokens with parent orders, subscriptions, and renewal orders through WooCommerce's order payment-token API while keeping `_payment_token_id` compatibility metadata.
- Resolved renewal and failing-payment recovery token IDs from WooCommerce order token relationships when compatibility metadata is missing.

### Tests

- Added regression coverage for WooCommerce-native payment token attachment during PAY.nl token capture, webhook token capture, subscription token sync, and renewal order creation.

## [0.1.28] - 2026-05-05

### Fixed

- Prevented WooCommerce status-hook format exceptions from escaping failed tokenized renewal and retry flows when a reusable payment token is missing.
- Added missing-token diagnostics for tokenized renewals, including payment methods, customer token counts, stored token IDs, and parent-order references.
- Replaced retry status-note formatting with brace placeholders to avoid translation format-string failures.

### Tests

- Added regression coverage for missing-token tokenized renewals and failed retry status updates when downstream status hooks throw `Unknown format specifier ","`.

## [0.1.27] - 2026-05-05

### Fixed

- Normalized PAY.nl token callback payloads across the PAY.nl exchange endpoint and Woo Subs-Zero webhook endpoint, including nested JSON/XML/form bodies and alternate token ID field names.
- Recovered PAY.nl recurring references from parent-order payment metadata when the callback was missed but PAY.nl stored the recurring payment context on the order.
- Routed enabled Woo Subs-Zero tokenized gateways directly through the tokenized renewal processor even when WooCommerce's runtime gateway registry is empty during scheduled renewal processing.

### Tests

- Added regression coverage for nested PAY.nl token payloads, parent-order recurring metadata recovery, generic webhook token aliases, and tokenized renewal dispatch with an empty WooCommerce gateway registry.

## [0.1.26] - 2026-05-05

### Fixed

- Preserved existing settings from other admin tabs when saving a single Woo Subs-Zero settings tab.
- Added hidden `no` inputs for checkbox fields so unchecked boxes on the active tab still save intentionally.

### Tests

- Added regression coverage for saving Payment Gateways without resetting Testing settings and saving Testing without disabling PAY.nl tokens.

## [0.1.25] - 2026-05-05

### Fixed

- Routed WSZ tokenized gateway renewals directly through the Woo Subs-Zero tokenized processor so PAY.nl recurring charges are not blocked by unrelated scheduled-payment listeners.
- Caught and logged tokenized renewal processing throwables, including PHP format-string failures from downstream hooks, without aborting the renewal engine before retry handling can run.
- Marked already-approved tokenized charges as processing when WooCommerce payment-completion hooks throw, preventing retry attempts from duplicating an approved recurring charge.

### Tests

- Added regression coverage for direct tokenized gateway dispatch and payment-completion format errors.

## [0.1.24] - 2026-05-05

### Added

- Added a Payment Gateways settings tab with an `Enable PAY.nl tokens` toggle, defaulting to disabled.

### Changed

- Gated the PAY.nl token-exchange capture, tokenized renewal handler registration, and recurring callback behind the new PAY.nl token setting.

### Tests

- Added settings and PAY.nl integration coverage for the disabled-by-default token toggle.

## [0.1.23] - 2026-05-05

### Fixed

- Captured PAY.nl `action=token` exchange callbacks on PAY.nl's own WooCommerce exchange endpoint before the PAY.nl plugin ignores the token-only action.
- Resolved PAY.nl token exchanges through the official PAY.nl transaction table mapping so `recurring_id` values can be linked back to WooCommerce parent orders and subscriptions.

### Tests

- Added PAY.nl token-exchange regression coverage for transaction-table order resolution and subscription token synchronization.

## [0.1.22] - 2026-05-05

### Added

- Added a PAY.nl recurring bridge for the `pay_gateway_creditcardsgrouped` gateway so scheduled renewals register a tokenized payment handler.
- Added PAY.nl token-exchange handling that stores `recurring_id` values as WooCommerce payment tokens and syncs the token ID back to linked subscriptions.
- Added a PAY.nl recurring authorization callback using merchant-initiated token payments, with credential and payload filters for live gateway configuration.

### Tests

- Added PAY.nl gateway and token-exchange regression coverage.

## [0.1.21] - 2026-05-05

### Changed

- Expanded gateway-unavailable renewal diagnostics with gateway registry, available gateway, scheduled hook listener, payment method, parent order, and reusable token context.
- Kept recurring payment token/reference values out of diagnostic logs while exposing token IDs, ownership checks, and token classes needed for live renewal troubleshooting.

### Tests

- Updated renewal dispatch regression expectations for the additional diagnostic token inspection.

## [0.1.20] - 2026-05-05

### Changed

- In accelerated test mode, failed renewal payment retries now use the configured test cycle minutes instead of production retry delays.
- Added retry lifecycle diagnostics for queued, processing, successful, failed, exhausted, and ineligible retry attempts.

### Tests

- Added retry, switching, early renewal, and scenario documentation coverage for subscription and renewal flows.

## [0.1.19] - 2026-05-05

### Fixed

- Removed the sold-individually product filter so subscription quantity is only hidden with CSS, not disabled in WooCommerce.

## [0.1.18] - 2026-05-05

### Fixed

- Changed WSZ subscription add-to-cart forms to a column layout and hid quantity controls at form scope.

## [0.1.17] - 2026-05-05

### Fixed

- Forced the subscription start-date selector onto its own full-width row in flex add-to-cart forms.
- Added a scoped quantity-control CSS fallback for subscription product forms where themes ignore WooCommerce sold-individually behavior.

## [0.1.16] - 2026-05-05

### Changed

- Updated the release workflow so merged `main` pushes publish a GitHub Release ZIP automatically when the plugin header version changes.

## [0.1.15] - 2026-05-05

### Changed

- Replaced the always-visible subscription start date input with a "Start specific date" checkbox that reveals the date field only when selected.
- Limited customer-selected subscription start dates to tomorrow or later while unchecked purchases continue from the current checkout/order date.
- Treat subscription products as sold individually so quantity controls are not shown for subscription purchases.

### Tests

- Added regression coverage for checkbox-gated start dates, tomorrow minimum validation, cart item capture, and subscription quantity suppression.

## [0.1.14] - 2026-05-05

### Added

- Added an Error Logs tab to WooCommerce > WSZ Subscriptions for viewing Woo Subs-Zero diagnostics and WooCommerce logger entries.
- Added source, severity, and limit filters plus a clear action for plugin diagnostic logs.
- Added diagnostic logging around renewal order creation, recurring payment dispatch, token validation, gateway fallback, and recurring charge failures.

### Tests

- Added admin settings regression coverage for diagnostic log rendering, filtering, and clearing.

## [0.1.13] - 2026-05-04

### Fixed

- Preserved saved WooCommerce payment tokens from the paid parent order through subscription activation and renewal order creation so automatic renewals retain reusable card/payment context.
- Prevented scheduled renewals with a valid saved token from switching to manual pending renewal when gateway registry checks are stale.
- Exposed `_payment_token_id` through WooCommerce Subscriptions payment metadata for gateway/admin payment-method flows.

### Changed

- Updated the GitHub Actions workflow to validate Composer metadata, lint plugin PHP files, run PHPUnit, and build packages on pushes/PRs while limiting release creation to `v*` tags or manual dispatch.

### Tests

- Added regression coverage for parent-order token object copying, activation-time payment-context recovery, subscription payment metadata, and token-backed scheduled dispatch.

## [0.1.11] - 2026-05-04

### Changed

- Require account creation/login during checkout when the cart contains subscription products so automatic renewals can store customer-owned payment context.

### Tests

- Added checkout regression coverage for subscription carts forcing account creation and preserving guest checkout behavior for non-subscription carts.

## [0.1.10] - 2026-05-04

### Added

- Added subscription-specific admin lifecycle actions so admins can only trigger valid subscription status transitions.

### Fixed

- Hydrated thin renewal orders in place when WooCommerce Subscriptions creates an order with line items/payment context but missing customer, billing, or shipping details.
- Copied customer, billing, and shipping context onto native fallback renewal orders.

### Tests

- Added regression coverage for thin Pay.nl-style renewal order hydration and subscription admin lifecycle actions.

## [0.1.9] - 2026-05-04

### Fixed

- Hydrated incomplete WCS renewal orders in place so the visible renewal order keeps its items, totals, currency, payment method, and subscription link.
- Treated renewal orders with missing line items as incomplete even when gateway payment metadata is present.

### Tests

- Added regression coverage for in-place renewal order hydration.

## [0.1.8] - 2026-05-04

### Fixed

- Fixed incomplete renewal orders by rebuilding empty WCS renewal shells with subscription items, totals, currency, and payment method context.
- Fixed automatic renewal dispatch so registered gateways are not switched to manual renewal because of stale runtime availability checks.
- Copied gateway payment context metadata from parent orders/subscriptions into renewal orders so recurring gateway handlers receive the required customer/token/transaction references.

### Tests

- Added regressions for renewal order hydration, payment context metadata copying, and registered-gateway auto-renewal dispatch.

## [0.1.7] - 2026-05-04

### Changed

- Set `enable_manual_renewals` default to `no` for new installs so the default renewal mode is automatic (checkbox unchecked by default).

## [0.1.6] - 2026-05-04

### Added

- Added `auto_restore_automatic_renewals` feature toggle (default `yes`) to restore automatic renewals after successful payment recovery.

### Changed

- Recovery flow now returns subscriptions from manual renewal mode to automatic renewal mode when payment context is recovered (gateway/token update).
- Successful manual renewal payments now trigger automatic-renewal restoration when a valid gateway context exists.
- Improved failing-payment-method handler compatibility for alternate hook signatures used by subscription/gateway integrations.

### Tests

- Added payment recovery regressions covering:
  - auto-restore enabled/disabled behavior
  - manual renewal payment completion recovery
  - failing payment method update signatures including renewal-order payload usage

## [0.1.4] - 2026-04-28

### Changed

- Updated README positioning with a top hero image and explicit free-subscriptions messaging.
- Added package export exclusions for the README hero image via `.distignore` and `.gitattributes` `export-ignore`.

## [0.1.3] - 2026-04-28

### Fixed

- Prevented duplicate bootstrap execution in the same request by adding an early bootstrap-loaded guard in the plugin entry file.
- Added defensive class guards for core bootstrap/subscription manager loading to prevent `Cannot declare class WSZ_Subscription_Manager` fatals.
- Removed root Composer classmap autoload for plugin source classes to avoid competing class-loading paths.

### Changed

- Removed repository-only README hero image asset from package content.

## [0.1.2] - 2026-04-27

### Added

- Added built-in `WSZ Test Card` WooCommerce gateway for realistic QA checkout and renewal card-flow simulation.

### Tests

- Added a realistic card-style failing payment method recovery test using WooCommerce `_payment_token_id` post-meta payload parsing.
- Added admin regression coverage for due/overdue active subscriptions auto-queueing a missing renewal action from the diagnostics metabox.
- Added scheduler-return regressions for admin/renewal paths to ensure `as_schedule_single_action()` failures (action ID `0`) do not report false success or persist schedule keys.
- Added regressions for scheduled renewal dispatch: WSZ Test Card renewals now bypass stale gateway-availability fallback, and manual-renewal renewal runs no longer enter failed/retry flow.
- Added regressions for fixed-plan completion boundaries: checkout now falls back to variation/item subscription length metadata, and renewal scheduling backfills missing end dates for finite plans.
- Added checkout/admin regressions ensuring renewal-linked orders do not create duplicate subscription entries and subscription posts expose a dedicated meta-keys profile panel.

### Fixed

- Fixed WSZ subscription product editor visibility so WooCommerce core price fields appear in Product Data > General for WSZ product types.
- Fixed frontend Add to Cart rendering for WSZ product types by wiring custom types to WooCommerce simple/variable add-to-cart handlers.
- Forced WSZ subscription product types to behave as virtual (non-shippable) products so shipping is not loaded for subscription-only purchases.
- Fixed variable-subscription checkout detection by resolving parent product type/meta from variation line items so subscriptions are created and visible in subscription order screens.
- Added status-fallback creation hooks so orders in `on-hold`, `processing`, or `completed` can recover missing subscription creation if checkout-time hooks were missed (including COD flows).
- Added `woocommerce_new_order` fallback with non-`shop_order` guard to improve subscription creation reliability for COD/manual paths while preventing recursive subscription creation.
- Normalized and cleaned stale `_wsz_subscription_ids` references during checkout/order fallback so invalid historical links no longer block subscription recreation and admin list visibility.
- Added fixed-term installment pricing: subscription product price is now treated as total plan value and split per cycle at cart/checkout for `_wsz_subscription_length` > 1.
- Registered standalone `wc-active` subscription status and dedicated `WSZ_Order_Subscription` order class to keep `shop_subscription` records visible and typed correctly without Woo Subscriptions plugin.
- Replaced subscription creation dependency on `wc_create_order()` (which creates `shop_order`) with direct `WSZ_Order_Subscription` object creation so new subscriptions are persisted as true `shop_subscription` records in standalone mode.
- Reloaded parent order snapshots in checkout creation flow before meta checks to prevent duplicate subscription creation across multiple Woo checkout/status hooks in the same request.
- Added subscription admin metabox with an "Upcoming Renewals" table (Action Scheduler pending actions, schedule keys, next payment summary, renewal count) for standalone debugging and test-mode visibility.
- Reloaded parent order snapshots before activation-from-parent status handling so newly linked subscriptions are reliably activated and scheduled after checkout payment completion.
- Expanded renewal diagnostics in the subscription metabox with explicit local/UTC current time, local/UTC next payment display, and actionable warnings for overdue/no-schedule scenarios (runner vs activation status).
- Fixed renewal scheduling edge case where due-now timestamps (`next_payment <= now`) could be skipped without queueing; such renewals are now enqueued immediately.
- Converted subscription list presentation to an informational view (subscription-focused columns like next renewal, queued renewals, renewal count, and latest test-card transaction) instead of order-style billing/total columns.
- Added a dedicated subscription metabox for `WSZ Test Card Transactions` so each minute-cycle renewal can be verified by timestamp, context, order ID, amount, status, and transaction ID.
- Added persistent WSZ Test Card transaction logging for both checkout and scheduled renewals with per-subscription retrieval.
- Added admin-side renewal auto-recovery: when a subscription is active and due/overdue but has no pending `wsz_subs_process_renewal` action, the `Upcoming Renewals` panel now queues an immediate recovery action.
- Fixed renewal recovery false-positive messaging by requiring a valid Action Scheduler action ID before reporting `Recovery: queued...`.
- Fixed schedule-key persistence to only save `_wsz_next_schedule_key` after Action Scheduler accepts the action.
- Fixed scheduled renewal dispatch for `wsz_test_card` so test-card subscriptions do not switch to manual renewal when gateway availability checks are stale.
- Fixed manual-renewal processing so manual due renewals move to pending/on-hold without being marked as failed or queued for automatic retries.
- Fixed infinite minute-cycle renewals for finite plans by backfilling missing subscription end timestamps before scheduling/processing renewal actions.
- Fixed checkout billing-profile resolution to recover interval/period/length/sync from variation/item metadata when parent variable-product metadata is incomplete.
- Fixed duplicate subscription creation from renewal-linked orders so one subscription record is retained with renewal history attached.
- Added a subscription-side `Subscription Meta Keys` panel to keep the profile focused on subscription metadata instead of order-style fields.
- Removed default WooCommerce order-style metaboxes from subscription edit screens to keep standalone subscription records focused on subscription data.
- Added explicit subscription status display in the subscription profile panel so status remains visible even when order-style boxes are hidden.
- Fixed finite-term boundary handling so fixed-length plans (for example 4 installments) cannot queue/process a 5th renewal payment at or past term end.
- Fixed admin overdue-recovery behavior to avoid re-queueing renewals once the finite term boundary is reached; expiration is processed/scheduled instead.
- Added a one-time admin cleanup action to remove stale pending renewal jobs for subscriptions already past finite term end and finalize their expiration safely.

### Docs

- Corrected project licensing metadata and documentation to GPL-2.0-or-later.
- Added explicit plugin header `License` and `License URI` fields.

## [0.1.1] - 2026-04-27

### Security

- Hardened webhook trust boundary: callbacks now require either explicit verification via filter or a valid WooCommerce order key.
- Adjusted webhook idempotency marking order so only authenticated callbacks can reserve replay keys.
- Added safer webhook payload parsing guards:
  - 1 MB raw payload cap.
  - XML parsing with non-network parser flags and controlled libxml error handling.
- Normalized request parsing in customer-facing action handlers using WordPress unslash + sanitize/cast patterns.

### Tests

- Added webhook order-key validation regression tests.
- Extended test bootstrap WC_Order stub with get_order_key support.

### Docs

- Documented secure webhook verification contract in README.
- Added webhook authenticity guidance in the operations playbook.
- Added repository security policy.
