# Upgrading to 2.0

2.0 moves the package from Ominity's legacy API (`/api/v1`, `OminityApiClient`) to the **Channel API**
(`/api/channel/v1`) through `ominity/ominity-api-php` 2.0's `ChannelClient`. The Blade components, services and the
facade keep their names; what they return and a few signatures change. Every break is listed below.

## 1. Requirements

- PHP 8.3 or later (1.5.0 already needed it).
- `ominity/ominity-api-php` ^2.0, Laravel 10 or 11.
- An Ominity installation with the Channel API, a secret key on the channel and a storefront client for signing in.
- `laravel/socialite` is no longer used (see §4).

## 2. Configuration

Publish the configuration again (`php artisan vendor:publish --provider="Ominity\Laravel\OminityServiceProvider"
--force`, or merge by hand) and update `.env`:

| 1.x | 2.0 |
| --- | --- |
| `OMINITY_API_ENDPOINT=https://…/api` | `OMINITY_URL=https://…` — the installation, **without** `/api` (the client adds `/api/channel/v1`) |
| `OMINITY_KEY` (legacy channel key) | `OMINITY_KEY` — the channel's **secret** key (a publishable `pk_…` key also works, without visitor forwarding) |
| `OMINITY_CLIENT_ID`, `OMINITY_CLIENT_SECRET` | `OMINITY_STOREFRONT_CLIENT_ID` — the channel's storefront client; there is no client secret |
| — | `OMINITY_PUBLISHABLE_KEY` (optional, for browser scripts) |
| `OMINITY_WEB_ENDPOINT`, `OMINITY_REDIRECT_URI` (Socialite) | `OMINITY_REDIRECT_URI` (hosted sign-in), `OMINITY_CHANNEL` (the channel's **numeric id**, or empty to read it from the key), `OMINITY_AUTH_ROUTES` |
| `OMINITY_MFA_ENABLED`, `ominity.users.mfa.*` | removed; the API decides when MFA is needed. `ominity.auth.mfa.route` names your MFA page |

New sections: `ominity.http.timeout`, `ominity.auth` (guard, session key, refresh leeway, MFA, hosted sign-in,
routes). In `config/auth.php` the provider no longer takes `client_id` / `client_secret`:

```php
'providers' => ['ominity_users' => ['driver' => 'ominity']],
```

## 3. The client

- `Ominity::api()` returns `Ominity\Api\Channel\ChannelClient`, not `Ominity\Api\OminityApiClient`. The container no
  longer binds `OminityApiClient`; resolve `ChannelClient` instead. Map your own calls with the SDK's
  [UPGRADE-2.0.md](https://github.com/ominity/ominity-api-php/blob/v2/UPGRADE-2.0.md) (e.g. `->all()` / `->page()`
  become `->list()` / `->iterate()`, `modules->forms` becomes `forms`, `settings->languages` becomes
  `channel->languages()`).
- Answers are `Ominity\Api\Client\Resource` (fields as properties, array keys or `get('a.b')`) and
  `Ominity\Api\Client\Page` for lists, instead of typed classes such as `Ominity\Api\Resources\Cms\Page`.
- Errors are `Ominity\Api\Client\ApiException` (was `Ominity\Api\Exceptions\ApiException`): `$e->status`,
  `$e->errorCode`, `$e->fieldErrors()`.
- The client and every service (`renderer`, `router`, `forms`, `cart`, `tracking`, `vatValidator`, `auth`) are bound
  **per request** (scoped) instead of as singletons.
- `OminityLaravelHttpClientAdapter` implements the SDK's `ResponseAwareHttpAdapterInterface` (`sendRequest()` returns
  the whole response); its constructor takes the timeout.
- Requests carry the visitor's IP address and user agent as `Ominity-Visitor-IP` / `-Agent` (secret key only) instead
  of `X-Forwarded-For` and friends.

## 4. Signing in

