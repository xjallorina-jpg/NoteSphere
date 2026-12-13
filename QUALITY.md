# NoteSphere Quality Upgrade

This document maps the five requested software quality attributes (based on
ISO/IEC 25010) to concrete, **additive** changes in the codebase. No existing
page logic, query, route or feature was deleted or rewritten; the upgrade adds a
shared quality layer under `includes/` and wires it into the existing bootstrap.

| Quality attribute | Main files | Wired from |
|---|---|---|
| Security | `includes/security.php`, `includes/session.php`, `.htaccess` | `includes/db_config.php` |
| Reliability | `includes/reliability.php`, `health.php` | `includes/db_config.php` |
| Functionality | `includes/validation.php`, `404.php`, `health.php`, `api/index.php` | `includes/db_config.php` |
| Performance efficiency | `includes/performance.php`, `.htaccess` | `includes/db_config.php` |
| Compatibility | `includes/compatibility.php`, `assets/compat.js` | `includes/db_config.php`, `assets/dashboard-theme-head.js` |

Every include is guarded by a `NOTESPHERE_*_LOADED` constant, so it can be
loaded twice without redeclaring functions.

---

## 1. Security

**Goal:** reduce the attack surface without changing how pages authenticate or
authorise users.

**What was added**

1. **Safe response headers** - `ns_send_security_headers()` in
   `includes/security.php`, called once from `includes/db_config.php`:
   - `X-Content-Type-Options: nosniff`
   - `X-Frame-Options: SAMEORIGIN`
   - `Referrer-Policy: strict-origin-when-cross-origin`
   - `Permissions-Policy` (camera/microphone allowed for the app itself, so
     voice notes keep working)
   - `Cross-Origin-Opener-Policy`, `X-Permitted-Cross-Domain-Policies`,
     `X-XSS-Protection: 0`
   - `Strict-Transport-Security` only on HTTPS
   - removes the `X-Powered-By` version banner
   - optional conservative CSP via `SECURITY_CSP=1`

2. **Session hardening** - `includes/session.php` (`ns_start_session`):
   `session.use_strict_mode`, `use_only_cookies`, `cookie_httponly`, and longer
   session ids. Existing cookie lifetime/SameSite behaviour is unchanged.

3. **Rate limiter** - `ns_rate_limit()` (MySQL-backed, hashed IP buckets) and
   `ns_apply_auth_rate_limit()`, applied to POST requests on login, register,
   password reset and OTP pages. Defaults are generous (60 requests / 5 minutes)
   and configurable with `AUTH_RATE_LIMIT_MAX` / `AUTH_RATE_LIMIT_WINDOW`
   (`0` disables). It fails **open** if the database is unavailable.
   The existing admin lockout and the 5-failed-attempt block still run as before.

4. **CSRF helpers** - `ns_csrf_token()`, `ns_csrf_field()`, `ns_csrf_verify()`
   for new forms (existing forms already have their own tokens).

5. **Static-file protection** - `.htaccess` (Apache) and `.vercelignore`:
   blocks `.env*`, `*.sql`, `*.log`, `*.pem`, `*.ini`, `*.sh`, `*.bat`; blocks
   direct access to `includes/`, `database/`, `sql/`, `push-server/`,
   `storage/`; blocks PHP execution inside `uploads/`; blocks `.git`.
   `assets/*.sql` was added to `.vercelignore` so the local database dump can
   never be deployed.

**Why:** headers and file rules are cheap, global and do not touch page logic;
the rate limiter adds a second layer before the existing lockout.

**Verify:** load any page and check the response headers (`curl -I`), or open
`http://localhost/NoteSphere/assets/1notesphere_db.sql` - it must return 403.

---

## 2. Reliability

**Goal:** tolerate transient failures and make problems observable instead of
silent.

**What was added** (`includes/reliability.php`)

1. **Request id** - `ns_request_id()`, sent as `X-Request-ID` and included in
   every log line.
2. **Structured logging** - `ns_log()` writes JSON lines to
   `storage/logs/app-YYYY-MM-DD.log` (falls back to the system temp folder when
   the project folder is read-only, e.g. Vercel). Secrets and tokens are
   redacted; logging never throws.
3. **Retry with backoff** - `ns_retry()`; the database connection in
   `includes/db_config.php` now retries transient failures
   (`DB_RETRY_ATTEMPTS`, default 2).
4. **Safe transactions** - `ns_db_transaction()` (commit / rollback on error).
5. **Maintenance mode** - `MAINTENANCE_MODE=1` shows a friendly 503 page.
   Admins can bypass it with `?ns_bypass=TOKEN` when `MAINTENANCE_BYPASS` is set.
   `health.php` is always reachable.
6. **Health endpoint** - `health.php` returns non-sensitive JSON
   (database, uploads, logs, cache driver; PHP version/extension details only
   when `HEALTH_DETAILS=1` or `APP_DEBUG=1`) with HTTP 200 healthy /
   503 degraded. It answers with JSON even when the database is down.
