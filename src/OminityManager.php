<?php

namespace Ominity\Laravel;

use Illuminate\Contracts\Container\Container;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Laravel\Auth\OminityAuth;
use Ominity\Laravel\Services\OminityCartService;
use Ominity\Laravel\Services\OminityFormService;
use Ominity\Laravel\Services\OminityRouterService;
use Ominity\Laravel\Services\OminityTrackingService;
use Ominity\Laravel\Services\VatValidationService;

class OminityManager
{
    public function __construct(private Container $app) {}

    /**
     * The Channel API client of the current request.
     */
    public function api(): ChannelClient
    {
        return $this->app->make(ChannelClient::class);
    }

    public function auth(): OminityAuth
    {
        return $this->app->make(OminityAuth::class);
    }

    public function renderer(): OminityPageRenderer
    {
        return $this->app->make(OminityPageRenderer::class);
    }

    public function router(): OminityRouterService
    {
        return $this->app->make(OminityRouterService::class);
    }

    public function forms(): OminityFormService
    {
        return $this->app->make(OminityFormService::class);
    }

    public function vatValidator(): VatValidationService
    {
        return $this->app->make(VatValidationService::class);
    }

    public function cart(): OminityCartService
    {
        return $this->app->make(OminityCartService::class);
    }

    public function tracking(): OminityTrackingService
    {
        return $this->app->make(OminityTrackingService::class);
    }
}
