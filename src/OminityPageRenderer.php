<?php

namespace Ominity\Laravel;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Exceptions\PageConentNotIncludedException;
use Ominity\Laravel\Services\OminityTrackingService;
use Ominity\Laravel\Support\Objects;
use Ominity\Laravel\Views\Components\OminityComponent;

/**
 * Renders the content of a page (`cms/pages/{page}?include=content`) with the Blade components configured in
 * `ominity.pages.components` (component name => class), and caches the HTML per page and language.
 *
 * A page is cached unless the API says `isCached: false` (the Channel API doesn't send the flag today, so every page
 * is cached while `ominity.pages.cache.enabled` is on).
 */
class OminityPageRenderer
{
    public function __construct(
        protected ChannelClient $ominity,
        protected OminityTrackingService $tracking,
    ) {}

    /**
     * Get rendered HTML for a page by ID.
     *
     * @param  string|null  $language  Defaults to the app locale.
     * @param  bool  $forced  Render even when the HTML is cached.
     */
    public function renderPagebyId(int|string $pageId, ?string $language = null, bool $forced = false): string
    {
        $language ??= app()->getLocale();
        $cacheKey = $this->cacheKey($pageId, $language);
        $cacheStore = $this->cacheStore();

        if ($cacheStore !== null && ! $forced && $cacheStore->has($cacheKey)) {
            if (! $this->applyCachedTrackingMetadata($cacheStore, $cacheKey)) {
                $this->applyPageTrackingMetadata($this->client($language)->cms->pages->get($pageId), $language);
            }

            return (string) $cacheStore->get($cacheKey);
        }

        $page = $this->client($language)->cms->pages->get($pageId, ['include' => 'content']);

        return $this->renderContent($page, $language);
    }

    /**
     * Get rendered HTML for a page read with `include=content`.
     *
     * @param  resource|array<string, mixed>|object  $page
     *
     * @throws PageConentNotIncludedException
     */
    public function renderPage(array|object $page, ?string $language = null, bool $forced = false): string
    {
        $page = $page instanceof Resource ? $page : new Resource(Objects::toArray($page));
        $language ??= app()->getLocale();
        $cacheKey = $this->cacheKey($page->id(), $language);
        $cacheStore = $this->cacheStore();

        if ($cacheStore !== null && ! $forced && $cacheStore->has($cacheKey)) {
            $this->applyPageTrackingMetadata($page, $language);

            return (string) $cacheStore->get($cacheKey);
        }

        if (empty($page->content)) {
            throw new PageConentNotIncludedException("Content for page ID {$page->id()} is not included. Make sure to pass a page read with include=content.");
        }

        return $this->renderContent($page, $language);
    }

    protected function renderContent(Resource $page, string $language): string
    {
        OminityComponent::setPage($page);
        $this->applyPageTrackingMetadata($page, $language);

        $output = '';
        foreach ((array) $page->content as $component) {
            $output .= $this->renderComponent(Objects::from($component));
        }

        $cacheStore = $this->cacheStore();

        if ($cacheStore !== null && $page->get('isCached', true) !== false) {
            $cacheKey = $this->cacheKey($page->id(), $language);
            $expiration = config('ominity.pages.cache.expiration', 3600);

            $cacheStore->put($cacheKey, $output, $expiration);
            $cacheStore->put($this->trackingCacheKey($cacheKey), $this->tracking->buildCmsPageMetadata($page, $language), $expiration);
        }

        return $output;
    }

    protected function renderComponent(mixed $component): string
    {
        if (! is_object($component) || ! isset($component->component)) {
            return '';
        }

        $componentClass = config("ominity.pages.components.{$component->component}");

        if (is_string($componentClass) && class_exists($componentClass)) {
            $instance = new $componentClass(Objects::object($component->fields ?? null));

            return $instance->render()->render();
        }

        return '';
    }

    protected function client(string $language): ChannelClient
    {
        return (clone $this->ominity)->setLanguage($language);
    }

    protected function cacheStore(): ?Repository
    {
        $config = config('ominity.pages.cache');

        return ($config['enabled'] ?? false) ? Cache::store($config['store'] ?? null) : null;
    }

    protected function cacheKey(int|string|null $pageId, string $language): string
    {
        return md5("ominity_page_{$pageId}_{$language}");
    }

    protected function applyPageTrackingMetadata(Resource $page, string $language): void
    {
        $this->tracking->mergePageMetadata($this->tracking->buildCmsPageMetadata($page, $language));
    }

    protected function applyCachedTrackingMetadata(Repository $cacheStore, string $cacheKey): bool
    {
        $trackingMetadata = $cacheStore->get($this->trackingCacheKey($cacheKey));
        if (is_array($trackingMetadata) && ! empty($trackingMetadata)) {
            $this->tracking->mergePageMetadata($trackingMetadata);

            return true;
        }

        return false;
    }

    protected function trackingCacheKey(string $cacheKey): string
    {
        return "{$cacheKey}_tracking";
    }
}
