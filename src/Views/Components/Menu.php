<?php

namespace Ominity\Laravel\Views\Components;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\Component;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Support\Objects;

class Menu extends Component
{
    public string $identifier;

    public string $class;

    /**
     * Create a new component instance.
     *
     * @param  array  $items
     * @return void
     */
    public function __construct(string $identifier, string $class = '')
    {
        $this->identifier = $identifier;
        $this->class = $class;
    }

    /**
     * Get the view / contents that represent the component.
     *
     * @return View|string
     */
    public function render()
    {
        $config = config('ominity.menus.cache');

        if ($config['enabled'] == 'true') {
            $cacheKey = 'menu-html-'.$this->identifier.'-'.app()->getLocale();

            $menuHtml = Cache::store($config['store'])->remember(
                $cacheKey,
                $config['expiration'],
                function () {
                    return $this->fetchAndRenderMenu();
                }
            );
        } else {
            $menuHtml = $this->fetchAndRenderMenu();
        }

        return $menuHtml;
    }

    /**
     * Fetch menu from the API and render it as HTML.
     *
     * @return string
     */
    protected function fetchAndRenderMenu()
    {
        $config = config('ominity.menus.cache');

        if ($config['enabled'] === 'data') {
            $menu = Cache::store($config['store'])->remember(
                'menu-'.$this->identifier.'-'.app()->getLocale(),
                $config['expiration'],
                fn () => $this->fetchMenu(),
            );
        } else {
            $menu = $this->fetchMenu();
        }

        $menu = $menu === null ? null : Objects::from($menu);
        $class = $this->class;

        return view('ominity::components.menu', compact('menu', 'class'))->render();
    }

    /**
     * The menu with this identifier, its items rendered in the visitor's language (`cms/menus?include=rendered`).
     *
     * @return array<string, mixed>|null
     */
    protected function fetchMenu(): ?array
    {
        $menus = Ominity::api()->cms->menus->list([
            'limit' => 1,
            'include' => 'rendered',
            'filter' => [
                'identifier' => $this->identifier,
            ],
        ]);

        return ($menus->items()[0] ?? null)?->toArray();
    }
}
