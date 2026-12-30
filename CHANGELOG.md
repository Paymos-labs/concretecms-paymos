# Changelog

## [Unreleased]

## [1.0.3] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)

## 1.0.2 - 2026-12-09

### Fixed
- Removed direct `unlink()` filesystem call from `Controller::uninstall()` for Concrete CMS Marketplace PRB linter compliance, relying exclusively on Concrete CMS's Config repository API (`save($key, null)` + `clear()`).
- Bumped package version and `User-Agent` to `paymos-concretecms/1.0.2`.

## 1.0.1 - 2026-12-09

### Changed
- Standardized all HTTP error responses from `/paymos/checkout` and `/paymos/webhook` on Paymos's canonical RFC 9457 `ProblemDetails` format (`Content-Type: application/problem+json; charset=utf-8` with `type`, `title`, `status`, `detail`, and `code` fields; removed legacy `{"error": ...}` envelopes).
- Sanitized and redacted server-side checkout error logs so API/webhook secrets and control characters are never written to logs, while guaranteeing static safe `detail` strings over HTTP with zero exception-message leakage.
- Bumped package version and `User-Agent` to `paymos-concretecms/1.0.1`.

## 1.0.0 - 2026-12-09

### Added
- Initial Concrete CMS 9.x (`paymos_payments`) release supporting PHP 8.1+.
- Canonical Paymos Merchant API client (`PaymosClient`) with HMAC-SHA256 request signing (`X-Request-Timestamp` and `Authorization: HMAC-SHA256`), 5 supported crypto assets (4 stablecoins: USDT, USDC, USD1, DAI + gold-backed XAUT), 45 fiat currencies, 13 deposit networks (11 withdrawal networks; NEAR and SUI deposit-only), SSRF-hardened base URL checks, and HTTPS-only `payment_url` validation.
- Tamper-protected `paymos_payment_button` block type with Doctrine XML 0.5 schema, Concrete CMS CSRF token, server-side HMAC-SHA256 `CheckoutSigner`, strict UTF-8 and line-break normalization, and disabled block output caching (`$btCacheBlockOutput = false`).
- Dashboard Settings single page at `/dashboard/system/paymos/settings` with CSRF protection, input validation, read-only webhook endpoint display, and non-echoing secret preservation.
- Route controllers and testable service handlers for `POST /paymos/checkout` and `POST /paymos/webhook` (1 MiB body limit, dual-`v1` webhook signature verification with 300s replay protection, `on_paymos_webhook_verified` event dispatch, and `X-Content-Type-Options: nosniff`).
- Standalone PHP conformance and security test suite (`tests/run.php`), GitHub Actions CI matrix (PHP 8.1-8.4), and PRB marketplace ZIP packaging script (`scripts/build-zip.sh`).
