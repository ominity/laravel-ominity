<?php

/**
 * Copyright (c) 2024, Ominity (Connexeon BV)
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without
 * modification, are permitted provided that the following conditions are met:
 *
 * - Redistributions of source code must retain the above copyright notice,
 *    this list of conditions and the following disclaimer.
 * - Redistributions in binary form must reproduce the above copyright
 *    notice, this list of conditions and the following disclaimer in the
 *    documentation and/or other materials provided with the distribution.
 *
 * THIS SOFTWARE IS PROVIDED BY THE AUTHOR AND CONTRIBUTORS ``AS IS'' AND ANY
 * EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
 * WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
 * DISCLAIMED. IN NO EVENT SHALL THE AUTHOR OR CONTRIBUTORS BE LIABLE FOR ANY
 * DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
 * (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR
 * SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER
 * CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT
 * LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY
 * OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH
 * DAMAGE.
 *
 * @license     Berkeley Software Distribution License (BSD-License 2) http://www.opensource.org/licenses/bsd-license.php
 * @author      Ominity <info@ominity.com>
 * @copyright   Ominity (Connexeon BV).
 *
 * @link        https://www.ominity.com
 */
return [

    /*
    |--------------------------------------------------------------------------
    | The Ominity installation and its Channel API
    |--------------------------------------------------------------------------
    |
    | url: the installation, e.g. https://shop.example.test (no /api, no version: the client adds
    |      /api/channel/v1).
    | key: the channel's secret key. Server-rendered sites keep it on the server; it is never sent to the
    |      browser. A publishable key (pk_...) works too, but then the visitor's IP address and user agent
    |      can't be forwarded (rate limits, captcha checks and sign-in records then see this server).
    | publishable_key: optional, for scripts in the browser. Only a key starting with pk_ is ever printed.
    | storefront_client_id: the storefront client of the channel (Settings > OAuth2 credentials, flow
    |      "Storefront"). Needed for signing in; it has no secret.
    | localization: send the app locale as the language of every request.
    |
    */

    'url' => env('OMINITY_URL'),
    'key' => env('OMINITY_KEY'),
    'publishable_key' => env('OMINITY_PUBLISHABLE_KEY'),
    'storefront_client_id' => env('OMINITY_STOREFRONT_CLIENT_ID'),
    'localization' => env('OMINITY_LOCALIZATION', true),

    'http' => [
        'timeout' => env('OMINITY_HTTP_TIMEOUT', 10), // seconds
    ],

    'auth' => [
        // The guard the sign-in helpers log in to; null is the default guard.
        'guard' => env('OMINITY_AUTH_GUARD'),

        // Where tokens and a pending MFA challenge are kept in the session.
        'session_key' => env('OMINITY_AUTH_SESSION_KEY', 'ominity_auth'),

        // Refresh the access token when it expires within this many seconds.
        'refresh_leeway' => env('OMINITY_AUTH_REFRESH_LEEWAY', 60),

        'mfa' => [
            // The named route of your page that asks for the MFA code.
            'route' => env('OMINITY_MFA_ROUTE', 'mfa.validate'),
            // The request fields AuthenticateMfa reads the code and method from.
            'code_input' => 'mfa_code',
            'method_input' => 'mfa_method',
        ],

        'hosted' => [
            // The channel as the hosted sign-in page knows it (id or handle); looked up from the key when empty.
            'channel' => env('OMINITY_CHANNEL'),
            // An allowed redirect URI of the storefront client; defaults to the package's callback route.
            'redirect_uri' => env('OMINITY_REDIRECT_URI'),
            'scope' => env('OMINITY_SCOPE'),
        ],

        // Routes for the hosted sign-in page and social providers:
        // GET {prefix}/sign-in[?provider=google] and GET {prefix}/callback.
        'routes' => [
            'enabled' => env('OMINITY_AUTH_ROUTES', false),
            'prefix' => env('OMINITY_AUTH_ROUTES_PREFIX', 'ominity/auth'),
            'middleware' => ['web'],
            'home' => env('OMINITY_AUTH_HOME', '/'),
        ],
    ],

    'pages' => [
        'cache' => [
            'enabled' => env('OMINITY_PAGES_CACHE_ENABLED', true),
            'expiration' => env('OMINITY_PAGES_CACHE_EXPIRATION', 3600), // Cache expiration time in seconds
            'store' => env('OMINITY_PAGES_CACHE_STORE', 'file'), // Cache store location
            'pre_render' => env('OMINITY_PAGES_CACHE_PRERENDER', true), // Enable pre-rendering of pages
        ],

        'components' => [],
    ],

    'menus' => [
        'cache' => [
            'enabled' => env('OMINITY_MENUS_CACHE_ENABLED', true),
            'expiration' => env('OMINITY_MENUS_CACHE_EXPIRATION', 3600), // Cache expiration time in seconds
            'store' => env('OMINITY_MENUS_CACHE_STORE', 'file'), // Cache store location
            'pre_render' => env('OMINITY_MENUS_CACHE_PRERENDER', true), // Enable pre-rendering of menus
        ],
    ],

    'forms' => [
        'cache' => [
            'enabled' => env('OMINITY_FORMS_CACHE_ENABLED', true),
            'expiration' => env('OMINITY_FORMS_CACHE_EXPIRATION', 3600), // Cache expiration time in seconds
            'store' => env('OMINITY_FORMS_CACHE_STORE', 'file'), // Cache store location
            'pre_render' => env('OMINITY_FORMS_CACHE_PRERENDER', true), // Enable pre-rendering of menus
        ],
        'recaptcha' => [
            'enabled' => env('OMINITY_FORMS_RECAPTCHA_ENABLED', false),
            'driver' => env('OMINITY_FORMS_RECAPTCHA_DRIVER', 'classic'),
            'site_key' => env('OMINITY_FORMS_RECAPTCHA_SITE_KEY', ''),
            'secret_key' => env('OMINITY_FORMS_RECAPTCHA_SECRET_KEY', ''),
            'version' => env('OMINITY_FORMS_RECAPTCHA_VERSION', 'v2'),
            'action' => env('OMINITY_FORMS_RECAPTCHA_ACTION', 'submit'),
            'score' => env('OMINITY_FORMS_RECAPTCHA_SCORE', 0.5), // Minimum score for reCAPTCHA v3
            'enterprise' => [
                'project_id' => env('OMINITY_FORMS_RECAPTCHA_ENTERPRISE_PROJECT_ID', env('GOOGLE_CLOUD_PROJECT', '')),
                'api_key' => env('OMINITY_FORMS_RECAPTCHA_ENTERPRISE_API_KEY', ''),
            ],
        ],
        'fields' => [
            'phone' => [
                'country_enabled' => env('OMINITY_FORMS_PHONE_COUNTRY_ENABLED', false), // Enable custom country list
                'default_country' => env('OMINITY_FORMS_PHONE_DEFAULT_COUNTRY', null), // Default country for phone fields
            ],
        ],
    ],

    'routes' => [
        'cache' => [
            'enabled' => env('OMINITY_ROUTES_CACHE_ENABLED', true),
            'expiration' => env('OMINITY_ROUTES_CACHE_EXPIRATION', 3600), // Cache expiration time in seconds
            'store' => env('OMINITY_ROUTES_CACHE_STORE', 'file'), // Cache store location
        ],
    ],

    'cart' => [
        // The cookie keeps the cart id and its token (encrypted by Laravel's EncryptCookies middleware).
        'cookie_name' => env('OMINITY_CART_COOKIE_NAME', 'ominity_cart'),
        'cookie_expiration' => env('OMINITY_CART_COOKIE_EXPIRATION', 60 * 24 * 30), // 30 days
    ],

    'tracking' => [
        'enabled' => env('OMINITY_TRACKING_ENABLED'),
        'send_in_local' => env('OMINITY_TRACKING_SEND_IN_LOCAL', false),
        'log_in_local' => env('OMINITY_TRACKING_LOG_IN_LOCAL', true),
        'log_events' => env('OMINITY_TRACKING_LOG_EVENTS', false),
        'log_channel' => env('OMINITY_TRACKING_LOG_CHANNEL'),
        'route' => [
            'path' => env('OMINITY_TRACKING_ROUTE_PATH', '/ominity/tracking/events'),
        ],
        'cookie' => [
            'name' => env('OMINITY_TRACKING_COOKIE_NAME', '_omtvid'),
            'expiration' => env('OMINITY_TRACKING_COOKIE_EXPIRATION', 60 * 24 * 365), // minutes
            'path' => env('OMINITY_TRACKING_COOKIE_PATH', '/'),
            'same_site' => env('OMINITY_TRACKING_COOKIE_SAME_SITE', 'lax'),
            'secure' => env('OMINITY_TRACKING_COOKIE_SECURE'),
        ],
        'session' => [
            'enabled' => env('OMINITY_TRACKING_SESSION_FALLBACK', true),
            'key' => env('OMINITY_TRACKING_SESSION_KEY_NAME', '_ominity_visitor_id'),
        ],
        'frontend' => [
            'sample_rate' => env('OMINITY_TRACKING_SAMPLE_RATE', 1),
            'track_page_views' => env('OMINITY_TRACKING_PAGE_VIEWS', true),
            'track_sessions' => env('OMINITY_TRACKING_SESSIONS', true),
            'track_scroll_depth' => env('OMINITY_TRACKING_SCROLL_DEPTH', true),
            'scroll_depth_thresholds' => [25, 50, 75, 100],
            'track_outbound_clicks' => env('OMINITY_TRACKING_OUTBOUND_CLICKS', true),
            'track_file_downloads' => env('OMINITY_TRACKING_FILE_DOWNLOADS', true),
            'track_form_submissions' => env('OMINITY_TRACKING_FORM_SUBMISSIONS', true),
            'track_custom_clicks' => env('OMINITY_TRACKING_CUSTOM_CLICKS', true),
            'flush_queue_on_mount' => env('OMINITY_TRACKING_FLUSH_QUEUE', true),
            'queue_key' => env('OMINITY_TRACKING_QUEUE_KEY', '__ominity_tracking_queue_v1'),
            'session_key' => env('OMINITY_TRACKING_SESSION_KEY', '__ominity_tracking_session_v1'),
            'max_queue_size' => env('OMINITY_TRACKING_MAX_QUEUE_SIZE', 50),
            'event_names' => [],
            'extra_metadata' => [],
        ],
    ],

    'svg' => [
        'cache' => [
            'enabled' => env('OMINITY_SVG_CACHE_ENABLED', true),
            'expiration' => env('OMINITY_SVG_CACHE_EXPIRATION', 2592000), // 30 days
            'store' => env('OMINITY_SVG_CACHE_STORE', 'file'),
        ],
    ],

    // The user provider: place the following in config/auth.php
    // 'guards' => [
    //      'web' => [
    //          'driver' => 'session',
    //          'provider' => 'ominity_users',
    //      ],
    // ],
    // 'providers' => [
    //      'ominity_users' => [
    //          'driver' => 'ominity',
    //      ],
    // ],
];