- **The Socialite driver `ominity` and `Ominity\Laravel\OminityOAuthProvider` are removed.** Use the hosted sign-in
  page with PKCE: enable the package's routes (`OMINITY_AUTH_ROUTES=true`, callback `/ominity/auth/callback`, which
  you register as a redirect URI of the storefront client) or call `Ominity::auth()->redirectToHostedSignIn()` and
  `Ominity::auth()->handleCallback($request)` yourself. Social providers: `redirectToSocialProvider('google')`.
- **`Auth::attempt()`** uses the password grant of the storefront client on the Channel API (no more
  `/oauth2/token` with a client secret, no more looking the user up with `users?filter[email]`). For an account with MFA
  it throws `Ominity\Laravel\Exceptions\MfaRequiredException` instead of logging the user in and leaving MFA to the
  middleware. Catch it, or let it render (redirect to `ominity.auth.mfa.route`, or 401 JSON).
- **Tokens live in the session** (`ominity.auth.session_key`) and are refreshed automatically; `Auth::logout()`
  revokes them on the API. `Auth::validate()` also signs in on the API (and keeps the tokens).
- "Remember me" cookies are not used (`retrieveByToken()` returns null): the session and the refresh token decide how
  long a user stays signed in.
- New sign-in helpers on `Ominity::auth()`: `sendEmailCode()` / `signInWithEmailCode()`, `passkeyChallenge()` /
  `signInWithPasskey()`, `sendMfaCode()` / `completeMfa()`, `socialProviders()`, `signOut()`.
- New: `signUp()`, `confirmEmailVerification()`, `resendEmailVerification()`, `requestPasswordReset()` and
  `resetPassword()` (the reset link carries `token` and `uid`). 1.x had no helpers for these.
- MFA methods are named as the API names them: `authenticator` (was `totp`), `email`, `sms`, and `recovery_code` for
  a recovery code. `MfaRequiredException::$methods` lists them; `completeMfa()` without a method uses the first.

### `Ominity\Laravel\Models\User`

- No longer extends the SDK's `Ominity\Api\Resources\Users\User`; it wraps the `GET account` answer. Fields read the
  same (`$user->firstName`, `$user->email`, `$user->isMfaEnabled`); the SDK resource methods and `$user->client` are
  gone (use `Ominity::api()->account`).
- `getCurrentCustomer()` returns the customer (`GET commerce/customers/{id}`, a `Resource`), not a `CustomerUser`
  membership. Use `$customer->id` where you read `$customerUser->customerId`. New: `customers()`,
  `currentCustomerId()`; the chosen customer is sent as `Ominity-Customer` on every call.
- `validateMfaCode()` is removed: MFA is part of signing in (`Ominity::auth()->completeMfa()`).
- `isMfaValidated()` is always true (a user only gets tokens after the second factor); the
  `ominity_mfa_validated_at` session value is no longer written.

### `AuthenticateMfa`

- Its constructor takes `(OminityAuth $auth, array $config)` (was the `ominity.users.mfa` array); it is aliased as
  `ominity.mfa`.
- A signed-in user passes; a pending password sign-in is sent to the MFA page, or completed when the request carries
  `mfa_code` (and optionally `mfa_method`); a guest gets `AuthenticationException`. `strict` still requires an account
  with MFA enabled.
- `MfaAuthenticationException` and `MfaAuthorizationException` now render themselves (redirect to the MFA page, or
  401 / 403 JSON) when they know where to send the user.

## 5. Cart

The Channel API has no cart types and no "find the user's cart" list: a cart is reached with its id and its token.

- Cart types (guest, personal, wishlist, shared) are gone. A cart made while signed in belongs to the user and the
  customer of the request.
- `get($country, $currency, $type)` → `get(?string $country = null, ?string $currency = null, array $query = [])`;
  `$country` is no longer used to find the cart. A `$type` passed as third argument now fails (it is `$query`).
- `create($country, $currency, $type)` → `create(string $country, ?string $currency = null, array $data = [])`.
- Carts are `Resource` objects: `isGuestCart()`, `isPending()`, `update()` on the cart and similar SDK helpers are gone;
  compare `$cart->status`. `Ominity::cart()->update()` takes the fields to change (with no argument it reads the cart
  again).
