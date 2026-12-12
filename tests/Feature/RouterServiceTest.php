<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Tests\TestCase;

class RouterServiceTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('{locale}/products/{product}', fn () => 'product')->name('products.show');
        $router->get('{locale}/{slug}', fn () => 'page')->name('page');
    }

    public function test_route_builds_the_laravel_url_from_an_ominity_route(): void
    {
        $route = new Resource(['resource' => 'route', 'name' => 'products.show', 'parameters' => ['product' => 'lounge-chair', 'unused' => 1]]);

        $this->assertSame('http://localhost/nl/products/lounge-chair', Ominity::router()->route($route, 'nl'));
        $this->assertSame('http://localhost/en/products/lounge-chair', Ominity::router()->route(['name' => 'products.show', 'parameters' => ['product' => 'lounge-chair', 'locale' => 'en']]));
        $this->assertSame('http://localhost/en/products/lounge-chair', Ominity::router()->route((object) ['name' => 'products.show', 'parameters' => (object) ['product' => 'lounge-chair', 'locale' => 'en']]));
    }

    public function test_get_finds_a_route_by_filter_and_caches_it(): void
    {
        Http::fake([self::API.'/cms/routes*' => self::hal(['count' => 1, '_embedded' => ['routes' => [
            ['resource' => 'route', 'name' => 'page', 'locale' => 'nl', 'parameters' => ['id' => 12, 'slug' => 'over-ons']],
        ]]])]);

        $this->assertSame('http://localhost/nl/over-ons', Ominity::router()->get('page', ['id' => 12]));
        $this->assertSame('http://localhost/nl/over-ons', Ominity::router()->get('page', ['id' => 12]));
        $this->assertNull(Ominity::router()->get('products.show', ['id' => 12]));

        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['limit'] === '1' && $query['filter'] === ['id' => '12'];
        });
    }

    public function test_alternates_gives_the_url_per_language(): void
    {
        $route = new Resource(['resource' => 'route', 'name' => 'page', 'locale' => 'en', 'parameters' => ['id' => 12, 'slug' => 'about-us'], 'alternates' => [
            'en' => ['name' => 'page', 'locale' => 'en', 'parameters' => ['id' => 12, 'slug' => 'about-us']],
            'nl' => ['name' => 'page', 'locale' => 'nl', 'parameters' => ['id' => 12, 'slug' => 'over-ons']],
        ]]);

        $this->assertSame(['en' => 'http://localhost/en/about-us', 'nl' => 'http://localhost/nl/over-ons'], Ominity::router()->alternates($route));
    }

    public function test_resolve_answers_the_route_of_a_path_or_null(): void
    {
        Http::fake([
            self::API.'/cms/routes/resolve?path=%2Fnl%2Fproducten%2Flounge-chair' => self::hal(['resource' => 'route', 'name' => 'page', 'locale' => 'nl', 'parameters' => ['id' => 4, 'slug' => 'over-ons'], '_embedded' => ['page' => ['id' => 4]]]),
            self::API.'/cms/routes/resolve?path=%2Fnowhere' => self::problem(404, 'not_found'),
        ]);

        $route = Ominity::router()->resolve('nl/producten/lounge-chair');

        $this->assertSame('page', $route->name);
        $this->assertSame(4, $route->embedded('page')->id);
        $this->assertNull(Ominity::router()->resolve('/nowhere'));
    }

    public function test_the_canonical_component_renders_the_routes_of_a_page(): void
    {
        $html = $this->blade('<x-ominity::canonical :routes="$routes" />', ['routes' => [
            'en' => ['name' => 'products.show', 'parameters' => ['product' => 'lounge-chair']],
            'nl' => ['name' => 'products.show', 'parameters' => ['product' => 'loungestoel']],
        ]]);

        $html->assertSee('<link rel="canonical" href="http://localhost/en/products/lounge-chair">', false);
        $html->assertSee('<link rel="alternate" href="http://localhost/nl/products/loungestoel" hreflang="nl">', false);
    }
}
