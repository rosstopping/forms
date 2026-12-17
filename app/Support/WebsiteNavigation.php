<?php

namespace App\Support;

use App\Models\TikTokAdsConnection;
use App\Models\Website;
use Illuminate\Http\Request;

class WebsiteNavigation
{
    public const DEFAULT_SECTION = 'health';

    public const SECTIONS = [
        'health',
        'plan',
        'search',
        'seo',
        'ai-visibility',
        'content',
        'wordpress',
        'pixel',
        'business-profile',
        'google-ads',
        'tiktok-ads',
        'forms',
        'leads',
        'settings',
    ];

    public static function sectionForRequest(Request $request): string
    {
        if (! $request->user()?->isAdmin()) {
            return match (true) {
                $request->routeIs('admin.search-overview') => 'search',
                $request->routeIs('admin.form-submissions.*') => 'leads',
                $request->routeIs('admin.billing.*') => 'billing',
                default => 'overview',
            };
        }

        if ($request->routeIs('admin.website-growth-plans.*')) {
            return 'plan';
        }

        if ($request->routeIs('admin.reporting.tiktok.*')) {
            return 'tiktok-ads';
        }

        if ($request->routeIs('admin.google-ads.*')) {
            return 'google-ads';
        }

        $routeSection = $request->route('section');

        if (is_string($routeSection) && in_array($routeSection, self::SECTIONS, true)) {
            return $routeSection;
        }

        $querySection = $request->query('tab');

        if (is_string($querySection) && in_array($querySection, self::SECTIONS, true)) {
            return $querySection;
        }

        return match (true) {
            $request->routeIs('admin.website-health-reports.*', 'admin.website-health-report-pages.*') => 'health',
            $request->routeIs('admin.search-console.*', 'admin.search-opportunities.*') => 'search',
            $request->routeIs('admin.ai-visibility.*') => 'ai-visibility',
            $request->routeIs('admin.seo-*') => 'seo',
            $request->routeIs('admin.forms.*') => 'forms',
            $request->routeIs('admin.form-submissions.*') => 'leads',
            default => self::DEFAULT_SECTION,
        };
    }

    public static function routeFor(Website $website, string $section): string
    {
        if ($section === 'plan') {
            return route('admin.website-growth-plans.index', $website);
        }

        if ($section === 'leads') {
            return route('admin.form-submissions.index');
        }

        if ($section === 'tiktok-ads') {
            return route(TikTokAdsConnection::visible(auth()->user(), $website) ? 'admin.reporting.tiktok.index' : 'admin.reporting.site', $website);
        }

        if ($section === 'google-ads') {
            return route('admin.google-ads.index', $website);
        }

        return route('admin.websites.section', [
            'website' => $website,
            'section' => in_array($section, self::SECTIONS, true) ? $section : self::DEFAULT_SECTION,
        ]);
    }
}
