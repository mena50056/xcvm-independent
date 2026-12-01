# Owner console security acceptance — 2026-12-02

Scope: the hosted platform owner console (`/manager/`). Production was not
deployed, no production owner factor was enrolled, and customer MAIN databases,
streaming processes, proxy services and Ollama were not modified.

## Delivered behavior

- Local authenticator QR/manual enrollment with password confirmation and a
  verified TOTP before activation. Encrypted secret at rest; no remote QR service.
- Password followed by an isolated, five-minute second-factor challenge. No
  snapshot, client receipt, security or provisioning access before completion.
- Ten one-use recovery codes, displayed once with copy/download and explicit
  acknowledgement. Regeneration invalidates the previous set.
- Authoritative server-side session revocation: one session, the current session,
  or all other sessions. Private hashed cookie identifiers and a 20-session cap.
- Thirty-minute request-idle and eight-hour absolute expiry, replay protection,
  throttling, version invalidation and bounded security history.
- Password changes preserve MFA. MFA/code/password changes end other logins.
  Root password recovery preserves MFA; an explicit root-only flag is required
  for break-glass removal after all factors are lost.
- Complete English, Arabic, French and Spanish text, English by default, saved
  language preference and Arabic RTL.

## Automated verification

Passed with the full GUI PHP 8.3 profile:

- `php tests/manager-security.php`: RFC 6238 SHA-1 vectors, replay, authenticated
  encryption/tamper rejection, missing-key refusal, recovery consumption, private
  state, session cap, revocation and bounded history.
- `python3 tests/manager-http.py`: five HTTP scenarios including CSRF/origin,
  no password-only access, recovery replacement, single/all/current revocation,
  password/MFA rotation, server-side expiry, legacy-session rejection, cancelled
  enrollment and expired challenges. Concurrent workers accept exactly one of
  two requests using the same recovery code. Password retries and IP changes do
  not reset the owner-wide factor throttle.
- `python3 tests/manager-recovery.py`: real root CLI in a disposable tree,
  preserved MFA on password reset, explicit break-glass validation and private
  receipt/account permissions; no service or OS-account changes.
- Existing manager core/deployment, hosted registry, UI registry and lifecycle
  regression checks; PHP lint and JavaScript syntax checks.

## TLS/FPM browser acceptance

An isolated loopback HTTPS fixture uses the real manager PHP-FPM service and a
certificate-specific SPKI pin. No global TLS-verification bypass was used.
The QA owner state/source were backed up before the update. Existing test panels
and customer setup records were retained.

The account page, challenge, enrollment dialog and recovery dialog were checked
in all four languages at 1440, 390 and 320 pixels. Screenshots were visually
reviewed; enrollment keys, QR images, passwords and recovery codes were masked.
No horizontal overflow, JavaScript errors or HTTP 5xx responses were observed.

Browser actions passed: enrollment, QR generation, recovery copy/download,
challenge persistence on reload, rejected TOTP replay, authenticator login on
mobile, recovery login, single-session revocation, recovery replacement, rejection
of old codes, ending all other sessions, password change with MFA and restoration
of the original QA password, disabling the QA factor, language persistence and
Secure/HttpOnly/SameSite/path-isolated cookies. A background-refresh race during
security rotation was reproduced, fixed, and covered by the complete repeated
browser flow. The QA owner was left with its original password and MFA disabled;
enrollment is available for later review. QA data was not removed.

## Deployment notes

Source push is distinct from production publication. Production remains on its
prior version until deployment is requested. Back up owner web-state including
`owner.json` and `security-key.json` together before publication. The first owner
login after upgrade is required again to create an authoritative session record.
See `hosted-ui/MANAGER.md` for operation and root recovery.
