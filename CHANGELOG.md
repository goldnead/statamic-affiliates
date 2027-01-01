# Changelog

## [Unreleased]

### Fixed

- The "create partner", "create rate" and "create JV contract" pages showed an HTTP 500 while the migrations had not run. They now show the setup screen.
- Partner, rate and JV contract detail pages showed an HTTP 500 while the migrations had not run. They now show the same setup screen as the listings.
- A payout list whose sum changed between the CSV export and "mark as paid" was marked paid in full, although the old sum had been transferred. The first export now fixes the sum of a list: later exports repeat it, the list is not dissolved any more, and the difference is carried to the next list as its own row, in either direction.

### Upgrading

- Run `php artisan migrate`: `affiliate_payouts` gets `exported_at` and `exported_cent`. Lists exported before the update carry no recorded sum; mark those already transferred as paid before further refunds come in.

## 0.3.2 — 2026-12-23

### Fixed

- A refund that fails at the provider after it was booked gives the commission back. Before, the partner lost it for good. A commission already paid out gets a positive row (`clawback` with a positive amount, shown as "Credit") the next payout list adds. Commissions cancelled by hand and charged-back payments are not touched. Needs statamic-payments 1.33 or later, which reports the failure.
- `affiliates:book {payment} --reverse` also catches up a failed refund the listener missed.
- `affiliates:book` works on the payment as it is, under a lock. A refund, a failed refund or a chargeback arriving while it ran could be overwritten.
- A refund that reaches the site before the payment is booked is taken off the commission. Before, the partner got the full commission. A payment already refunded in full or charged back earns none: its commission is booked at zero, so a refund that fails later gives it back without a second `PaymentPaid`.
- The commission mail names what is left after a refund that came first, in the subject and the text. Before, it named the full amount. Nothing left, no mail.
- `CommissionEarned` is dispatched after the booking and the refund are committed, and carries both (`amount_cent`, `reversed_cent`). A commission booked at zero sends neither `CommissionEarned` nor `CommissionReversed`; it sends `CommissionEarned` if its refund fails later. A listener that throws is logged and no longer stops the ones for the other commissions.
- A joint-venture commission is not given back in part when its contract was changed, switched off or deleted since the sale: which lines it was for is no longer known. It is logged for a check by hand. Once nothing is refunded any more, it comes back in full.

## 0.3.1 — 2026-12-22

### Fixed

- Delivery charges earn no commission. Orders with a shipping line paid partners and joint-venture partners a share of the postage, and a fixed commission could be booked against the shipping line.
- A refunded delivery charge takes no commission back. A refund of goods takes back the full share for those goods. Refunds without line details, made at the provider, are spread evenly as before.
- A refund of one of several products takes back the commission of that product. It took back an average over the whole order, which is wrong as soon as products earn different percentages. Joint-venture shares follow the products the contract covers.

### Upgrading

- No migration. Commissions already booked are not changed.

## 0.3.0 — 2026-11-30

### Fixed

- Payout lists: `build()` now claims the commissions atomically and checks how many rows it got. When a concurrent run listed them first, no phantom payout with the full amount is created (it was paid twice through the CSV before).
- Payout lists: the amount is summed again after the claim. A partial refund between reading the rows and claiming them is taken into account: the payout is corrected, or dissolved when nothing (or less than the minimum) is left.
- Payouts held back (nothing payable, below the minimum, partner missing or rejected) are logged with the partner, the amount and the reason.
- Cancelling a commission by hand no longer touches a claw-back row. The Control Panel reports "nothing cancelled" instead of a false success when a cancel changed nothing.
- `affiliates:book` no longer books a refunded or charged-back payment.
- A refund or chargeback that could not be applied is logged with the payment id, the event and the full exception. New `affiliates:book {payment} --reverse` catches up what the listener missed.
- A referral to a partner who is not active is logged with the partner and the payment. Nothing is booked for it, as before.
- A plan switch without a findable first payment is logged with the payment and the subscription. It still earns no commission.
- The payout CSV answers 404 for an unknown payout id, instead of an empty file. A payout whose partner is missing is logged.
- A rejected or suspended partner who applies again gets an error message, not "application pending". An invitation says whether it expired, was sent to another address, or the account already has a partner access.
- A partner mail that does not go out (invitation, approval, status change) is logged with the partner id, without the address. The Control Panel shows an error instead of a success message.
- A partner moment the webhook manager has no trigger for is logged with the trigger name.
- A consent check that throws is logged. No cookie is set for that visit, as before.

