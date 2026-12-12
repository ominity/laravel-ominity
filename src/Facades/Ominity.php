<?php

namespace Ominity\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Laravel\Auth\OminityAuth;
use Ominity\Laravel\OminityManager;
use Ominity\Laravel\OminityPageRenderer;
use Ominity\Laravel\Services\OminityCartService;
use Ominity\Laravel\Services\OminityFormService;
use Ominity\Laravel\Services\OminityRouterService;
use Ominity\Laravel\Services\OminityTrackingService;
use Ominity\Laravel\Services\VatValidationService;

/**
 * (Facade) Class Ominity.
 *
 * @method static ChannelClient api()
 * @method static OminityAuth auth()
 * @method static OminityPageRenderer renderer()
 * @method static OminityRouterService router()
 * @method static OminityFormService forms()
 * @method static VatValidationService vatValidator()
 * @method static OminityCartService cart()
 * @method static OminityTrackingService tracking()
 */
class Ominity extends Facade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return OminityManager::class;
    }
}
