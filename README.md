# Honest Cart Recovery — PoC skeleton

> ⚠️ **WORKING NAME.** "Honest Cart Recovery" is **not** trademark/domain/.org-slug
> checked. Do the Namens- & Markenprüfung (see vault `CLAUDE.md`) **before** this becomes
> the real product. This repo is a PoC spike to answer one Go/No-Go question.

**Vault docs:**
- Strategy / decision: `02 Projekte/Rebuild-Target — Honest Cart Recovery`
- Technical PoC plan: `02 Projekte/Honest Cart Recovery — Tracking-Engine PoC`
- How it was found: `04 Ressourcen/SaaS Rebuild Radar/Rebuild-Decisions-Log`

## The wedge

Every cart-recovery incumbent counts `add_to_cart` raw and gets flooded by bots / direct-API
calls → **fake abandoned carts**, inflated numbers, ruined ROI, broken trust
(*"faker than fake… thousands of fake carts to scam you into buying PRO"* — real reviews).

This plugin only counts a cart as a **real, recoverable abandon** when there's evidence of a
genuine human session, and reports **revenue you can trust** (real completed orders only).
Pay-once, self-hosted, send through the store's own SMTP.

## Go/No-Go status: ✅ PASS (core proven)

The make-or-break question was: *can "real human abandon" be separated from "bot/direct-API
noise" cleanly and provably?* The tested classifier (`tests/classify_test.php`, **13/13 green**)
shows:

| Traffic class | Result |
|---|---|
| real browser (JS + pageview + interaction + realistic dwell) | `verified` → counts + mailable |
| curl / direct add-to-cart POST | `suspicious` → filtered, no mail |
| headless-with-JS but robotic (no pageview/interaction, instant) | `suspicious` → filtered |
| **real user with JS disabled** (pageview + interaction + dwell, no token) | `started` → **NOT hard-filtered** |
| datacenter-origin with forged signals | `suspicious` (reputation hard cap) |

The key nuance: a **layered confidence score**, not a JS hard-gate — so genuine no-JS/privacy
users aren't burned (they fall to low-confidence, not into the bot bucket).

## Run the test suite (no WordPress needed)

```bash
./run-tests.sh
# or a single file:
docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/classify_test.php
```

**44 unit assertions, all green:** tracking trennschärfe (13) · revenue reconciliation (12) · mail sequencing (10) · Ed25519 license (9).

Plus a **real WordPress + WooCommerce integration test** (plugin activates, tables install,
classifier/upsert/reconcile/license/dashboard run against real `$wpdb`):

```bash
cd tests/integration && ./run.sh
```

Plus a **real-browser E2E** (`tests/e2e/run.sh`): a served WooCommerce store + a real
Chromium (Playwright) that loads the product page (runs beacon.js for real) and adds to
cart → classified **verified**, while a curl direct add-to-cart → **suspicious**. This test
caught a real bug — a headless/bot User-Agent was hard-killing sessions that had already
passed the JS-execution proof; UA is now only a weight, not an override (see CartClassifier).

## Layout

```
honest-cart-recovery.php     WP bootstrap (header, PSR-4 autoloader, activation/deactivation, boot)
src/
  Plugin.php                 WP glue: beacon, REST, add_to_cart, recovery, cron, admin wiring
  Tracking/
    SignalBundle.php         value object of the raw signals            (pure PHP, tested)
    CartClassifier.php       signals → confidence score → status        (pure PHP, tested)  ← the wedge
    Classification.php       result + human-readable reason trail       (pure PHP, tested)
    TokenIssuer.php          HMAC session token = JS-execution proof     (pure PHP, tested)
    CartRepository.php       $wpdb persistence (3 tables), signal gather (WP glue)
  Recovery/
    RecoveryToken.php        signed one-time recovery-link token         (pure PHP, tested)
    RevenueReconciler.php    attributions → trustworthy recovered rev.   (pure PHP, tested)  ← the trust core
    Attribution.php / ReconciliationResult.php   value objects          (pure PHP, tested)
    Recovery.php             capture token → attribute order → reconcile (WP glue)
  Mail/
    SequencePlanner.php      which recovery step is due now              (pure PHP, tested)
    Templates.php            per-step subject/body + placeholder render  (render pure, tested)
    Mailer.php               send sequence via wp_mail (BYO-SMTP), cron  (WP glue)
  Admin/
    Dashboard.php            WooCommerce submenu: revenue + filter bucket + `hcr_dashboard_after_revenue` hook (WP glue)
assets/
  beacon.js                  storefront: mint token + report pageview/interaction
tests/
  classify_test.php          tracking trennschärfe (13)
  reconcile_test.php         recovery token + revenue reconciliation (12)
  sequence_test.php          mail-sequence timing (10)
  license_test.php           Ed25519 license validation (9)
  integration/               real WP + WooCommerce end-to-end (docker-compose + wp-cli, 16)
```

## Free core vs Pro add-on

This is the **free core** (WordPress.org-ready): honest tracking, revenue reconciliation,
a single recovery reminder, and the transparent dashboard. **No license code, no phone-home,
no gated paid code** — the free feature is complete on its own.

The paid **multi-step sequence** + license backend live in a separate off-site plugin,
`../honest-cart-recovery-pro`, which extends this core purely via public hooks:

- `hcr_mail_sequence` (filter) — Pro returns the full 1h/24h/72h cadence when licensed.
- `hcr_dashboard_after_revenue` (action) — Pro renders its license box here.

## Built

- ✅ Honest-tracking engine (verified / started / suspicious) — Go/No-Go proven.
- ✅ Revenue reconciliation: signed recovery-link token → order attribution → real paid-order audit.
- ✅ Recovery email sequence via `wp_mail` / BYO-SMTP (no sending infra), WP-Cron driven.
- ✅ Editable per-step email templates (subject/body, `{recovery_link}`/`{site_name}` placeholders);
  editor rows track the active sequence length (1 free / 3 with Pro).
- ✅ Admin dashboard: reconciled revenue + transparent "why filtered" bucket.
- ✅ Free-core / Pro-add-on split (Pro = Ed25519 Lifetime license + full sequence, via hooks).
- ✅ Proven end-to-end on real WordPress 7.0.1 + WooCommerce (core + pro integration test, 19 assertions).

## Not built yet (next)

- ESP delivery (Postmark/SES) instead of `@mail()` in the license server, for reliability.
- Optional ASN reputation lookup (kept off by default — no external calls).
- Before selling: prod keypair, Lemon Squeezy product + variants, and the trademark/domain/
  .org-slug check for the final product name (working name only).
```
