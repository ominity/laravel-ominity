<?php

namespace Ominity\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Laravel\Auth\OminityAuth;
use Ominity\Laravel\Auth\TokenStore;
use Ominity\Laravel\Console\Commands\PreRenderPagesCommand;
use Ominity\Laravel\Http\Middleware\AuthenticateMfa;
use Ominity\Laravel\Models\User;
use Ominity\Laravel\Providers\EventServiceProvider;
use Ominity\Laravel\Rules\PaymentMethodEnabled;
use Ominity\Laravel\Rules\PaymentMethodMandateSupport;
use Ominity\Laravel\Rules\VatNumber;
use Ominity\Laravel\Rules\VatNumberFormat;
use Ominity\Laravel\Services\OminityCartService;
use Ominity\Laravel\Services\OminityFormService;
use Ominity\Laravel\Services\OminityRouterService;
use Ominity\Laravel\Services\OminityTrackingService;
use Ominity\Laravel\Services\VatValidationService;

class OminityServiceProvider extends ServiceProvider
{
    const string PACKAGE_VERSION = '1.5.0';

    /**
     * Boot the service provider.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'ominity');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'ominity');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/ominity.php' => config_path('ominity.php'),
                __DIR__.'/../resources/views' => resource_path('views/vendor/ominity'),
            ]);

            $this->publishes([
                __DIR__.'/../dist' => public_path('vendor/ominity'),
            ], ['ominity-assets', 'laravel-assets']);

            AboutCommand::add('Ominity Laravel', fn () => ['Version' => self::PACKAGE_VERSION]);

            $this->commands([
                PreRenderPagesCommand::class,
            ]);
        }

        Auth::provider('ominity', fn ($app, array $config) => new OminityUserProvider($app->make(OminityAuth::class)));

        $this->app['router']->aliasMiddleware('ominity.mfa', AuthenticateMfa::class);

        Blade::componentNamespace('Ominity\\Laravel\\Views\\Components', 'ominity');

        $this->extendValidation();
    }

    /**
     * Register the service provider.
     *
     * Everything that holds the requester's context (the Channel client with the visitor, the user's token, the cart
     * token and the customer) is bound per request or job (scoped), so long-lived workers (queues, Octane) never share
     * it between visitors.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ominity.php', 'ominity');

        $this->app->register(EventServiceProvider::class);
        $this->app->register(OminityFrontendServiceProvider::class);

        $this->app->scoped(ChannelClient::class, fn (Container $app) => static::makeChannelClient($app));

        $this->app->scoped(TokenStore::class, fn (Container $app) => new TokenStore(
            $app,
            (string) ($app['config']['ominity.auth.session_key'] ?: 'ominity_auth'),
        ));

        $this->app->scoped(OminityAuth::class, fn (Container $app) => new OminityAuth(
            $app,
            $app->make(TokenStore::class),
            (array) $app['config']['ominity'],
        ));

        $this->app->bind(AuthenticateMfa::class, fn (Container $app) => new AuthenticateMfa(
            $app->make(OminityAuth::class),
            (array) $app['config']['ominity.auth'],
        ));

        $this->app->scoped(OminityTrackingService::class, fn (Container $app) => new OminityTrackingService(
            $app->make(ChannelClient::class),
            (array) $app['config']['ominity.tracking'],
            $app,
        ));

        $this->app->scoped(OminityPageRenderer::class, fn (Container $app) => new OminityPageRenderer(
            $app->make(ChannelClient::class),
            $app->make(OminityTrackingService::class),
        ));

        $this->app->scoped(OminityRouterService::class, fn (Container $app) => new OminityRouterService(
            $app->make(ChannelClient::class),
            (array) $app['config']['ominity.routes'],
        ));

        $this->app->scoped(OminityFormService::class, fn (Container $app) => new OminityFormService(
            $app->make(ChannelClient::class),
            (array) $app['config']['ominity.forms'],
        ));

        $this->app->scoped(VatValidationService::class, fn (Container $app) => new VatValidationService(
            $app->make(ChannelClient::class),
        ));

        $this->app->scoped(OminityCartService::class, fn (Container $app) => new OminityCartService(
            $app->make(ChannelClient::class),
            (array) $app['config']['ominity.cart'],
            $app->make(OminityTrackingService::class),
            $app,
        ));

        $this->app->singleton(OminityManager::class);
    }

    /**
     * The Channel client of the current request: the configured key, the app locale, the visitor's IP address and
     * user agent (secret key only), the signed-in user's access token (refreshed when needed) and the customer they
     * act for.
     */
    public static function makeChannelClient(Container $app): ChannelClient
    {
        $config = (array) $app['config']['ominity'];
        $url = trim((string) ($config['url'] ?? ''));

        if ($url === '') {
            throw new \LogicException('Set OMINITY_URL (ominity.url) to your Ominity installation, e.g. https://shop.example.test.');
        }

        $key = trim((string) ($config['key'] ?? ''));

        $client = new ChannelClient(
            rtrim($url, '/'),
            $key === '' ? null : $key,
            null,
            new OminityLaravelHttpClientAdapter((int) ($config['http']['timeout'] ?? 10)),
        );

        $client->addVersionString('OminityLaravel/'.self::PACKAGE_VERSION);

        if ($config['localization'] ?? true) {
            $client->setLanguage($app->getLocale());
        }

        if ($app->bound('request') && (! $app->runningInConsole() || $app->runningUnitTests()) && $client->hasSecretKey()) {
            $request = $app->make('request');

            try {
                $client->setVisitor($request->ip(), $request->userAgent());
            } catch (\InvalidArgumentException) {
                // No usable IP address (e.g. behind an unknown proxy): the API sees this server.
            }
        }

        $client->setAccessToken(static fn (): ?string => $app->make(OminityAuth::class)->accessToken());

        if ($app->make(TokenStore::class)->tokens() !== null) {
            $customer = $app->bound('request') && $app->make('request')->hasSession()
                ? $app->make('request')->session()->get(User::CUSTOMER_SESSION_KEY)
                : null;

            if (is_int($customer) || is_string($customer)) {
                $client->setCustomer($customer);
            }
        }

        return $client;
    }

    /**
     * Extend the Laravel Validation factory.
     */
    protected function extendValidation(): void
    {
        $rules = [
            'vat_number' => fn ($app) => new VatNumber($app->make(VatValidationService::class)),
            'vat_number_format' => fn ($app) => new VatNumberFormat($app->make(VatValidationService::class)),
            'paymentmethod_enabled' => fn ($app) => new PaymentMethodEnabled($app->make(ChannelClient::class)),
            'paymentmethod_mandate_support' => fn ($app) => new PaymentMethodMandateSupport($app->make(ChannelClient::class)),
        ];

        $this->app->bind(VatNumber::class, fn ($app) => $rules['vat_number']($app));
        $this->app->bind(VatNumberFormat::class, fn ($app) => $rules['vat_number_format']($app));
        $this->app->bind(PaymentMethodEnabled::class, fn ($app) => $rules['paymentmethod_enabled']($app));
        $this->app->bind(PaymentMethodMandateSupport::class, fn ($app) => $rules['paymentmethod_mandate_support']($app));

        foreach ($rules as $name => $make) {
            Validator::extend($name, function ($attribute, $value, $parameters, $validator) use ($make) {
                $rule = $make(app());

                $rule->validate($attribute, $value, function ($message) use ($attribute, $validator) {
                    $validator->errors()->add($attribute, $message);
                });

                return ! $validator->errors()->has($attribute);
            });
        }
    }
}