### Changed

- `affiliates:book` on a part-refunded payment books the full commission first and then reverses the refunded share, so the ledger matches the payment.
- `Ledger::cancel()` returns `bool`: `false` when nothing was cancelled (a claw-back row, or a commission already reversed). It returned nothing before.

### Upgrading

- No migration, no new config key. The Control-Panel bundle is unchanged (no change under `resources/js`, no `dist`). New translation keys in `resources/lang/de` and `resources/lang/en` (`cp.php`, `messages.php`).
- Minor, not patch: `affiliates:book --reverse` is a new option, and three existing behaviours change for callers. `affiliates:book` on a refunded or charged-back payment now exits with `FAILURE` and books nothing. The payout CSV route answers 404 for an unknown payout id. `Ledger::cancel()` returns `bool`.

## 0.2.2 — 2026-11-16

### Changed

- The package download no longer contains `art/` and `MARKETPLACE.md` (`export-ignore`). No code change, no migration, no new config key.

## 0.2.1 — 2026-10-17

### Changed

- Settings: the addon now declares `settingsNavParent()` (`[section, name]` of its own Control Panel navigation entry). With statamic-brand-context 1.16 or newer its settings show as the sub-item "Einstellungen" under that entry; addons without a navigation of their own share one "Addon-Suite" page under Settings. Older brand-context versions ignore the method and keep the previous layout.

### Upgrading

- No migration, no new config key.

## 0.2.0 — 2026-09-24

### Upgrading

- No migration, no new permission.
- **With statamic-webhook-manager 2.10 the commission and partner moments appear there as
  triggers.** Nothing to do if you want that. To switch it off, set
  `affiliates.webhook_manager.enabled` to `false` (env `AFFILIATES_WEBHOOK_MANAGER`). Without the
  webhook manager nothing changes.

### Added

- **Webhook Manager triggers.** With `goldnead/statamic-webhook-manager` installed,
  `affiliates.commission_earned`, `affiliates.commission_reversed`, `affiliates.partner_applied`
  and `affiliates.partner_approved` appear there as triggers (the automations handles), labelled in
  German and English. Each body is a chosen list of fields, never a row: no payout method or
  details, no invitation token, no notes. Every body carries `event`, `occurred_at`, `brand`
  (`id`, `handle`), `subject_type` and `subject_id`. Delivered in the brand of the row. List per
  trigger in the README.
- Every body carries `event_id` (`sha1` of handle, row and its own time; for a reversal also the
  amount taken back so far), the same when the same moment is told twice; `occurred_at` and the
  manager's event time are the row's own time, not the time of sending.
- Handed over after the surrounding database transaction commits, never after a rollback (the
  ledger reverses commissions inside one).
- A row naming a brand that cannot be set is not delivered at all (logged), instead of going out
  through the current brand's hooks.
- README: order between triggers is not guaranteed (`affiliates.commission_reversed` can arrive
  before `payments.refunded`); sort by `occurred_at`, deduplicate by `event_id`.
- Config `webhook_manager.enabled` (`AFFILIATES_WEBHOOK_MANAGER`, default on).
- The coupling is optional: composer `suggest`, the manager's classes are checked by name before
  anything that implements its interface is loaded, and registration retries at the end of the
  booted queue. A new test boots the addon in its own process with the manager hidden.

