<?php

namespace Ominity\Laravel\Services;

use Illuminate\Support\Facades\Cache;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Support\Objects;

/**
 * Ominity routes (`cms/routes`) and their Laravel routes.
 *
 * An Ominity route has a `name` (the name of a route in your Laravel app; `page` for pages), a `locale`,
 * `parameters` (`id`, `slug`) and `alternates` (the route per language); {@see route()} builds the URL with Laravel's
 * router. {@see resolve()} goes the other way: a path to the route with its page. The Channel API has routes for pages
 * only; products, categories and entries keep your own URL patterns.
 */
class OminityRouterService
{
    /**
     * @param  array<string, mixed>  $config  `ominity.routes`
     */
    public function __construct(
        protected ChannelClient $ominity,
        protected array $config,
    ) {}

    /**
     * The URL of an Ominity route (a route resource, the `routes` of a page, a menu target, …) in the app.
     *
     * @param  resource|array<string, mixed>|object  $route  With `name` and `parameters`.
     */
    public function route(array|object $route, ?string $locale = null, bool $keepQuery = false): string
    {
        $route = Objects::toArray($route);
        $name = (string) ($route['name'] ?? '');
        $laravelRoute = app('router')->getRoutes()->getByName($name);

        if ($laravelRoute === null && is_string($route['path'] ?? null)) {
            return url($route['path']);
        }

        $requiredParameters = $laravelRoute?->parameterNames() ?? [];

        $filteredParams = array_filter((array) ($route['parameters'] ?? []), function ($key) use ($requiredParameters) {
            return in_array($key, $requiredParameters, true);
        }, ARRAY_FILTER_USE_KEY);

        $locale ??= in_array('locale', $requiredParameters, true) && is_string($route['locale'] ?? null) ? $route['locale'] : null;

        if ($locale) {
            $filteredParams['locale'] = $locale;
        }

        if ($keepQuery) {
            $filteredParams = array_merge(request()->query(), $filteredParams);
        }

        return route($name, $filteredParams);
    }

    /**
     * The URL of the first Ominity route with this name that matches the filter (cached), or null.
     *
     * @param  array<string, mixed>  $filter  `filter[...]` of `cms/routes`: `id`, `slug` (partial, exact when it starts
     *                                        with `/`), `published`, `publishedAt`. E.g. `['id' => 12]`.
     *
     * @throws ApiException For a filter the API doesn't know.
     */
    public function get(string $name, array $filter = []): ?string
    {
        $route = $this->remember('route-'.md5($name.'|'.json_encode($filter)), function () use ($filter) {
            return $this->ominity->cms->routes->list(['limit' => 1, 'filter' => $filter])->items()[0] ?? null;
        });

        return $route === null || $route->get('name') !== $name ? null : $this->route($route);
    }

    /**
     * The URL of a route in each of its languages (`alternates`), for hreflang links: locale => URL.
     *
     * @param  resource|array<string, mixed>|object  $route
     * @return array<string, string>
     */
    public function alternates(array|object $route): array
    {
        $urls = [];

        foreach ((array) (Objects::toArray($route)['alternates'] ?? []) as $locale => $alternate) {
            if (is_array($alternate) || is_object($alternate)) {
                $urls[(string) $locale] = $this->route($alternate, (string) $locale);
            }
        }

        return $urls;
    }

    /**
     * The Ominity route of a path, with its page or entry and its alternates per language (`cms/routes/resolve`,
     * cached). Null when nothing lives at the path.
     *
     * @param  array<string, mixed>  $query  E.g. `include`.
     *
     * @throws ApiException On errors other than 404.
     */
    public function resolve(string $path, array $query = []): ?Resource
    {
        $path = '/'.ltrim($path, '/');

        return $this->remember('route-resolve-'.md5($path.'|'.json_encode($query)), function () use ($path, $query) {
            try {
                return $this->ominity->cms->routes->resolve($path, $query);
            } catch (ApiException $exception) {
                if ($exception->status === 404) {
                    return null;
                }

                throw $exception;
            }
        });
    }

    /**
     * Every Ominity route, page by page (for sitemaps).
     *
     * @param  array<string, mixed>  $query
     * @return \Generator<int, resource>
     *
     * @throws ApiException
     */
    public function all(array $query = []): \Generator
    {
        return $this->ominity->cms->routes->iterate(['limit' => 100] + $query);
    }

    /**
     * Caches the fields of a resource (never the resource object) per locale.
     *
     * @param  \Closure(): ?resource  $fetch
     */
    protected function remember(string $key, \Closure $fetch): ?Resource
    {
        if (! ($this->config['cache']['enabled'] ?? false)) {
            return $fetch();
        }

        $fields = Cache::store($this->config['cache']['store'] ?? null)->remember(
            $key.'-'.app()->getLocale(),
            $this->config['cache']['expiration'] ?? 3600,
            fn () => $fetch()?->toArray(),
        );

        return is_array($fields) ? new Resource($fields) : null;
    }
}
