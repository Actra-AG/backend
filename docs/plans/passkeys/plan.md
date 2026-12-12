# Plan: login with passkeys (WebAuthn)

ActiveCollab: actra.domains [#34 "Login mit Passkeys (WebAuthn) als Alternative zum E-Mail-Code"](https://app.activecollab.com/208087/projects/1116?modal=Task-31447-1116)

**Status: open (2026-12-12).** Plan written, not started. Request: Philip (Onlime GmbH, registrar of actra.domains) on
2026-12-08 asked for something more convenient than the login code by email; we answered that passkeys are planned.

## Goal

Every application on `actra/backend` (actra.domains first) offers passkeys as a login: a user registers one or more
passkeys in the profile and signs in with them, without an email code. The login code by email (and the optional
password) stays as the fallback and for the first login.

## Current state (v8.1.0)

- Login: `login` (email → one-time code, `loginToken`), optional password (`loginPassword`, `profileCreatePassword`,
  `profileChangePassword`, `profileRemovePassword`), shared login across applications (`loginShared`,
  `SharedLoginSession`, yuf `SharedLogin`), rate limit of code requests.
- Profile: language, password, API keys (`profileGenerateApiKey`, `profileRemoveApiKey`).
- Users in the `users` table of each application (`db/schema.sql`, updates in `db/updates/<version>.sql`).

## Design

- **Library:** server-side verification with a small, dependency-free library (candidate `lbuchs/webauthn`, MIT;
  alternative `web-auth/webauthn-lib`, which pulls in Symfony components). Decide after a short spike: PHP 8.5
  support, maintenance, attestation `none` is enough (no device attestation needed).
- **Relying party:** RP ID = the host of the application (e.g. `actra.domains`); a passkey works only for that host.
  Local DDEV (`*.ddev.site`) works because browsers allow WebAuthn on HTTPS hosts.
- **Data:** new table `user_passkeys` (`id`, `user_id`, `credential_id` (unique, base64url), `public_key`,
  `sign_count`, `transports`, `name` (e.g. "MacBook"), `created`, `last_used`), cascade delete with the user. Update
  file `db/updates/<version>.sql` and `db/schema.sql`; each application runs it (UPGRADE: **Database**).
- **Register (profile):** page "Passkeys" in the profile: list (name, created, last used), "Passkey hinzufügen"
  (challenge in the session, `navigator.credentials.create()` with `residentKey: required`, `userVerification:
  required`), "Entfernen" with confirmation. Only for a logged-in user whose login is recent (e.g. within 10 minutes,
  else a new email code), and an email to the user after a passkey is added ("Neuer Passkey …").
- **Login:** button "Mit Passkey anmelden" on `login` and conditional UI (passkey suggestions in the email field,
  `autocomplete="username webauthn"`). Discoverable credentials, so no email needed first. Verify signature,
  challenge, origin, RP ID, user verification; update `sign_count` and `last_used`; then the same login path as the
  email code (session, `SharedLoginSession`, audit log, `LoginContinuation`).
- **JavaScript:** one small module in the backend assets (base64url, create/get, form post); no inline script (CSP).
- **Security:** challenges single-use with expiry; rate limit failed passkey logins like the code requests; audit log
  entries for add, remove and login; an admin can remove the passkeys of a user (user page).
- **Texts:** de/en (and the other languages of the backend), short help text: what a passkey is, that the email code
  still works.

## Steps

1. Spike: library choice, register and login on local DDEV in Chrome and Safari (Touch ID), iPhone.
2. Table, repository, profile page "Passkeys" (add, list, remove), email after adding.
3. Login with passkey (button and conditional UI), audit log, rate limit.
4. Admin: show/remove passkeys on the user page.
5. Tests (verification with recorded fixtures, challenge expiry, sign counter), `UPGRADE.md` (**Feature**,
   **Database**), minor release of actra/backend.
6. actra.domains: update actra/backend, run the update file, check in the browser; tell Philip (Onlime).
7. Frontend review: new templates (profile page "Passkeys", login button) for Sascha.

## Open questions

- Passkeys also for the shared login across applications (one passkey per host, so per application)?
- Allow a passkey-only account (no email code at all), or always keep the email code? Proposal: always keep it.
- Recent-login rule before adding a passkey: 10 minutes, or always a fresh email code?
