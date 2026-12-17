<!DOCTYPE html>
<html lang="en" class="antialiased">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0f172a">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="16x16 32x32 48x48">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}" sizes="180x180">
    <title>{{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh bg-[#f5f7f7] text-slate-900">
    @auth
        @php
            $currentWebsite = $currentWebsite ?? null;
            $currentWebsiteSection = $currentWebsiteSection ?? \App\Support\WebsiteNavigation::DEFAULT_SECTION;
            $navigationWebsites = $navigationWebsites ?? collect();
            $showOnboardingCallCta = Auth::user()?->isAdmin() && Auth::user()?->onboarding_status === 'trial_active'
                && Auth::user()?->onboarding_trial_ends_at?->isFuture()
                && ! Auth::user()?->onboarding_call_completed_at;
        @endphp
        @impersonating
            <div class="sticky top-0 z-50 flex flex-wrap items-center justify-between gap-3 bg-amber-300 px-4 py-2 text-sm font-medium text-amber-950 sm:px-6">
                <p>You are viewing Sitewell as {{ Auth::user()->name }}.</p>
                <form method="POST" action="{{ route('admin.impersonation.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rounded-md bg-amber-950 px-3 py-1.5 text-sm font-semibold text-white hover:bg-slate-950">Return to admin</button>
                </form>
            </div>
        @endImpersonating
        @if(Auth::user()->isAdmin() && config('reporting.staff_only_reports'))
            @include('admin.reporting.header')
        @else
        <div class="isolate min-h-dvh lg:grid lg:grid-cols-[17rem_minmax(0,1fr)]">
            <aside class="hidden min-h-dvh flex-col bg-slate-950 px-4 py-5 text-white lg:flex">
                <a href="{{ route('admin.dashboard') }}" aria-label="Homepage" class="flex items-center gap-3 px-2">
                    <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-teal-400 text-sm font-semibold text-slate-950">S</span>
                    <span class="min-w-0">
                        <span class="flex text-sm font-semibold tracking-tight">Sitewell</span>
                        <span class="flex text-xs text-slate-400">Website workspace</span>
                    </span>
                </a>

                <nav class="mt-10 pb-24" aria-label="Main navigation">
                    @if (Auth::user()?->isAdmin())
                            <a href="{{ route('admin.content-queue.index') }}" class="flex rounded-lg px-3 py-3 text-sm font-medium text-slate-300 hover:bg-white/5 hover:text-white" @if(request()->routeIs('admin.content-queue.index')) aria-current="page" @endif>My content queue</a>
                        @endif
                        <p class="truncate px-3 text-xs font-medium uppercase tracking-widest text-slate-500" data-website-navigation-heading title="{{ $currentWebsite?->name }}">{{ $currentWebsite?->name ?? 'Your website' }}</p>
                    <div class="mt-2 space-y-1">
                        <a href="{{ route('admin.dashboard') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.dashboard'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.dashboard')])>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M4 13h6V4H4v9Zm0 7h6v-4H4v4Zm10 0h6v-9h-6v9Zm0-16v4h6V4h-6Z" stroke-linejoin="round"/></svg>
                            Overview
                        </a>
                        @if ($currentWebsite && Auth::user()?->isAdmin())
                            @php($isWebsiteWorkspace = request()->route('website') instanceof \App\Models\Website || request()->routeIs('admin.forms.*'))
                            <div class="ml-5 space-y-1 border-l border-white/10 pl-3" data-website-navigation>
                                @foreach ([
                                    'health' => 'Website health',
                                    'plan' => 'Plan of action',
                                    'search' => 'Search performance',
                                    'seo' => 'SEO Intelligence',
                                    'ai-visibility' => 'AI Visibility',
                                    'content' => 'Content',
                                    'forms' => 'Forms',
                                ] as $section => $label)
                                    <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, $section) }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => $isWebsiteWorkspace && $currentWebsiteSection === $section, 'text-slate-400 hover:bg-white/5 hover:text-white' => ! ($isWebsiteWorkspace && $currentWebsiteSection === $section)])>{{ $label }}</a>
                                @endforeach
                                @if ($currentWebsite->wordpress_enabled)
                                    <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'wordpress') }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => $isWebsiteWorkspace && $currentWebsiteSection === 'wordpress', 'text-slate-400 hover:bg-white/5 hover:text-white' => ! ($isWebsiteWorkspace && $currentWebsiteSection === 'wordpress')])>WordPress</a>
                                @endif
                                @if (config('forms.pixel_ui_enabled') && $currentWebsite->pixel_enabled && (Auth::user()?->isAdmin() || $currentWebsite->owner?->hasMembershipFeature(\App\Support\MembershipPlan::FEATURE_GROWTH)))
                                    <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'pixel') }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => $isWebsiteWorkspace && $currentWebsiteSection === 'pixel', 'text-slate-400 hover:bg-white/5 hover:text-white' => ! ($isWebsiteWorkspace && $currentWebsiteSection === 'pixel')])>Pixel</a>
                                @endif
                                <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'business-profile') }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => $isWebsiteWorkspace && $currentWebsiteSection === 'business-profile', 'text-slate-400 hover:bg-white/5 hover:text-white' => ! ($isWebsiteWorkspace && $currentWebsiteSection === 'business-profile')])>Business Profile</a>
                                @if ($currentWebsite->isManageableBy(Auth::user()) && (Auth::user()->isAdmin() || $currentWebsite->owner?->hasMembershipFeature(\App\Support\MembershipPlan::FEATURE_COMPLETE)))
                                    <a href="{{ route('admin.google-ads.index', $currentWebsite) }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.google-ads.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.google-ads.*')])>Google Ads</a>
                                    @if (\App\Models\TikTokAdsConnection::visible(auth()->user(), $currentWebsite))
                                        <a href="{{ route('admin.reporting.tiktok.index', $currentWebsite) }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.reporting.tiktok.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.reporting.tiktok.*')])>TikTok Ads</a>
                                    @endif
                                @endif
                                <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'settings') }}" @class(['flex rounded-lg px-3 py-2 text-sm font-medium', 'bg-white/10 text-white' => $isWebsiteWorkspace && $currentWebsiteSection === 'settings', 'text-slate-400 hover:bg-white/5 hover:text-white' => ! ($isWebsiteWorkspace && $currentWebsiteSection === 'settings')])>Settings</a>
                            </div>
                        @endif
                        @if ($currentWebsite)
                        @if($currentWebsite && !Auth::user()?->isAdmin())<a href="{{ route('admin.search-overview', $currentWebsite) }}" class="flex rounded-lg px-3 py-2.5 text-sm font-medium text-slate-300 hover:bg-white/5">Search performance</a>@endif
                        <a href="{{ route('admin.form-submissions.index') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.form-submissions.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.form-submissions.*')])>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v13a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 18.5v-13Z"/><path d="M8 8h8M8 12h8M8 16h5" stroke-linecap="round"/></svg>
                            <span class="flex-1">Leads</span>
                            @if ($newLeadCount > 0)
                                <span data-new-leads-count class="min-w-6 rounded-full bg-teal-400 px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums text-slate-950" aria-label="{{ $newLeadCount }} new leads">{{ $newLeadCount > 99 ? '99+' : $newLeadCount }}</span>
                            @endif
                            @if ($followUpReminderCount > 0)
                                <span class="min-w-6 rounded-full bg-amber-300 px-1.5 py-0.5 text-center text-xs font-semibold tabular-nums text-slate-950" aria-label="{{ $followUpReminderCount }} lead follow-ups due" title="Follow-ups due">{{ $followUpReminderCount > 99 ? '99+' : $followUpReminderCount }}</span>
                            @endif
                        </a>
                        @endif
                        <a href="{{ route('admin.billing.index') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.billing.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.billing.*')])>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 9h18M7 15h3" stroke-linecap="round"/></svg>
                            Billing
                        </a>
                    </div>

                    @if(Auth::user()?->isAdmin() && !Auth::user()->hasAllWebsiteAccess())<a href="{{ route('admin.overview') }}" class="flex px-3 py-2 text-sm text-slate-300">Admin overview</a>@endif
                    @if (Auth::user()?->hasAllWebsiteAccess())
                        <p class="mt-8 px-3 text-xs font-medium uppercase tracking-widest text-slate-500">Administration</p>
                        <div class="mt-2 space-y-1">
                            <a href="{{ route('admin.overview') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.overview'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.overview')])><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg><span>Dashboard</span></a>
                            <a href="{{ route('admin.onboarding.index') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.onboarding.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.onboarding.*')])>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8-1 2 2 4-4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                Onboarding
                            </a>
                            <a href="{{ route('admin.websites.index') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.websites.index', 'admin.websites.create'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.websites.index', 'admin.websites.create')])>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></svg>
                                Websites
                            </a>
                            <a href="{{ route('admin.website-builder.create') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.website-builder.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.website-builder.*')])>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M12 3v18M3 12h18" stroke-linecap="round"/><path d="M5 5h14v14H5z" opacity=".35"/></svg>
                                Website builder
                            </a>
                            <a href="{{ route('admin.prospects.index') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.prospects.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.prospects.*')])>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M4 19V9m6 10V5m6 14v-7m4 7H2" stroke-linecap="round"/><path d="m4 7 6-4 6 7-4 3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                Outreach
                            </a>
                            <a href="{{ route('admin.users.index') }}" @class(['flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium', 'bg-white/10 text-white' => request()->routeIs('admin.users.*'), 'text-slate-400 hover:bg-white/5 hover:text-white' => ! request()->routeIs('admin.users.*')])>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M16 20v-1.5a4.5 4.5 0 0 0-4.5-4.5h-4A4.5 4.5 0 0 0 3 18.5V20M9.5 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM17 11a3 3 0 0 0 0-6M16 14a4 4 0 0 1 5 4v2" stroke-linecap="round"/></svg>
                                Users
                            </a>
                        </div>
                    @endif
                </nav>

                <div class="fixed bottom-0 left-0 z-40 w-[17rem] border-t border-white/10 bg-slate-950 px-4 py-5" data-desktop-user-menu>
                    <div class="flex items-center gap-3 px-2">
                        <span class="grid size-9 shrink-0 place-items-center rounded-full bg-teal-400/15 text-sm font-semibold text-teal-300">{{ Str::upper(Str::substr(Auth::user()->name, 0, 1)) }}</span>
                        <a href="{{ route('admin.profile.edit') }}" class="min-w-0 flex-1 rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-400">
                            <p class="truncate text-sm font-medium text-white">{{ Auth::user()->name }}</p>
                            <p class="truncate text-xs text-slate-500 hover:text-slate-300">{{ Auth::user()->email }}</p>
                        </a>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="relative rounded-md px-2 py-2 text-xs font-medium text-slate-400 hover:bg-white/5 hover:text-white" aria-label="Log out">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><path d="M14 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h7a2 2 0 0 0 2-2v-3M10 12h11m-3-3 3 3-3 3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                <span class="absolute top-1/2 left-1/2 size-[max(100%,3rem)] -translate-1/2 lg:hidden" aria-hidden="true"></span>
                            </button>
                        </form>
                    </div>
                </div>
            </aside>

            <div class="min-w-0">
                <header class="sticky top-0 z-30 flex h-16 items-center justify-between border-b border-slate-950/10 bg-white/90 px-4 backdrop-blur sm:px-6 lg:justify-end lg:px-8">
                    <a href="{{ route('admin.dashboard') }}" aria-label="Homepage" class="flex items-center gap-2 text-sm font-semibold tracking-tight text-slate-950 lg:hidden"><span class="grid size-8 place-items-center rounded-lg bg-slate-950 text-xs text-teal-300">S</span> Sitewell</a>
                    <div class="flex min-w-0 items-center gap-2">
                        @if ($currentWebsite)
                            @if ($navigationWebsites->count() > 1)
                                <form method="POST" action="{{ route('admin.current-website.update') }}" class="min-w-0">
                                    @csrf
                                    <input type="hidden" name="section" value="{{ $currentWebsiteSection }}">
                                    <label for="current-website" class="sr-only">Current website</label>
                                    <span class="grid min-w-0 grid-cols-[1fr_2rem]">
                                        <select id="current-website" name="website_id" data-website-switcher class="col-span-full row-start-1 max-w-56 appearance-none truncate rounded-lg border border-slate-950/10 bg-white py-2 pr-8 pl-3 text-base text-slate-800 focus-visible:outline-2 focus-visible:-outline-offset-1 focus-visible:outline-teal-600 sm:text-sm">
                                            @foreach ($navigationWebsites as $navigationWebsite)
                                                <option value="{{ $navigationWebsite->id }}" @selected($navigationWebsite->is($currentWebsite))>{{ $navigationWebsite->name }}</option>
                                            @endforeach
                                        </select>
                                        <svg viewBox="0 0 8 5" width="8" height="5" fill="none" class="pointer-events-none col-start-2 row-start-1 place-self-center text-slate-500" aria-hidden="true"><path d="M.5.5 4 4 7.5.5" stroke="currentColor"/></svg>
                                    </span>
                                </form>
                            @else
                                <p class="max-w-48 truncate text-sm font-medium text-slate-700" title="{{ $currentWebsite->name }}">{{ $currentWebsite->name }}</p>
                            @endif
                        @endif
                        <button type="button" class="relative rounded-lg p-2 text-slate-600 hover:bg-slate-100 lg:hidden" aria-label="Open navigation" aria-expanded="false" aria-controls="mobile-navigation" data-mobile-nav-toggle>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-6" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" stroke-linecap="round"/></svg>
                            <span class="absolute top-1/2 left-1/2 size-[max(100%,3rem)] -translate-1/2" aria-hidden="true"></span>
                        </button>
                    </div>
                </header>

                <div id="mobile-navigation" class="fixed inset-0 z-40 hidden lg:hidden" data-mobile-nav>
                    <button type="button" class="absolute inset-0 bg-slate-950/50 backdrop-blur-sm" aria-label="Close navigation" data-mobile-nav-close></button>
                    <div class="absolute inset-y-0 right-0 flex w-[min(22rem,88vw)] flex-col overflow-y-auto bg-slate-950 p-5 text-white shadow-2xl">
                        <div class="flex items-center justify-between">
                            <p class="text-sm font-semibold">Navigation</p>
                            <button type="button" class="relative rounded-lg p-2 text-slate-400 hover:bg-white/5 hover:text-white" aria-label="Close navigation" data-mobile-nav-close><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-6" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" stroke-linecap="round"/></svg><span class="absolute top-1/2 left-1/2 size-[max(100%,3rem)] -translate-1/2" aria-hidden="true"></span></button>
                        </div>
                        <nav class="mt-8 space-y-2" aria-label="Mobile navigation">
                            @if (Auth::user()?->isAdmin())
                            <a href="{{ route('admin.content-queue.index') }}" class="flex rounded-lg px-3 py-3 text-sm font-medium text-slate-300 hover:bg-white/5 hover:text-white" @if(request()->routeIs('admin.content-queue.index')) aria-current="page" @endif>My content queue</a>
                        @endif
                        <p class="truncate px-3 text-xs font-medium uppercase tracking-widest text-slate-500" data-website-navigation-heading title="{{ $currentWebsite?->name }}">{{ $currentWebsite?->name ?? 'Your website' }}</p>
                            <a href="{{ route('admin.dashboard') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Overview</a>
                            @if ($currentWebsite && Auth::user()?->isAdmin())
                                <div class="ml-5 space-y-1 border-l border-white/10 pl-3" data-website-navigation>
                                @foreach ([
                                    'health' => 'Website health',
                                    'plan' => 'Plan of action',
                                    'search' => 'Search performance',
                                    'seo' => 'SEO Intelligence',
                                    'ai-visibility' => 'AI Visibility',
                                    'content' => 'Content',
                                    'forms' => 'Forms',
                                ] as $section => $label)
                                    <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, $section) }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">{{ $label }}</a>
                                @endforeach
                                @if ($currentWebsite->wordpress_enabled)
                                    <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'wordpress') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">WordPress</a>
                                @endif
                                @if (config('forms.pixel_ui_enabled') && $currentWebsite->pixel_enabled && (Auth::user()?->isAdmin() || $currentWebsite->owner?->hasMembershipFeature(\App\Support\MembershipPlan::FEATURE_GROWTH)))
                                    <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'pixel') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Pixel</a>
                                @endif
                                <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'business-profile') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Business Profile</a>
                                @if ($currentWebsite->isManageableBy(Auth::user()) && (Auth::user()->isAdmin() || $currentWebsite->owner?->hasMembershipFeature(\App\Support\MembershipPlan::FEATURE_COMPLETE)))
                                    <a href="{{ route('admin.google-ads.index', $currentWebsite) }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Google Ads</a>
                                    @if (\App\Models\TikTokAdsConnection::visible(auth()->user(), $currentWebsite))
                                        <a href="{{ route('admin.reporting.tiktok.index', $currentWebsite) }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">TikTok Ads</a>
                                    @endif
                                @endif
                                <a href="{{ \App\Support\WebsiteNavigation::routeFor($currentWebsite, 'settings') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Settings</a>
                                </div>
                            @endif
                            @if ($currentWebsite)
                                @if($currentWebsite && !Auth::user()?->isAdmin())<a href="{{ route('admin.search-overview', $currentWebsite) }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Search performance</a>@endif
                                <a href="{{ route('admin.form-submissions.index') }}" class="flex items-center justify-between gap-3 rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5"><span>Leads</span><span class="flex gap-1">@if ($newLeadCount > 0)<span data-new-leads-count class="min-w-7 rounded-full bg-teal-400 px-2 py-0.5 text-center text-xs font-semibold tabular-nums text-slate-950" aria-label="{{ $newLeadCount }} new leads">{{ $newLeadCount > 99 ? '99+' : $newLeadCount }}</span>@endif @if ($followUpReminderCount > 0)<span class="min-w-7 rounded-full bg-amber-300 px-2 py-0.5 text-center text-xs font-semibold tabular-nums text-slate-950" aria-label="{{ $followUpReminderCount }} lead follow-ups due">{{ $followUpReminderCount > 99 ? '99+' : $followUpReminderCount }}</span>@endif</span></a>
                            @endif
                            <a href="{{ route('admin.billing.index') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Billing</a>
                            <a href="{{ route('admin.profile.edit') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Profile</a>
                            @if(Auth::user()?->isAdmin() && !Auth::user()->hasAllWebsiteAccess())<a href="{{ route('admin.overview') }}" class="flex px-3 py-3 text-base text-slate-200">Admin overview</a>@endif
                            @if (Auth::user()?->hasAllWebsiteAccess())<p class="mt-8 px-3 text-xs font-medium uppercase tracking-widest text-slate-500">Administration</p><a href="{{ route('admin.overview') }}" class="flex items-center gap-3 rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5 shrink-0" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg><span>Dashboard</span></a><a href="{{ route('admin.onboarding.index') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Onboarding</a><a href="{{ route('admin.websites.index') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Websites</a><a href="{{ route('admin.website-builder.create') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Website builder</a><a href="{{ route('admin.prospects.index') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Outreach</a><a href="{{ route('admin.users.index') }}" class="flex rounded-lg px-3 py-3 text-base font-medium text-slate-200 hover:bg-white/5">Users</a>@endif
                        </nav>
                        <form method="POST" action="{{ route('logout') }}" class="mt-auto border-t border-white/10 pt-4">
                            @csrf
                            <button type="submit" class="w-full rounded-lg px-3 py-3 text-left text-base font-medium text-slate-300 hover:bg-white/5 hover:text-white">Log out</button>
                        </form>
                    </div>
                </div>

                @if ($showOnboardingCallCta)
                    <aside class="border-b border-violet-200 bg-violet-50 px-4 py-3 sm:px-6 lg:px-8" aria-label="Onboarding call">
                        <div class="mx-auto flex max-w-[92rem] flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-sm text-violet-950"><span class="font-semibold">{{ Auth::user()?->onboarding_call_booked_at ? 'Your onboarding call is booked.' : 'Get more from your trial.' }}</span> {{ Auth::user()?->onboarding_call_booked_at ? 'We’ll use the call to turn your findings into a practical plan.' : 'Book a free call and we’ll talk you through your findings and the improvements worth prioritising.' }}</p>
                            <a href="{{ route('admin.onboarding-call') }}" target="_blank" rel="noreferrer" class="inline-flex shrink-0 items-center justify-center rounded-lg bg-violet-700 px-3.5 py-2 text-sm font-semibold text-white hover:bg-violet-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">{{ Auth::user()?->onboarding_call_booked_at ? 'Reschedule your call' : (Auth::user()?->onboarding_call_booking_started_at ? 'Finish booking your call' : 'Book your free call') }}</a>
                        </div>
                    </aside>
                @endif

                <main class="admin-content mx-auto max-w-[96rem] p-4 sm:p-6 lg:p-8 xl:p-10">
                    @if (Auth::user()?->isAdmin() && $searchConsoleAccessWarning && (($isWebsiteWorkspace ?? false) || request()->routeIs('admin.dashboard')))
                        <section class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-5" role="alert" aria-labelledby="search-console-access-title">
                            <h2 id="search-console-access-title" class="font-semibold text-amber-950">Search Console access needs attention</h2>
                            <p class="mt-1 text-sm text-amber-900">Sitewell cannot read Search Console data for {{ $currentWebsite->name }} ({{ $searchConsoleAccessWarning->property_url }}). The property may have lost verification, or the connected Google account may no longer have permission. Search data cannot update while access is unavailable.</p>
                            <p class="mt-2 text-sm text-amber-900">Check ownership verification and account permissions in Google Search Console. This notice clears automatically after Sitewell successfully reads the property again.</p>
                            <div class="mt-3 flex flex-wrap gap-3">
                                <a href="https://search.google.com/search-console" target="_blank" rel="noopener noreferrer" class="ui-button ui-button-secondary">Open Search Console</a>
                                @if ($currentWebsite->isManageableBy(Auth::user()) && (Auth::user()->isAdmin() || $currentWebsite->owner?->hasMembershipFeature(\App\Support\MembershipPlan::FEATURE_SEARCH_CONSOLE)))
                                    <a href="{{ route('admin.search-console.connect', $currentWebsite) }}" class="ui-button ui-button-secondary">Reconnect Google</a>
                                @endif
                            </div>
                        </section>
                    @endif
                    @yield('content')
                </main>
            </div>
        </div>
        @endif
    @else
        <main class="isolate mx-auto min-h-dvh max-w-7xl p-4 sm:p-6">
            @yield('content')
        </main>
    @endauth
</body>
</html>
