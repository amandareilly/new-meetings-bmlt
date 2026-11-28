<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\ApiClient;
use NewMeetings\Contracts\Cache;
use NewMeetings\Contracts\Clock;
use NewMeetings\Contracts\Lock;
use NewMeetings\Contracts\Logger;
use NewMeetings\Contracts\StateStore;
use NewMeetings\Core\BmltApi;
use NewMeetings\Core\ListService;
use NewMeetings\Core\Refresher;
use NewMeetings\Options;

/**
 * Composition root: builds the WordPress adapters and the core services once per request.
 *
 * listService() reads the cache duration and cache_generation from the options when it is first built, so
 * code that changes them in the same request (Refresh now) calls reset() first. Tests call reset() in
 * setUp(): it also drops the ListService memo, so every test starts like a new request. useClock() and
 * useApiClient() replace a part until the next reset() (tests only).
 */
class Services
{
    private static ?ListService $listService = null;
    private static ?BmltApi $api = null;
    private static ?ApiClient $client = null;
    private static ?Clock $clock = null;
    private static ?Cache $cache = null;
    private static ?Lock $lock = null;
    private static ?StateStore $store = null;
    private static ?Logger $logger = null;

    public static function listService(): ListService
    {
        if (self::$listService === null) {
            $o = Options::get();
            self::$listService = new ListService(
                new Refresher(self::api(), self::cache(), self::clock()),
                self::cache(),
                self::lock(),
                self::stateStore(),
                self::clock(),
                self::logger(),
                (int) $o['cache_minutes'] * 60,
                (int) $o['cache_generation']
            );
        }

        return self::$listService;
    }

    public static function api(): BmltApi
    {
        return self::$api ??= new BmltApi(self::$client ??= new WpApiClient());
    }

    public static function clock(): Clock
    {
        return self::$clock ??= new SystemClock();
    }

    public static function cache(): Cache
    {
        return self::$cache ??= new TransientCache();
    }

    public static function lock(): Lock
    {
        return self::$lock ??= new TransientLock();
    }

    public static function stateStore(): StateStore
    {
        return self::$store ??= new OptionStateStore();
    }

    public static function logger(): Logger
    {
        return self::$logger ??= new ErrorLogLogger();
    }

    /**
     * Tests: use this clock (for example frozen at the fixtures' capture time) until reset().
     */
    public static function useClock(Clock $clock): void
    {
        self::$clock = $clock;
        self::$listService = null;
    }

    /**
     * Tests: use this API client instead of WpApiClient until reset().
     */
    public static function useApiClient(ApiClient $client): void
    {
        self::$client = $client;
        self::$api = null;
        self::$listService = null;
    }

    /**
     * Drop only the ListService (and its memo), so the next listService() re-reads cache_minutes and
     * cache_generation. The adapters and any test double stay (Refresh now uses this after bumping the generation).
     */
    public static function resetListService(): void
    {
        self::$listService = null;
    }

    /**
     * Forget every built service and override: the next call builds them again from the current options.
     */
    public static function reset(): void
    {
        self::$listService = null;
        self::$api = null;
        self::$client = null;
        self::$clock = null;
        self::$cache = null;
        self::$lock = null;
        self::$store = null;
        self::$logger = null;
    }
}
