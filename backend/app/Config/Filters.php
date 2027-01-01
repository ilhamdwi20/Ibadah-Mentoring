<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;

class Filters extends BaseConfig
{
    /**
     * Aliases for filter classes, so routes can reference them by short name.
     *
     * @var array<string, class-string|list<class-string>>
     */
    public array $aliases = [
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,
        // Fase 1 - Fondasi
        'auth'              => \App\Filters\AuthFilter::class,
        'mustchangepassword' => \App\Filters\MustChangePasswordFilter::class,
        'role'              => \App\Filters\RoleFilter::class,
        'privacyconsent'    => \App\Filters\PrivacyConsentFilter::class,
        'csrfapi'           => \App\Filters\CsrfApiFilter::class,
        'securityheaders'   => \App\Filters\SecurityHeadersFilter::class,
    ];

    /**
     * Filters applied before and after every request.
     *
     * @var array<string, list<string>>
     */
    public array $globals = [
        'before' => [
            // 'honeypot',
            // 'csrf',
            // 'invalidchars',
            // SEC-01 dan SEC-05: dijalankan paling awal. CI4 melewati filter
            // "after" bila ada filter "before" yang mengembalikan respons,
            // jadi header harus sudah terpasang sebelum AuthFilter bisa
            // membalas 401.
            'securityheaders',
        ],
        'after' => [
            // 'honeypot',
            // SEC-01 dan SEC-05: dijalankan global supaya respons galat yang
            // dibuat filter lain (401, 403, 422) juga mendapat header.
            'securityheaders',
        ],
    ];

    /**
     * Filters applied per HTTP method.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * Filters applied to URI patterns.
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [];
}
