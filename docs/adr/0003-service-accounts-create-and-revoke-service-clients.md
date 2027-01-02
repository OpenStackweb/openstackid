# 3. Service accounts create and revoke their own service clients

Date: 2026-12-23

## Status

Accepted

## Context

stream-api gives each digital sign its own identity (FN vault `sds/stream-api.md`, D54 and S8). A sign makes an RSA key pair that can't be exported and registers its public key with stream-api. When an admin approves it, stream-api creates a `SERVICE` client in the IdP for that sign, with that key and the scopes `signage/read` and `ably-token/create`. The sign then gets its tokens with `client_credentials` and `private_key_jwt` (RFC 7523). When the sign is replaced or revoked, stream-api deletes the client. S8 also expects that a retried create returns the same client for the same key, and that a 404 on delete means the client is already gone. Ticket: https://app.clickup.com/t/1k5eh57ddzx.

Before this change, only the web console could create a client:

- `ClientService::create()` needs a signed-in user, takes the console's payload, and makes that user the owner.
- `POST clients` on `routes/web.php` is a console route, behind the session.
- No API let a service create or delete a client, and nothing recorded which client created another one.

What the IdP already had and this change reuses: `ClientFactory`, `ClientCredentialGenerator`, `ClientPublicKey::buildFromPEM()`, `private_key_jwt` client authentication, the lock manager, `ClientService::delete()` (which revokes the client's tokens through the `oauth2.client.delete` event), the `service.account` middleware, and the `oauth2.endpoint` scope check.

## Decision

1. **Two endpoints on the OAuth2-protected API, for service accounts only.** `POST /api/v1/clients` creates a client, and `DELETE /api/v1/clients/{client_id}` deletes one. Both sit behind `service.account`, so a token of a user application answers 403, and they need the new scope `oauth2-clients/write` (API `clients`), so a token without it answers 403 too. The scope is not named `clients/write` because mailing-api already accepts that name to create, edit and delete its own clients, and resource servers match scopes by name (base-api-utils `oauth2_scope_required` compares the names and not the API), so a caller holding a `clients/write` of this API would get tokens mailing-api accepts. The migration `Version20261223150100` seeds the API, the scope and both endpoints. The calling service is the client of the access token, never a field of the request.
2. **A separate service, not a variant of the console's create.** `IServiceClientRegistrationService` (`ServiceClientRegistrationService`) owns `register()` and `revoke()`. `OAuth2ClientApiController` validates the body and calls it once. The console's `ClientService::create()` is not given a flag for this caller: the two operations differ in payload, authorization and owner rule.
3. **The created client is always the same kind.** It is a confidential `SERVICE` client with `token_endpoint_auth_method` `private_key_jwt`. `ClientCredentialGenerator` still generates a secret, as for every confidential client, but the response never carries it and it can't be used: the token endpoint accepts only the client's registered method (`ClientPlainCredentialsAuthContextValidator`). Its owner is the calling client's owner, and the new column `oauth2_client.created_by_client_id` records the calling client (a foreign key with `ON DELETE SET NULL`).
4. **Each caller has a fixed list of scopes it may give out.** `OAUTH2_SERVICE_CLIENTS_ALLOWED_SCOPES` is a JSON object from the caller's `client_id` to scope names (`config/oauth2.php`, `service_clients.allowed_scopes`, default `{}`). A requested scope must be in the caller's list, exist, be active, and not be a system scope; a scope assigned by groups must also be in an active scope group of the caller's owner, the rule the console applies when it adds a scope to a client. Otherwise the create answers 412. The new client gets exactly the requested scopes: the default scopes the factory adds, such as `openid`, are removed. A caller with no entry can't create anything.
5. **The caller sends the public key, and the key identifies the client.** The key must be an RSA public key longer than 1024 bits. It is stored in a canonical PKCS#8 PEM, with type `RSA`, use `sig`, the requested `alg` (`RS256` by default, any of `RS256` to `PS512`), the given `kid` (only letters, digits, blanks and `- . , / _`, as in the console, because the client editor shows it unescaped) or, when none is given, `app_name`, whose rule, as in the console, has no `<`, `>` or `=`, and valid from now for `OAUTH2_SERVICE_CLIENTS_PUBLIC_KEY_LIFETIME_YEARS` years (default 10). A key registered on any other client answers 412.
6. **A repeated create is safe.** If the caller already registered that key (also when it is sent with other line breaks or another PEM encoding), the answer is 200 with the existing client and nothing changes. The repeat's `app_name`, `scopes`, `alg` and `kid` are not applied, and the existing key is looked up before the caller's list of scopes is checked, so a retry still gets its client, with the scopes it got when it was created, after that list changed. The repeat is still checked as a request (the key must be valid and `alg` supported) and the caller must still be active, unlocked and have an owner. A new client answers 201. The create runs under a lock keyed on the canonical key, so two concurrent creates with one key make one client; the one that can't take the lock answers 412 and can retry. The lock expires after 30 seconds, so what guarantees one client per key is the key's fingerprint (SHA-256 of the canonical PEM, in `oauth2_asymmetric_keys.fingerprint`, unique): a create that runs past the lock and misses the client another create committed gets its insert refused by the index, and then answers as a repeat, 200 with that client for the same caller or 412 for another. This is the retry S8 expects.
7. **A caller can delete only the clients it created.** The delete calls `ClientService::delete()`, which removes the client with its keys and revokes its access and refresh tokens. It answers 204. Only a `client_id` that does not exist (unknown or already deleted) answers 404, because S8 reads a 404 as "already deleted". A client that exists but that the caller did not create answers 412 and is kept: another caller's, one made in the console, or one whose creator was deleted, which `ON DELETE SET NULL` leaves without a creator. A client that is still alive therefore never answers 404, at the cost of telling any caller with `oauth2-clients/write`, on the list or not, that a `client_id` exists.
8. **Errors follow the codebase's mapping.** A request whose content type is not JSON answers 400 (a JSON body that does not decode reaches the field checks and answers 412); a missing token 400; an invalid or expired token 401; a token of a user application or a token without `oauth2-clients/write` 403; a `client_id` that does not exist 404; and every validation or policy failure 412 (missing or invalid field, scope not allowed, invalid, weak or private key, key in use, `app_name` taken, caller inactive, locked or without an owner on a create, caller inactive or locked on a delete, lock contention, a delete of a client the caller did not create). The OpenAPI document describes both operations under the `Clients` tag with the scheme `OAuth2ClientsSecurity` (client credentials).
9. **A console command deletes any client (Sebastian, 2027-01-01).** `php artisan idp:delete-client <client_id> --reason=<why>` deletes one client, whoever owns it, through `ClientService::delete()`, so its tokens are revoked and its cache entry evicted as on any other delete. `--reason` is required; the reason and the operator (OS user and host) go to the log. It is for a client nobody else can delete, such as a sign's client whose creator is gone, and it needs shell access to the IdP.

### Alternatives considered

- **Dynamic client registration (RFC 7591).** Rejected: it lets anyone, or anyone with an initial access token, register a client of their choosing. Here a known service needs one narrow kind of client, with an owner and scopes it can't choose freely.
- **A flag on the console's `ClientService::create()`.** Rejected: that method depends on a signed-in user and the console's payload, and a flag would mix two authorization rules in one path (FN vault `patterns/software-design-patterns.md`). The cost is a second creation path to keep in step with the console's.
- **A fixed system user as owner.** Rejected (Sebastian, 2026-12-23): the client inherits the calling client's owner, so whoever owns stream-api's client also owns the clients it makes.
- **Any scope the caller itself holds.** Rejected (Sebastian, 2026-12-23): the limit belongs to the calling service, so a list per caller bounds what a compromised caller can hand out.
- **Key validity sent in the request.** Rejected (Sebastian, 2026-12-23): it is fixed by configuration, so a caller can't register a key that never expires.

## Consequences

**Enabled:**
- stream-api can create a sign's client when an admin approves the sign, and delete it on replace or revoke, without anyone using the console.
- A created client gets tokens with `client_credentials` and `private_key_jwt`; no secret leaves the IdP, and the private key never leaves the sign.
- `created_by_client_id` records which service made each client.

**Enabling a calling service in an environment:**
1. Run the migrations. `Version20261223150000` adds `created_by_client_id`; `Version20261223150100` seeds the `clients` API, `oauth2-clients/write` and the endpoints; `Version20261224150000` adds the unique `fingerprint` to `oauth2_asymmetric_keys`, null for the keys that already exist.
2. Make a shared service account, not a person's account, the owner of the caller's `SERVICE` client, and keep that account in a group listed in `OAUTH2_CONSOLE_ALLOWED_GROUPS`. Every client the caller creates gets that owner, and only that owner can delete them in the console when the caller can no longer revoke them (see the accepted trade-offs; `idp:delete-client` is the way without the console).
3. In the console, give the caller's `SERVICE` client the scope `oauth2-clients/write`.
4. Set the caller's list in `OAUTH2_SERVICE_CLIENTS_ALLOWED_SCOPES`, for stream-api `{"<stream-api client_id>":["signage/read","ably-token/create"]}`. The value is set per environment in argocd-apps, in a separate PR. Where the config is cached, rebuild the cache or redeploy after a change.
5. Make sure every listed scope exists and is active on its resource server. `signage/read` comes from https://app.clickup.com/t/1k5eh57ft1r; until it exists a create that asks for it answers 412. A listed scope assigned by groups also needs the caller's owner in an active scope group that has it; otherwise a create that asks for it answers 412.

**Accepted trade-offs:**
- **A second creation path.** A rule later added to the console's create (a new required field, a new check) does not reach this path by itself.
- **The allowed scopes live in configuration, not in the database.** Changing a caller's list needs a deploy, and the console does not show it.
- **A deleted client's access token can outlive the delete at a resource server.** The IdP rejects it at once, but a resource server that caches introspection can accept it until its cache entry expires.
- **`app_name` is checked, not locked.** The lock is per key, so two concurrent creates with different keys and the same `app_name` can both pass the check; the column has no unique index, as for the console's clients. stream-api names its clients `sign-<sign_id>`, so its names don't collide.
- **A sign client whose creator is gone is deleted by hand.** If stream-api's client is deleted, or replaced by one with another `client_id`, the delete of the clients the old one created answers 412. stream-api must not mark those signs revoked. In the console only each client's own owner can delete it: a created client gets, as its owner, the owner the caller had when the client was created, and no admin users; the console lets only a client's owner delete or deactivate it, and a server admin can only unlock it. So if stream-api's client is replaced by one with another owner, the clients the old one created still belong to the old owner. That owner must be in `OAUTH2_CONSOLE_ALLOWED_GROUPS` to reach the console, and step 2 of the enabling steps keeps it a shared account, so the delete does not wait for one person. Without the console, someone with shell access to the IdP deletes them with `idp:delete-client` (decision 9).
- **A lost key means a new client.** There is no endpoint to replace a client's key; a sign that loses its key registers again and gets a new client, as S8 already describes.
- **A console key pasted with other line breaks is not found.** The console stores a key's PEM as pasted. This path finds a console key stored as PKCS#8 or PKCS#1 with LF line breaks and no line break at the end, but not one stored with other line breaks or blanks, such as the line break openssl prints at the end; sending that key here makes a second client with it. The console's own check has the same gap. Filling `fingerprint` for the console's keys as well would close it, at the cost of a backfill of the stored keys and a change to the console's create.
- **A console edit adds the default scopes back.** Editing a created client in the console adds the default scopes, such as `openid`, because `ClientFactory::populate()` adds them on every update.
- **No rate limit on these endpoints.** Only service accounts with `oauth2-clients/write` can reach them, and only a caller with an entry in the list can create new clients; a repeat and a delete of its own clients don't check the list.

## References

- Implementation plan: `docs/plans/2026-12-23-service-client-api.md`
- FN vault `sds/stream-api.md`: D54 and §5.1 S8 (a sign's identity), row 17a (`finish_sign_revoke`)
- Ticket: https://app.clickup.com/t/1k5eh57ddzx
- [RFC 7523 — JWT Profile for OAuth 2.0 Client Authentication](https://www.rfc-editor.org/rfc/rfc7523)
