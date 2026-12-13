# NoteSphere Panel Defense Guide

> How to explain the five quality attributes (ISO/IEC 25010) applied to
> NoteSphere. Everything here is backed by `QUALITY.md` and the actual code.

---

## 1. One-minute opening statement

> "Our system was evaluated against **ISO/IEC 25010**, the standard software
> quality model. I focused on five quality attributes: **Security,
> Reliability, Functionality, Performance Efficiency, and Compatibility**.
> Instead of rewriting the system, I added a shared quality layer in
> `includes/` that every page uses. No existing feature was removed, and every
> improvement can be traced to a specific file."

Key words to say early: **ISO/IEC 25010**, **quality attributes**, **additive**,
**no regression**.

---

## 2. Traceability table (memorize this)

| Quality attribute | Main evidence | What to say |
|---|---|---|
| Security | `includes/security.php`, `includes/session.php`, `.htaccess` | Headers, session hardening, rate limiting, file protection |
| Reliability | `includes/reliability.php`, `health.php`, `includes/db_config.php` | Retry, logging, request IDs, maintenance mode, health check |
| Functionality | `includes/validation.php`, `404.php`, `health.php`, `api/index.php` | Complete, consistent, standardised behaviour |
| Performance Efficiency | `includes/performance.php`, `.htaccess` | Compression, caching, slow-query measurement |
| Compatibility | `includes/compatibility.php`, `assets/compat.js` | Version guard, polyfills, UTF-8 defaults |

---

## 3. How to explain each attribute

For every attribute, use the same four-step formula:
**Definition → Problem → Solution → Evidence.**

### Security

- **Definition:** the system protects data and resists unauthorised access.
- **Problem:** a notes-sharing system stores student accounts, IDs, messages
  and uploaded files. A single exposed file or weak session can leak them.
- **Solution:** safe HTTP headers, hardened session cookies, a database-backed
  rate limiter on authentication pages, CSRF helpers, and file-access
  protection.
- **Evidence to show:** DevTools response headers; opening
  `assets/1notesphere_db.sql` returns **403**; `includes/` and `.env` are
  blocked.

### Reliability

- **Definition:** the system keeps working correctly, and failures are
  recoverable and observable.
- **Problem:** database/network failures happen, and without logs you cannot
  tell why a page failed.
- **Solution:** request IDs, structured logging, retry with backoff, safe
  transactions, maintenance mode, and a health endpoint that answers even when
  the database is down.
- **Evidence to show:** `health.php` JSON output; a sample log entry with a
  request ID.

### Functionality

- **Definition:** the system does what it is supposed to do, completely and
  consistently.
- **Problem:** missing pages showed plain text, directory URLs were not
  handled, and new code had no shared validation/response helpers.
- **Solution:** a branded 404 page, directory-index routing, reusable
  validation helpers, and the health endpoint.
- **Evidence to show:** open a wrong URL and show the 404 page with HTTP 404.

### Performance Efficiency

- **Definition:** the system uses resources (time, memory, bandwidth) well.
- **Problem:** large CSS/JS and repeated expensive work slow the system down,
  and slow queries were invisible.
- **Solution:** gzip and asset caching, a cache helper (APCu when available),
  and slow-query instrumentation.
- **Evidence to show:** DevTools shows `Cache-Control` on CSS/JS; explain the
  `Slow query` log format.

### Compatibility

- **Definition:** the system runs across different environments and devices.
- **Problem:** different PHP versions, missing extensions, and older browsers
  cause blank pages or fatal errors.
- **Solution:** a PHP version guard with a friendly page, polyfills for
  missing functions and browser APIs, and UTF-8 defaults.
- **Evidence to show:** `compat.js` loaded in page source; explain the
  graceful fallback instead of a white screen.

---

## 4. Three-minute demo script

1. **Homepage** – "The system works normally; nothing was removed."
2. **`health.php`** – "This reports database, uploads, logs and cache without
   exposing secrets."
3. **Wrong URL** – "Instead of plain text, the user gets a real 404 page."
4. **`assets/1notesphere_db.sql`** – "The database dump is blocked (403)."
5. **DevTools → Headers** – "Security headers are present; CSS is cached."
6. **`QUALITY.md`** – "Here is the full traceability for all five attributes."

---

## 5. Slide outline (10 slides)

1. Title and group members
2. Problem statement and objectives
3. Methodology: ISO/IEC 25010 quality attributes
4. Architecture: shared quality layer in `includes/`
5. Security implementation
6. Reliability implementation
7. Functionality implementation
8. Performance Efficiency implementation
9. Compatibility implementation
10. Results, demo screenshots, limitations, and future work

---

## 6. Panel Q&A bank

**Q: Why did you not just rewrite the system?**
> "ISO/IEC 25010 attributes interact. A rewrite could improve one attribute and
> break another. I used an additive approach so existing behaviour is preserved
> and each change is isolated and configurable."

**Q: Do you have automated tests?**
> "For this iteration I did syntax checks on all changed files and runtime
> checks through CLI and Apache. A formal automated test suite is the next
> step."

**Q: How do you know it is secure?**
> "It is layered: response headers, session hardening, rate limiting and file
> protection, on top of the existing CSRF checks and login lockout."

**Q: What are the trade-offs?**
> "CSP is opt-in because the app uses inline scripts; APCu is optional and
> falls back to request-local caching; the rate limiter fails open by design so
> a database problem cannot lock users out."

**Q: What is the biggest impact?**
> "Security and reliability, because source files and the database dump were
> previously reachable, and failures were difficult to trace."

**Q: What is your future work?**
> "Enable APCu, roll out CSP after testing, add database indexes based on the
> slow-query logs, and build an automated test suite."

**Q: Did you change the user experience?**
> "Only additively: a better 404 page, clearer maintenance page, and safer
> sessions. Existing pages and workflows behave the same."

---

## 7. Closing statement

> "In summary, the upgrade maps all five quality attributes to concrete,
> documented, non-destructive changes. Every improvement is in `QUALITY.md`,
> and the system keeps working even when an optional feature or extension is
> unavailable."

---

## 8. Evidence checklist before the defense

- [ ] `health.php` returns `status: ok`
- [ ] Wrong URL shows the 404 page
- [ ] `assets/1notesphere_db.sql` returns 403
- [ ] DevTools shows security headers
- [ ] CSS/JS responses show `Cache-Control`
- [ ] `storage/logs/` contains a sample log entry
- [ ] `QUALITY.md` is open or printed
- [ ] Screenshots of each demo step as backup