7. **Graceful DB failure** - the existing friendly error page is kept; the
   connection error is now also logged with the request id.

**Why:** Most failures in production are transient (network, database limits)
or invisible (no log). These helpers make both cases manageable.

**Verify:** `php health.php` (CLI) or open `/NoteSphere/health.php` in the
browser.

---

## 3. Functionality

**Goal:** complete and standardise behaviour that was missing, without changing
existing features.

**What was added**

1. **Branded 404 page** - `404.php`, used by `api/index.php` instead of plain
   text, so wrong URLs get a real page (works on Vercel and XAMPP).
2. **Directory index support** - `api/index.php` now serves
   `folder/index.php` when it exists (e.g. `/api/`) and keeps the old
   `website/index.php` fallback for other folders.
3. **Health endpoint** - `health.php` (also listed under Reliability).
4. **Validation helpers** - `includes/validation.php`:
   `ns_json_response()`, `ns_redirect()`, `ns_abort()`, `ns_valid_email()`,
   `ns_valid_int_id()`, `ns_clean_text()`, `ns_password_policy_errors()`,
   `ns_upload_error()`. Available to new code and used by the new endpoints.

**Why:** consistent 404/JSON/validation behaviour reduces bugs and makes new
features safer to add.

**Verify:** open a non-existent URL - you should see the NoteSphere 404 page
with HTTP 404.

---

## 4. Performance efficiency

**Goal:** reduce bytes sent and make slow code measurable.

**What was added**

1. **Cache API** - `includes/performance.php`: `ns_cache_get/set/remember()`.
   Uses APCu when installed, otherwise a request-local array. Nothing is
   cached automatically, so no stale data can appear.
2. **Cache headers** - `ns_send_cache_headers()` for responses that are safe
   to cache.
3. **Slow-query instrumentation** - `NsTimedPDOStatement` times prepared
   statements and logs anything slower than `DB_SLOW_LOG_MS` (default 1000 ms,
   `0` disables). It is a `PDOStatement` subclass, so all existing code keeps
   working unchanged.
4. **.htaccess** - gzip/deflate for text responses and `Expires` headers for
   static assets (images/fonts 30 days, CSS/JS 1 day; HTML/PHP stay uncached).
   On Vercel, static assets are already CDN-cached.

**Why:** compression and asset caching are the biggest safe wins; slow-query
logging tells you where to look before changing any query.

**Verify:** inspect `storage/logs/app-*.log` for `Slow query` entries, and check
`Content-Encoding: gzip` / `Cache-Control` on CSS/JS with `curl -I`.

---

## 5. Compatibility

**Goal:** run consistently across PHP versions, operating systems, extension
sets and older browsers.

**What was added**

1. **PHP version guard** - `includes/compatibility.php` shows a friendly
   "PHP update required" page (or CLI message) instead of a white screen on
   unsupported PHP (< 8.0).
2. **Polyfills** - `str_contains`, `str_starts_with`, `str_ends_with`,
   `array_is_list` and `mb_*` fallbacks when mbstring is missing.
3. **Extension diagnostics** - `ns_missing_extensions()` / `ns_compat_report()`;
   missing hard requirements are logged once. No extension is required beyond
   what the app already needed.
4. **UTF-8 default charset** for consistent text handling.
5. **Browser polyfills** - `assets/compat.js` (ES5 only) for
   `Object.entries/values/fromEntries`, `Array.flat/flatMap`,
   `Element.closest/matches`, `String.padStart/replaceAll`,
   `Promise.allSettled`, `Number.isFinite`, `structuredClone`.
   It is loaded by `assets/dashboard-theme-head.js` (so every dashboard page
   gets it), by `offline.html`, and it is cached by `sw.js`.

**Why:** compatibility problems usually appear as blank pages or broken
buttons on one device; these fallbacks keep the app usable and make the cause
visible.

**Verify:** open the site on an older browser/device; the console should show no
`undefined is not a function` errors for the polyfilled APIs.

---

## Configuration summary (all optional)

Add to `.env` (or Vercel environment variables):

```dotenv
DB_RETRY_ATTEMPTS=2
DB_SLOW_LOG_MS=1000
# NOTESPHERE_LOG_DIR=
MAINTENANCE_MODE=0
# MAINTENANCE_BYPASS=change-me
HEALTH_DETAILS=0
AUTH_RATE_LIMIT_MAX=60
AUTH_RATE_LIMIT_WINDOW=300
TRUST_PROXY=0
SECURITY_CSP=0
CACHE_TTL=300
```

Defaults are safe: no feature is disabled and no page behaves differently when
these variables are absent.

## Notes

- `storage/logs/` is created automatically and is git-ignored (`*.log`).
- The CSP is opt-in because the app still uses inline scripts and styles; enable
  it only after testing with `SECURITY_CSP=1`.
- If an Apache host disallows `.htaccess` overrides, the file is simply ignored;
  the PHP layer (headers, rate limit, logging) still works.
