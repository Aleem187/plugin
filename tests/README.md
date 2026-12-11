# OrderCanon tests

## 1. Mocked suite – `php tests/run.php`

Requires only PHP 7.4+ (no WordPress, WooCommerce, database or network). `bootstrap.php` provides in-memory fakes of the WordPress/WooCommerce APIs and a **mock of the Meta Graph API** (queued canned responses).

**What it proves:** OrderCanon's own logic – state machine, idempotency, signature/payload/token/expiry/sender validation, error classification, retry/scheduling decisions, payment rules, admin action guards, filter/hook wiring, credential hygiene.

**What it does NOT prove:** that real WooCommerce behaves like the fakes (HPOS tables, stock restoration, gateway status order, emails), that Meta accepts our templates, or that any WhatsApp message was ever delivered. "Stock restoration" is checked only as "the standard WooCommerce `cancelled` transition is invoked once". Tests 19/20 (HPOS / legacy) are static wiring checks.

| # | Scenario | Section in run.php |
|---|---|---|
| 1-3 | eligible order → On hold, Pending badge, send scheduled once | 1-3, 1b |
| 4-5 | order details + confirmation request payloads | 4-5 |
| 6 / 7 | YES / NO | 6, 7 & 18 |
| 8 | recipient unavailable (sync + async) | 8 |
| 9 | temporary failure (timeout, 503, 429) | 9 |
| 10 | authentication failure | 10 |
| 11 | duplicate / delayed webhook | 11 |
| 12 | invalid signature, forged payload, wrong sender | 12 |
| 13 | expired / superseded request, closed orders | 13 |
| 14 / 15 | admin Confirm / Decline | 14-15 |
| 16 | no-response timeout | 16 |
| 17 | prepaid orders | 17 |
| 18 | stock restoration (delegated) | 7 & 18 |
| 19 / 20 | HPOS / legacy wiring | 19-20 |

Exit code is non-zero when any check fails.

## 2. Manual test script (real WooCommerce, Meta test number)

Prerequisites: staging site on HTTPS, WooCommerce with COD enabled, OrderCanon configured with Meta's **test phone number** and your own WhatsApp number added as an allowed recipient, both templates approved, webhook verified, *Debug logging* on. Repeat the whole script once with **WooCommerce → Settings → Advanced → Features → Order data storage = HPOS** and once with **legacy posts storage** (scenarios 19/20).

1. Place a COD order with your phone number. Expect: order status **On hold**, badge **Order Pending**, order note "WhatsApp messages scheduled" (Action Scheduler: *Tools → Scheduled Actions*, group `ordercanon`).
2. WhatsApp shows the details message, then the confirmation message with **YES – Confirm Order / NO – Cancel Order**. Order meta shows message IDs; Diagnostics → events show `sent` / `delivered` receipts.
3. Tap **YES**. Expect: **Order Confirmed**, status **Processing**, *not* shown as paid (no "Paid on" date), thank-you reply. Tap NO afterwards → reply "already recorded", nothing changes.
4. New order → tap **NO**. Expect **Order Declined**, status **Cancelled**; confirm the product stock increased (scenario 18).
5. Recipient unavailable: place an order with a number that has no WhatsApp (or a number Meta rejects with 131026). Expect **Couldn't Reach on WhatsApp**, status stays **On hold**, no e-mails from OrderCanon. On the order screen click **Confirm Order** (→ Processing) and repeat with **Decline Order** (→ Cancelled). The buttons must not appear for any other state.
6. Temporary failure: switch off outbound network for PHP (or use a wrong API version host) and place an order. Expect order stays Pending / On hold, a retry in Scheduled Actions, a note naming the cause, and an entry under *Recent API errors*. Restore the network → retry succeeds.
7. Authentication failure: save an invalid token, place an order. Expect Pending / On hold, note "authentication failure", **no** retry and **no** Couldn't Reach. Restore the token and press **Resend**.
8. Duplicate webhook: in Meta's webhook tool (or `curl`) re-send an identical signed YES payload → no second reply, no second note. Send an unsigned/mis-signed POST → HTTP 403, listed as "Rejected" in webhook events.
9. Expiry: set *YES / NO buttons valid for* to 1 day, set the order's `_ordercanon_expires_at` meta to a past time (works for both storage modes: `wp eval '$o = wc_get_order( ID ); $o->update_meta_data( "_ordercanon_expires_at", 1 ); $o->save();'`) and tap YES → ignored.
10. Timeout: set a custom timeout of 5 minutes, leave an order unanswered. Run the Scheduled Action. Expect the **No response yet** note under the badge and in the *Order Pending – no response* filter; status still On hold, state still Pending.
11. Prepaid: untick *COD-only*, enable BACS, place a BACS order (status On hold, unpaid) and tap YES → **Order Confirmed** but status stays **On hold**, no paid date. Mark the payment received (Processing) and re-test with a paid order.
12. Orders list: confirm four badge colours, the *All confirmation states* filter (each value) and the **Dashboard** counter links, in both storage modes.