## 0.1.0 — 2026-09-23

First version.

### Installing
- `composer require goldnead/statamic-affiliates`, then `php artisan migrate` and
  `php artisan affiliates:install` (the promotional material collection).
- Schedule `affiliates:release` (with `->withoutOverlapping()`): it approves commissions whose hold
  period is over. The Control Panel screens do it too when opened.
- With statamic-consent, add a service with the handle `affiliates` to
  `config/statamic-consent.php` so the banner can ask before the referral cookie is written.
- Give roles the permissions they need: `view affiliates`, `manage affiliates`,
  `manage affiliate payouts` (payout details and methods), and the settings permission.
- Requires statamic-brand-context 1.14+. Nothing is attributed without statamic-payments 1.24+
  (suggested, not required); statamic-offers (partner coupons) and statamic-consent are optional.

### Added
- Partners with sign-up (manual or automatic approval), invitation from the Control Panel, suspend
  and reject; link codes unique on the host; payout details stored encrypted.
- Tracking link `?ref={code}` on every page and `/!/affiliates/go/{code}`; referral in an
  encrypted cookie only with consent (statamic-consent or site-managed), session fallback for the
  visit; first or last click; configurable life; clicks counted once per visit without IP.
- Attribution from statamic-payments: the referral is written while the checkout request creates
  the payment; `PaymentPaid` books; renewals and follow-up offers inherit it.
- Coupons that belong to a partner count as a referral without a cookie, and beat another link by
  default (X3).
- Commission per product: percent of net or fixed, renewals none / first n / all with their own
  percentage, bumps and upsells per product, partner override, self-referral guard, VAT.
- Hold period, release command, refunds and chargebacks reverse proportionally, claw-back rows
  after payout.
- Joint-venture contracts: percentage of net per product set, own rates for bumps and upsells,
  renewals switchable, term (X2).
- Payout lists per partner and currency with minimum, CSV export, mark as paid.
- Control Panel: partners, partner detail, commissions, payouts, rates, JV contracts; settings in
  the suite settings screen; four permissions.
- Front end: `{{ affiliates:* }}` tags and an overridable partner area view; promotional material
  collection.
- Mails to partners on commission, invitation and approval through the brand's sender identity.
- Events `CommissionEarned`, `CommissionReversed`, `PartnerApplied`, `PartnerApproved`.

### Settlement and attribution rules
- A refund after payout takes back only what was paid out; open payout lists are recomputed on
  refunds and cancellations and summed afresh when marked paid.
- An open payout list that a refund or cancellation drives to zero, below zero or below the
  minimum is dissolved; its rows wait for the next list. Only a positive list can be marked paid.
- Sales count only paid first payments; conversion counts link sales per click, capped at 100 %.
- Coupon codes are unique per brand; an ambiguous code attributes to nobody. The partner screen
  flags codes offers does not know.
- Plan switches (`meta.subscription_change`) are renewals of the subscription's first payment
  and earn, but are no cycle: "the first n" renewals count paid, unrefunded renewals only.
- Refunded sales and own purchases do not count as sales in the partner's figures.
- `commissions.partner_rate` (`main` by default) and `jv.stack_with_referral` (off by default).
- Commissions carry the sale date (`sold_at`) apart from the booking date. CSV amounts with a
  decimal comma in German. Payout table in six columns.
- Invitations expire (`signup.invite_days`) and bind only to the invited address. Payout details
  in the CP only with `manage affiliate payouts`; without it the payout method is locked too, and
  PayPal addresses are masked as `cl•••@•••`.
- The `go` link notes the referral itself, so it works behind full static caching; the partner
  screen shows it with a note on static caching.
- Claw-back rows read "offset" instead of a zero base.
- `affiliates:install` gives the material image field an asset container
  (`materials.container`, or the site's first) and repairs an existing blueprint without one. An
  unreadable image is logged and left out instead of taking the partner area down.
