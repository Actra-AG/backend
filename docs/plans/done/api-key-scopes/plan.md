# API keys with scopes

ActiveCollab task #21 of "Composer: actra/backend". Audit finding S12 (09.12.2026): an API key has all rights of its
user. Until this is done, a project gives each API client its own API user with one group.

## Goal

An API key can be limited to some of the rights of its user. A project's API endpoint checks the rights of the
returned `MyAuthUser` as today (`hasOneOfRights()`), so endpoints need no change: the user of a key has only the
rights of the key.

## Today

- `auth_api_keys`: one key per user (primary key `user_id`), `public_id`, hash, `expires_at`, `last_used_at`.
- `ActraBackend::authenticateBearerOrThrow()` returns a `MyAuthUser` with the `accessRightCollection` of the user
  (from its groups, `auth_group_right`).
- Keys are created on the confirmation pages `userGenerateApiKey` and `profileGenerateApiKey` (`ConfirmationView`
  with the field `ApiKeyExpiryField`), logged as `AuditActionEnum::API_KEY_CREATED`, and announced by mail
  (`EmailSecurityNotice::sendApiKeyCreated()`).

## Design

1. **Storage:** new table `auth_api_key_rights` (`user_id` → `auth_api_keys.user_id` with `ON DELETE CASCADE`,
   `right_name` → `auth_rights.name` with `ON DELETE CASCADE`, primary key on both). A new key replaces the rows of
   the old one in the same transaction as the key.
2. **Rights of a request:** the rights of the key **intersected with** the user's current rights, on every request.
   A right the user loses (group change) is gone from the key at once; a right the user gets later is not added to
   the key.
3. **Keys before the release:** the update copies the user's current rights to them (see Decisions).
4. **Selection:** a `CheckboxOptionsField` "Rechte" on both confirmation pages, with the rights of the user (titles of
   `auth_rights`), like the groups in `UserModForm`. At least one right must be ticked. A manager can only select
   rights of the user, never more.
5. **Display:** the user page and the profile show the rights of the key next to its expiry date.
6. **Audit and mail:** `API_KEY_CREATED` gets a detail with the selected rights (`AuditDetailEnum`); the security
   mail names them.
7. **Library API:** `DbAuthApiKey` gets the list of right names; `MyAuthUser` gets the reduced
   `AccessRightCollection` from `authenticateBearerOrThrow()` (no new public method needed by projects).

## Decisions

- **Existing keys** (Christof, 12.12.2026): `db/updates/<version>.sql` copies the user's current rights to each
  existing key (same effect today; later group changes no longer widen the key).
- **Default of the selection on the page** (Christof, 12.12.2026): none ticked, the creator has to choose.
- **Several keys per user now** (Christof, 12.12.2026): few projects use API keys yet, so both changes go into one
  release instead of a later plan. Each key has a name; at most 10 per user (`MAX_KEYS_PER_USER`, assumption).
- **Version** (Christof, 12.12.2026): v8.0.0 (changed repository API, paths and templates). First project after the
  release: actra.domains; its existing keys must not lose anything (they get the rights their user has today).

## Steps

1. Schema: `db/schema.sql`, `db/updates/<version>.sql` (table, foreign keys, the copy of the existing rights).
2. Repository: `DbAuthApiKeyRepository::createForUserId(rights:)`, reading the rights with the key (one query, no
   query per key in tables).
3. `authenticateBearerOrThrow()`: intersection, an empty result is refused like an inactive user (audit log
   failure reason).
4. Confirmation pages: field, validation (only rights of the user, at least one), texts de/en/fr/it in
   `CommonMessages` (or `UserMessages`/`ProfileMessages`), `MessagesTest`.
5. User page and profile: show the rights of the key (template change: frontend review).
6. Audit detail and security mail.
7. Tests: repository (create, replace, cascade on deleting a right or the user), bearer (intersection, lost right,
   empty result refused, existing keys after the update), confirmation pages (foreign right refused), `ViewRenderTest`.
8. Docs: `docs/users.md` (API keys), `README.md` (features), `UPGRADE.md`.

## Frontend review

- `src/view/backend/html/user.html`, `src/view/backend/html/profile.html`: rights of the key.
- Confirmation pages `userGenerateApiKey`, `profileGenerateApiKey`: new checkbox list.

## Handover (12.12.2026, done in v8.0.0)

- Done as designed, plus several keys per user: `auth_api_keys.id` and `name`, `auth_api_key_rights`,
  `db/updates/8.0.0.sql`; `DbAuthApiKey::getEffectiveRights()` in `authenticateBearerOrThrow()` (audit reason
  `no_rights`); `NewApiKeyFields`, `ApiKeyIssuer`, `ApiKeyList`; one remove page per key
  (`userRemoveApiKey-{ID}-{public ID}`, `profileRemoveApiKey-{public ID}`); `DbAuthRightRepository` for the titles.
- Checked by hand: the update script on the v7.0.0 schema with two keys (user in two groups, user with one right):
  both old bearer tokens are accepted with exactly their user's rights; expiry, last use and public ID unchanged.
- Security mail unchanged (no key name or rights in the mail).
- Frontend review: `user.html` and `profile.html` list the keys as a plain `<ul>` (no class) in the `dd` of the API keys,
  with `<strong>` name and a remove link per key, and the text "at most 10 keys"; the confirmation pages
  `userGenerateApiKey` and `profileGenerateApiKey` have a name field and a checkbox list of rights.
