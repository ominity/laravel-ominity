<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Tests\TestCase;
use Ominity\Laravel\Views\Components\OminityComponent;

class ContentTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('ominity.pages.components.heading', HeadingComponent::class);
        $app['view']->addNamespace('ominity-test', __DIR__.'/../views');
    }

    public function test_a_page_is_rendered_with_its_components_and_cached_per_language(): void
    {
        Http::fake([self::API.'/cms/pages/4?include=content' => self::hal([
            'resource' => 'page',
            'id' => 4,
            'name' => 'Home',
            'slug' => 'home',
            'routes' => ['nl' => ['name' => 'home', 'parameters' => []]],
            'content' => [
                ['component' => 'heading', 'fields' => ['title' => 'Welkom bij Northwind']],
                ['component' => 'unknown', 'fields' => []],
            ],
        ])]);

        $this->assertSame('<h1>Welkom bij Northwind</h1>', Ominity::renderer()->renderPagebyId(4, 'nl'));
        $this->assertSame('<h1>Welkom bij Northwind</h1>', Ominity::renderer()->renderPagebyId(4, 'nl'));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->header('Accept-Language')[0] === 'nl');
        $this->assertSame(4, Ominity::tracking()->getPageMetadata()['origin_resource']['id']);
    }

    public function test_pages_are_pre_rendered_in_every_language_of_the_channel(): void
    {
        Http::fake([
            self::API.'/channel/languages' => self::hal(['count' => 2, '_embedded' => ['languages' => [['code' => 'en'], ['code' => 'nl']]]]),
            self::API.'/cms/pages?limit=100' => self::hal(['count' => 1, '_embedded' => ['pages' => [['id' => 4, 'name' => 'Home']]]]),
            self::API.'/cms/pages/4?include=content' => self::hal(['id' => 4, 'name' => 'Home', 'content' => [['component' => 'heading', 'fields' => ['title' => 'Hi']]]]),
        ]);

        $this->artisan('ominity:pages:pre-render')->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cms/pages/4') && $request->header('Accept-Language')[0] === 'en');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cms/pages/4') && $request->header('Accept-Language')[0] === 'nl');
        $this->assertSame('<h1>Hi</h1>', Ominity::renderer()->renderPagebyId(4, 'nl'));
    }

    public function test_the_menu_component_renders_the_rendered_items(): void
    {
        Http::fake([self::API.'/cms/menus*' => self::hal(['count' => 1, '_embedded' => ['menus' => [[
            'id' => 1,
            'identifier' => 'main',
            'rendered' => [
                ['type' => 'link', 'label' => 'Shop', 'icon' => null, 'style' => ['classes' => 'shop'], 'target' => ['resource' => 'link', 'href' => 'https://shop.example.test/shop']],
            ],
        ]]]])]);

        $html = $this->blade('<x-ominity::menu identifier="main" class="nav" />');

        $html->assertSee('<ul class="nav">', false);
        $html->assertSee('href="https://shop.example.test/shop"', false);
        $html->assertSee('Shop');
        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['filter']['identifier'] === ['eq' => 'main'] && $query['include'] === 'rendered' && $query['limit'] === '1';
        });
    }
}

class HeadingComponent extends OminityComponent
{
    public function render()
    {
        return view()->make('ominity-test::heading', ['title' => $this->field('title')]);
    }
}
