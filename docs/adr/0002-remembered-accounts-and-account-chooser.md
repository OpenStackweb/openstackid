# 2. Remembered accounts and the account chooser

Date: 2026-12-09

## Status

Accepted

## Context

Users who sign in to OpenStackID with more than one account (personal and work, or an admin and a test user) had to type an email every time and had no way to pick a previous account, as Google's "Choose an account" page allows. The consent screen had no way to change the signed-in user either.

[PR #12](https://github.com/OpenStackweb/openstackid/pull/12) (2022) tried to add a chooser. It kept the full account list (name, email, photo) in `localStorage` through a redux store and redirected `/auth/login` to the chooser whenever that store was non-empty. That approach stores personal data in script-readable storage, grows without bound, and loops when every stored account is stale. It was not merged and no longer applies to `main` (Laravel 12, MFA). [PR #175](https://github.com/OpenStackweb/openstackid/pull/175) added "Not you? Switch account" to the OAuth2 consent screen. That PR was closed, and its work ships together with this change.

Constraints from the current code:

- `AuthService::logout()` flushes the whole session, so anything that must survive a sign-out cannot live in the session.
- `Auth::login()` fires Laravel's `Login` event for every sign-in, including the silent session reload driven by `id_token_hint` (`AuthService::reloadSession()`), where the user did nothing.
- `LoginHintProcessStrategy` already pre-fills the login page from a `login_hint` (security context, or a valid email in the query string).
- `prompt=select_account` was accepted by request validation but ignored.
- MFA is enforced on the password flow and on social login (see `UserController::postLogin` and `SocialLoginController::callback`). Picking an account must not weaken that.

## Decision

1. **The remembered accounts are user ids in an encrypted, httpOnly cookie.** The cookie `idp_acc` (`CookieConstants::RememberedAccounts`) holds at most 5 ids, most recent first, for 365 days. It is `secure` and `httpOnly`, and uses the session cookie's path, domain and SameSite policy (`session.same_site`, `none` by default). It is encrypted by the default `EncryptCookies` middleware. The SameSite policy has to match the session's: Sign in with Apple returns through a cross-site POST (`response_mode=form_post`), and a `lax` cookie would not reach that callback, so the account it records would replace the whole list. Name, email and photo are never stored in it: the chooser page resolves the ids against the database on each render. A missing, malformed or foreign value reads as an empty list. `RememberedAccountsService` (`IRememberedAccountsService`) owns the cookie.
2. **Only a deliberate, completed sign-in in the user's own browser records an account**, and the call is explicit, not a `Login` event listener. The recording points are:
   - `AuthService::loginUser()`: password, also after a passed 2FA or recovery-code challenge;
   - `AuthService::loginWithOTPEnforcing2FA()`: web OTP login;
   - `SocialLoginController::callback()`;
   - `RegisterController::register()`, when it signs the new user in to continue a relying party's flow;
   - `PasswordSetController::setPassword()`: invitation password set;
   - `InteractiveGrantType::processUserHint()`: the inline `otp_login_hint` code, through `IAuthService::rememberAccount()`.

   A pending 2FA challenge records nothing. Two sign-ins never record: the silent `id_token_hint` reload (`AuthService::reloadSession()`), where the user chose nothing, and `grant_type=passwordless` at the token endpoint, whose response goes to the relying party and never reaches the user's browser. An account is recorded whether or not "remember me" was checked, as Google does.
3. **The chooser only pre-fills; it never authenticates.** Each entry links to `/auth/login?login_hint=<email>`. That reuses the existing login-hint path, so password, 2FA and social MFA gating run unchanged. The exception is an account created through a social provider that still has no password: the pre-filled login would open a password step it cannot use, so its entry links to that provider (`/auth/login/{provider}?login_hint=<email>`) instead, as long as the login page would offer it for the tenant (`SocialLoginProviders::buildSupportedProviders()`). The redirect keeps the chosen account in the session under that redirect's OAuth state, so sign-ins running in other tabs neither drop nor replace it, and forwards it as `login_hint` to the OIDC providers (Okta, LFID). The callback refuses any other account the provider returns (a provider session for someone else), comparing addresses in their punycode form: it neither signs it in nor registers it, and goes back to the plain login with a message. A redirect without a hint (the login page's provider buttons) is not held to any account. The social callback still applies the MFA gate. The login's tenant is carried through the chooser redirect and into its links as a `tenant` query parameter: a standalone login's own, or the one an OAuth2 request keeps in its memento, which the login strategy adds to the redirect.
4. **`/auth/login` sends a guest to `/auth/select-account` only when nothing else decides the user.** It does not do so when the login already has a context the chooser would discard:
   - a `login_hint` query parameter (presence, so `login_hint=0` counts);
   - a requested user in the security context;
   - a pending login or challenge in the session (`username`, `flow`);
   - "use another account" (`use_another=1`, remembered for the session until the next sign-in);
   - a pending OAuth2 request that names a `provider`, unless `prompt=select_account` (decision 6) or "Switch account" (decision 7) marked it processed;
   - a pending OAuth2 request with `display=native`, whose client expects the JSON login response (412), not an HTML page.

   The first four are the chooser's own (`IAccountChooserService::shouldOfferChooser()`). The last two stay with the login strategy, which already decides how the login answers: `UserController::getLogin()` hands the chooser's URL to `ILoginStrategy::getLogin()` as data (`ILoginStrategy::AccountChooserUrlParam`), and each strategy follows it only where it would render the HTML login form. `DisplayResponseUserAgentStrategy` redirects to a pending provider before considering it, and `DisplayResponseJsonStrategy` drops the URL.

   The chooser page drops ids that no longer resolve or cannot sign in, rewrites the cookie, and falls through to the plain form when none remain, so it can never loop.
