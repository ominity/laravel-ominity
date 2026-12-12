<h1 align="center">Ominity for Laravel</h1>

[![Latest Stable Version](https://poser.pugx.org/ominity/laravel-ominity/v/stable)](https://packagist.org/packages/ominity/laravel-ominity)
[![Total Downloads](https://poser.pugx.org/ominity/laravel-ominity/downloads)](https://packagist.org/packages/ominity/laravel-ominity)
[![License](http://poser.pugx.org/ominity/laravel-ominity/license)](https://packagist.org/packages/ominity/laravel-ominity)

## Requirements

* An Ominity installation with the Channel API (`/api/channel/v1`).
* PHP >= 8.3
* [Laravel](https://www.laravel.com) 10 or 11
* [ominity/ominity-api-php](https://github.com/ominity/ominity-api-php) 2.0

Upgrading from 1.x? Read [UPGRADE-2.0.md](UPGRADE-2.0.md).

## Installation

```bash
composer require ominity/laravel-ominity
```

> **Before ominity-api-php 2.0 is on Packagist:** `composer.json` has a `path` repository that reads the SDK from
> `../ominity-api-php` (its `v2` branch), and CI clones it there. Both are removed when ominity-api-php 2.0 is
> published; nothing else in `composer.json` changes.

Publish the configuration file:

```bash
php artisan vendor:publish --provider="Ominity\Laravel\OminityServiceProvider"
```

## Configuration

```env
OMINITY_URL=https://shop.example.test        # the installation; no /api, no version
OMINITY_KEY=...                              # the channel's secret key (stays on the server)
OMINITY_STOREFRONT_CLIENT_ID=...             # the channel's storefront client, for signing in
OMINITY_PUBLISHABLE_KEY=pk_...               # optional, handed to scripts in the browser
```

Keys are made on the channel's page in Ominity (API keys card); the storefront client under Settings → OAuth2
credentials (flow "Storefront"). The secret key lets the package forward the visitor's IP address and user agent, so
the API's per-visitor limits, captcha checks and sign-in records see the visitor and not your server. Only a key
starting with `pk_` is ever printed to a page.

## The Channel API client

```php
use Ominity\Laravel\Facades\Ominity;

$products = Ominity::api()->commerce->products->list(['limit' => 12, 'include' => ['offers']]);
```

`Ominity::api()` is the `Ominity\Api\Channel\ChannelClient` of the current request: the configured key, the app
locale as the language, the visitor (secret key only), the signed-in user's access token (refreshed when it expires)
and the customer they act for. It is bound per request (scoped), as are the package's services, so queue workers and
Octane never share a visitor's context. See the SDK's README for everything the client covers.

## Pages, menus, routes and languages

```blade
{!! Ominity::renderer()->renderPagebyId($pageId) !!}
<x-ominity::menu identifier="main" class="navbar-nav" />
<x-ominity::canonical :routes="$page->routes" />
```

Page components are configured in `ominity.pages.components` (component name => class extending
`Ominity\Laravel\Views\Components\OminityComponent`). Rendered pages are cached per language;
`php artisan ominity:pages:pre-render` renders every published page in every language of the channel.

```php
Ominity::router()->route($route, 'nl');                        // URL of an Ominity route in your app
Ominity::router()->get('page', ['id' => 12]);                  // URL of page 12 (filters: id, slug, published, publishedAt)
Ominity::router()->resolve('/nl/over-ons');                    // the route of a path, with its page
Ominity::router()->alternates($route);                         // locale => URL, for hreflang links
foreach (Ominity::router()->all() as $route) { /* sitemap */ }
Ominity::api()->channel->languages();                          // the channel's languages
```

The Channel API has routes for pages only (route name `page`, parameters `id` and `slug`): register a Laravel route
named `page` (e.g. `{locale}/{slug}`). Products, categories and entries keep your own URL patterns. The menu component
finds the menu with exactly that identifier.

## Signing in

Add the user provider to `config/auth.php`:

```php
'guards' => ['web' => ['driver' => 'session', 'provider' => 'ominity_users']],
'providers' => ['ominity_users' => ['driver' => 'ominity']],
```

**Password (in the page).** `Auth::attempt(['email' => $email, 'password' => $password])` signs in with the storefront
client. When the account has MFA, it throws `Ominity\Laravel\Exceptions\MfaRequiredException` (rendered as a redirect
to the route named in `ominity.auth.mfa.route`, default `mfa.validate`). Finish it in either way:

```php
// 1. Yourself:
$methods = Ominity::auth()->mfaChallenge()['methods']; // e.g. ['authenticator', 'sms']
Ominity::auth()->sendMfaCode('sms');                   // for sms or email codes
Ominity::auth()->completeMfa($request->input('code'), 'authenticator'); // or 'recovery_code'

// 2. Or post `mfa_code` (and `mfa_method`) to a route with the middleware:
Route::post('/mfa', fn () => redirect()->intended('/account'))->middleware('ominity.mfa');
```

The `ominity.mfa` middleware also guards routes: a password sign-in still waiting for its second factor is sent to the
MFA page, and `ominity.mfa:strict` requires an account with MFA enabled.

**Emailed code and passkey.**

```php
Ominity::auth()->sendEmailCode($email, route('sign-in.code'));
Ominity::auth()->signInWithEmailCode($email, $code);

$challenge = Ominity::auth()->passkeyChallenge();    // pass $challenge->publicKey to navigator.credentials.get()
Ominity::auth()->signInWithPasskey($challenge->challengeId, $credentialJson);
```

**Signing up and resetting a password.** None of these sign in; they answer the same for an address that has (or
hasn't) an account.

```php
$mustConfirm = Ominity::auth()->signUp([
    'email' => $email, 'password' => $password, 'firstName' => 'Jamie',
    'redirectUrl' => route('sign-up.verify'),          // the link in the code email
]);
Ominity::auth()->confirmEmailVerification($email, $code);  // or signInWithEmailCode($email, $code) to also sign in
Ominity::auth()->resendEmailVerification($email, route('sign-up.verify'));

Ominity::auth()->requestPasswordReset($email, route('password.reset'));   // the link gets ?token=…&uid=…
Ominity::auth()->resetPassword($request->query('token'), $password, uid: $request->query('uid'));
```

**Hosted sign-in page and social providers** (authorization code with PKCE). Enable the package's routes
(`OMINITY_AUTH_ROUTES=true`) and register `https://your-site/ominity/auth/callback` as a redirect URI of the storefront
client; then link to `route('ominity.auth.sign-in')` (or `?provider=google`). The hosted page is addressed by the
channel's numeric id: set `OMINITY_CHANNEL` to it, or leave it empty to read it from the key's channel. Or do it yourself with
`Ominity::auth()->redirectToHostedSignIn()`, `redirectToSocialProvider('google')` and `handleCallback($request)`.

Tokens are kept in the session and refreshed when they expire. `Auth::user()` is an `Ominity\Laravel\Models\User`
(the `GET account` answer: `$user->firstName`, `$user->email`, …). For accounts that act for a company:

```php
$user->customers();               // the customers the user owns or belongs to
$user->setCurrentCustomer(5);     // sent as Ominity-Customer from now on
$user->getCurrentCustomer();
```

`Auth::logout()` revokes the tokens on the API.

## Cart and checkout

```php
$cart = Ominity::cart()->getOrCreate('BE', 'EUR');
Ominity::cart()->addItem($productId, $offerId, 2);
Ominity::cart()->applyPromotionCode('WINTER');
Ominity::cart()->update(['email' => $email, 'shippingMethodId' => 2, 'billingAddress' => [...]]);

$order = Ominity::cart()->checkout();
$payment = Ominity::cart()->pay($paymentMethodId, route('checkout.thanks'));
return redirect()->away($payment->link('checkout'));
```

The cart id and its token live in the session and an (encrypted) cookie. Checkout sends an idempotency key that is
reused when the same checkout is retried, so a double submit never makes two orders. After checkout the order stays
reachable with `Ominity::cart()->order()`. Payment methods and their issuers: `Ominity::cart()->paymentMethods()`,
`Ominity::cart()->issuers($methodId)`.

## Validation rules

`vat_number`, `vat_number_format`, `paymentmethod_enabled` and `paymentmethod_mandate_support` (or the rule classes in
`Ominity\Laravel\Rules`). VAT numbers are checked on the Channel API, which caches the answers.

## Forms

```blade
<x-ominity::form :form="7" ajax />
```

The form posts to the package's route, which validates the answers with the form's rules, uploads files of file
fields (presigned uploads) and submits to the Channel API. Doing it yourself:

```php
$answer = Ominity::forms()->upload(7, 'cv', $request->file('cv')); // {key, filename, mimeType, size}
Ominity::forms()->submit(7, ['name' => 'Jamie Peeters', 'cv' => $answer]);
```

 A form with its own captcha field in Ominity is checked by
the API; otherwise the site's reCAPTCHA settings below apply.

### reCAPTCHA

The form renderer supports two reCAPTCHA drivers:

* `classic`: uses `api.js` and backend `siteverify`
* `enterprise`: uses `enterprise.js` and backend `projects.assessments.create`

Classic mode remains the default for backwards compatibility, including migrated legacy keys that still use the classic frontend/backend calls.

Example classic v3 configuration:

```env
OMINITY_FORMS_RECAPTCHA_ENABLED=true
OMINITY_FORMS_RECAPTCHA_DRIVER=classic
OMINITY_FORMS_RECAPTCHA_VERSION=v3
OMINITY_FORMS_RECAPTCHA_SITE_KEY=your_site_key
OMINITY_FORMS_RECAPTCHA_SECRET_KEY=your_secret_key
OMINITY_FORMS_RECAPTCHA_ACTION=submit
OMINITY_FORMS_RECAPTCHA_SCORE=0.5
```

Example reCAPTCHA Enterprise score-based configuration:

```env
OMINITY_FORMS_RECAPTCHA_ENABLED=true
OMINITY_FORMS_RECAPTCHA_DRIVER=enterprise
OMINITY_FORMS_RECAPTCHA_VERSION=v3
OMINITY_FORMS_RECAPTCHA_SITE_KEY=your_site_key
OMINITY_FORMS_RECAPTCHA_ENTERPRISE_PROJECT_ID=your-google-cloud-project-id
OMINITY_FORMS_RECAPTCHA_ENTERPRISE_API_KEY=your-google-cloud-api-key
OMINITY_FORMS_RECAPTCHA_ACTION=submit
OMINITY_FORMS_RECAPTCHA_SCORE=0.5
```

If Google Cloud Console shows examples that use `grecaptcha.enterprise.execute(...)`, you should use the `enterprise` driver instead of `classic`.

## Tracking

The package now includes a first-party visitor/event tracking layer.

Add the existing script directive to your layout:

```blade
@ominity_scripts
```

That now does two things:

1. loads `vendor/ominity/ominity.js`
2. boots the tracking runtime with the current visitor ID, authenticated user ID, route endpoint, and page metadata
   (and, when `OMINITY_PUBLISHABLE_KEY` is set, `channelApi.url` and `channelApi.publishableKey`)

Events go to your site first (`/ominity/tracking/events`), which forwards them to the Channel API with the visitor's
IP address and user agent.

Tracked automatically in the browser:

* page views
* session starts
* scroll depth milestones
* outbound link clicks
* file downloads
* native form submits
* custom click events via `data-ominity-event`

Configuration lives under `config/ominity.php` in the `tracking` section.

Important environment flags:

```env
OMINITY_TRACKING_ENABLED=true
OMINITY_TRACKING_SEND_IN_LOCAL=false
OMINITY_TRACKING_LOG_IN_LOCAL=true
```

Local environment behavior defaults to logging events instead of forwarding them to Ominity.

For manual page metadata you can use:

```blade
@ominity_tracking_meta([
    'origin_resource' => [
        'resource' => 'product',
        'id' => $product->id,
        'slug' => $product->slug,
    ],
])
```

For server-side access:

```php
Ominity::tracking()->track([
    'event' => 'purchase',
    'visitorId' => Ominity::tracking()->getVisitorId(),
    'metadata' => [
        'order_id' => $order->id,
    ],
]);
```

## License

[The MIT License](LICENSE.md). Copyright (c) 2024, Ominity (Connexeon BV)