- The session (`ominity_cart`) and cookie keep `{"id": …, "token": …}`; carts kept by 1.x (an id without a token) are
  not found and a new cart is made.
- New: `getOrCreate()`, `updateItem()`, `refresh()`, `shippingMethods()`, `paymentMethods()`, `issuers()`,
  `checkout()` (with an idempotency key kept until it succeeds), `order()`, `pay()`, `stored()`.
- `applyPromotionCode()` also throws `InvalidPromotionCodeException` when the API refuses the code with a 422.

## 6. Pages, menus and routes

- `OminityPageRenderer::renderPage()` takes the page as a `Resource` (or array / object) read with
  `include=content`; `OminityComponent::$page` / `setPage()` hold a `Resource`. Components still receive their fields
  as `stdClass`.
- Pages are cached unless the API answers `isCached: false`. The Channel API does not send that flag today, so **every
  page is cached** while `ominity.pages.cache.enabled` is on (1.x cached only pages marked "cached").
- `ominity:pages:pre-render` renders every published page (there is no `isCached` filter on the Channel API) in every
  language of the channel (`channel/languages`).
- Menus are read with `cms/menus?filter[identifier][eq]=…&include=rendered` (an exact match on the identifier); views
  receive the same objects as before.
- The Channel API has routes for **pages only**: every route is named `page` with the parameters `id` and `slug`, and
  carries `locale` and `alternates`. Register a Laravel route named `page`; product, category and entry URLs are your
  own.
- `OminityRouterService::route()` accepts a `Resource`, an array or an object (e.g. a page's `routes` entries or a
  menu target), and falls back to the route's `path` when your app has no route of that name.
  `get($name, $filter = [])`'s filter is optional and takes the API's route filters (`id`, `slug`, `published`,
  `publishedAt`), not `name` or `parameters.*`; it answers null when the route found has another name. New:
  `resolve($path)`, `alternates($route)` and `all()`.

## 7. Forms

- `<x-ominity::form>` accepts a form id, a `Resource` or an object; the view's `$form` is an object with `fields` (a
  list) instead of the SDK's `Form` with `fields()`. `FormField`'s `$field` is a plain object.
  `FormValidationService::build()` / `validate()` take that object.
- **The submit route (`ominity.form.submit`) now runs in the `web` middleware group**: sessions work and the CSRF token
  is checked (the form view already sends it).
- Submissions no longer send `userId`: the API takes the signed-in user from the access token.
- A form with its own captcha field in Ominity is checked by the API (`recaptchaToken`); the site's reCAPTCHA check
  (`ominity.forms.recaptcha`) then is skipped, because a token can be checked only once.
- File fields are rendered (`<input type="file">`, `enctype="multipart/form-data"`) and uploaded with presigned uploads
  (`extensions/forms/{form}/uploads`) before the form is submitted. A file's answer is `{key, filename, mimeType, size}`
  (`Ominity::forms()->upload()` returns it). New service: `Ominity::forms()`.

## 8. Tracking, VAT and payment methods

- Tracking events are sent to the Channel API's `tracking/events` with a `timestamp` and without `userId` (the API takes
  the signed-in user from the access token); the visitor the API answers is kept. `buildCmsPageMetadata()` /
  `setPageOriginFromCmsPage()` accept a `Resource`, array or object. `buildForwardedHeaders()` is no longer used.
- `VatValidationService` uses `commerce/vat-numbers/{number}` and its `isValid`.
- `OminityCartService::issuers()` takes the payment method's numeric id.
- `PaymentMethodEnabled` and `PaymentMethodMandateSupport` take a `ChannelClient`. They check the channel's enabled
  payment methods (by id or by `method`, e.g. `ideal`); mandate support is `features.mandate`.

## 9. Package housekeeping

- `composer.json` no longer runs `artisan vendor:publish` after `composer update` (it only ran in this repository,
  where there is no `artisan`). Publish the assets yourself: `php artisan vendor:publish --tag=ominity-assets --force`.