5. **Removing an account is a CSRF-protected POST** (`/auth/select-account/remove`) that only rewrites the caller's own cookie and returns the remaining list. The page sends one removal at a time: concurrent requests would carry the same cookie, and the later response would bring back an account the earlier one removed.
6. **`prompt=select_account` ends the current session once per request** (`InteractiveGrantType::shouldPromptSelectAccount()`, mirroring `prompt=login`): `logout(false)`, then the login route, which shows the chooser. The value is marked processed in the memento, so the resumed request does not log the user out again. With `prompt=login select_account` both values are marked before a single logout, and so are they when an unusable `login_hint` / `id_token_hint` triggers that logout instead. Unless the request names the user itself (`login_hint` / `id_token_hint`), it also drops the requested user an earlier hinted request left in the session; otherwise that user would skip the chooser and refuse any other account. A request that pins the user (`login_hint`, `id_token_hint`) skips the chooser through the gate in item 4. When the request also names a `provider`, `select_account` wins: the provider is marked processed like the switch in item 7 does, so the login shows the chooser, or the plain form, instead of sending the user straight to the provider. A request that pins the user keeps its provider. `prompt=none select_account` stays invalid at request validation.
7. **Consent "Not you? Switch account"** (from #175) keeps its contract: a CSRF POST behind `auth`, the memento kept across the logout, `prompt=consent` reopened and `prompt=login` kept processed. It now lands on the chooser through item 4. A request that names a `provider` would skip the chooser and send the user straight to that provider, so the switch marks `provider` as processed in the memento (`OAuth2AuthenticationRequest::getPendingProvider()`), whether or not that provider signed in the account being left: for that request the login shows the chooser, or the plain form with the provider buttons of the request's tenant, and no longer dispatches to the provider. A request started afterwards is sent to the provider it names as before. A request is pinned to its user when it carries a `login_hint` or `id_token_hint` at all (`OAuth2AuthenticationRequest::isPinnedToUser()`). For such a request the link is hidden and the POST is refused. Presence, not `empty()`, closes the `login_hint=0` bypass #175 had.

### Alternatives considered

- **`localStorage` list of profiles (PR #12).** Rejected: personal data readable by any script on the origin, no size cap, no server-side pruning, and the redirect loop on stale entries.
- **Profiles (name, email, photo) in the cookie.** Rejected: personal data in every request, cookie size grows with names and photo URLs, and stale data after a profile change. One database read per remembered account on the chooser page (at most 5) is the cost of storing only ids.
- **Recording from the `Login` event.** Rejected: it would also fire for the silent `id_token_hint` reload, reordering or adding accounts the user never chose, and for `grant_type=passwordless` at the token endpoint.
- **Server-side storage keyed by a device id.** Rejected for now: it needs a table, a device identifier and cleanup, for no gain over a 5-id cookie.

## Consequences

**Enabled:**
- Returning users pick an account instead of typing an email. "Use another account" and per-account removal work as on Google.
- Relying parties can send `prompt=select_account` and get the chooser.
- Switching account from consent resumes the same authorization request (client, scopes, `redirect_uri`, `state`) for the account picked next.

**Accepted trade-offs:**
- **Shared computers show who signed in before.** Anyone using the browser sees the names, emails and photos of up to 5 previous accounts on the chooser page, as with Google. Mitigations: each account can be removed, signing out does not add accounts, and the cookie can be cleared with the browser's cookies. No authentication is ever skipped.
- **User ids reach the page.** The chooser config carries each account's internal id so the remove call can name it. The ids belong to accounts that signed in on that browser.
- **The cookie travels on cross-site requests**, as the session cookie already does (decision 1). It is `httpOnly` and encrypted, and the remove endpoint still requires the CSRF token.
- **Signing out keeps the account in the list.** This is intended (the point is to pick it again). Removing it is an explicit action.
- **A user who only ever obtains tokens through `grant_type=passwordless`** (a native or backend client) never appears in the chooser, because that exchange happens outside their browser (decision 2).

## References

- Implementation plan: `docs/plans/2026-12-08-multi-account-chooser.md`
- Consent switch PRD: `docs/prd/2026-10-11-consent-switch-account.md`
- [PR #12](https://github.com/OpenStackweb/openstackid/pull/12) (superseded), [PR #175](https://github.com/OpenStackweb/openstackid/pull/175) (closed, folded into this change)
- [OpenID Connect Core 1.0 §3.1.2.1, `prompt`](https://openid.net/specs/openid-connect-core-1_0.html#AuthRequest)
