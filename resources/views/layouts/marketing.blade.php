<!DOCTYPE html>
<html lang="en-GB" class="antialiased">
<head>
    <x-marketing.tag-manager />
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="16x16 32x32 48x48">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}" sizes="180x180">
    <meta name="description" content="@yield('meta_description', 'Digizu manages website and SEO improvements for UK businesses.')">
    @if (request()->routeIs('marketing.website-audits.*', 'admin.onboarding.audits.show'))
        <meta name="robots" content="noindex">
    @else
        <link rel="canonical" href="{{ request()->url() }}">
    @endif
    <meta property="og:site_name" content="Digizu">
    <meta property="og:locale" content="en_GB">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:title" content="@yield('title', 'Digizu'){{ $__env->hasSection('concise_title') ? '' : ' · Digizu' }}">
    <meta property="og:description" content="@yield('meta_description', 'Digizu manages website and SEO improvements for UK businesses.')">
    <meta property="og:url" content="{{ request()->url() }}">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="@yield('title', 'Digizu'){{ $__env->hasSection('concise_title') ? '' : ' · Digizu' }}">
    <meta name="twitter:description" content="@yield('meta_description', 'Digizu manages website and SEO improvements for UK businesses.')">
    <title>@yield('title', 'Digizu'){{ $__env->hasSection('concise_title') ? '' : ' · Digizu' }}</title>
    @fonts
    @yield('structured_data')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if (request()->routeIs('marketing.home', 'marketing.free-site-audit', 'marketing.website-audits.show', 'marketing.website-audits.full', 'admin.onboarding.audits.show') || session()->has('marketing_enquiry_event'))
        @vite('resources/js/marketing-events.js')
    @endif
</head>
<body class="marketing-site prospect-workspace min-h-dvh bg-white text-ink">
    <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:top-4 focus:left-4 focus:z-50 focus:rounded-full focus:bg-white focus:px-5 focus:py-3 focus:text-ink focus:shadow-lg focus:outline-2 focus:outline-offset-2 focus:outline-garden">Skip to content</a>
    <x-marketing.consent-banner />
    <x-marketing.enquiry-event />
    <div class="isolate min-h-dvh">
        @if (request()->routeIs('marketing.pricing') && \App\Support\MembershipPlan::activeGrowthOffer())
            <a href="{{ route('marketing.pricing') }}" class="flex items-center justify-center gap-2 bg-garden px-5 py-2.5 text-center text-sm font-medium text-white hover:bg-moss"><span>2026 Growth offer: save 20% — now £316/month</span><span aria-hidden="true">→</span></a>
        @endif
        <header class="bg-white text-ink">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-5 px-5 py-4 sm:px-8 sm:py-5 lg:px-10">
                <p class="shrink-0 text-2xl font-semibold tracking-tight sm:text-3xl"><a href="{{ route('marketing.home') }}" aria-label="Homepage">digizu<span class="text-garden">.</span></a></p>
                <nav aria-label="Main navigation" class="flex flex-wrap items-center justify-end gap-x-4 gap-y-2">
                    @if (\App\Support\PublicWebsite::origin())
                        <a href="/pay-monthly-websites/" class="font-medium text-garden underline underline-offset-4">Website plans</a>
                    @endif
                    <a href="{{ route('marketing.free-site-audit') }}" class="inline-flex min-h-12 items-center justify-center gap-2 rounded-full px-4 py-3 text-center text-base font-medium ring-1 ring-black/20 hover:bg-lichen focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-garden sm:gap-3 sm:px-5 sm:text-sm"><span class="sm:hidden">Free Audit</span><span class="max-sm:hidden">Get your free search audit</span><span aria-hidden="true">→</span></a>
                </nav>
            </div>
        </header>

        <main id="main-content" tabindex="-1">
            @if (app()->environment('local') && isset($audit) && data_get($audit->insights, 'local_preview'))
                <aside role="note" class="mx-auto mb-6 max-w-7xl rounded-2xl bg-lichen px-5 py-4 text-base text-ink sm:px-8">
                    Local preview. Website and search checks are saved from {{ \Illuminate\Support\Carbon::parse(data_get($audit->insights, 'local_preview.source_created_at'))->format('j F Y') }}.
                    Service page coverage was checked on {{ \Illuminate\Support\Carbon::parse(data_get($audit->insights, 'service_pages.result.checked_at'))->format('j F Y') }}.
                </aside>
            @endif
            @yield('content')
        </main>

        <footer class="border-t border-black/10 bg-white text-ink">
            <div class="mx-auto flex max-w-7xl flex-col gap-6 px-5 py-8 sm:px-8 lg:flex-row lg:items-center lg:justify-between lg:px-10">
                <p class="text-base text-ink/65 sm:text-sm">© {{ now()->year }} Digizu.</p>
                <nav aria-label="Footer navigation" class="flex flex-wrap gap-x-6 gap-y-2 text-base text-ink/65 sm:text-sm">
                    <a href="{{ route('marketing.features') }}" class="inline-flex min-h-12 items-center hover:text-ink">Services</a>
                    @if (\App\Support\PublicWebsite::origin())
                        <a href="/case-studies/" class="inline-flex min-h-12 items-center hover:text-ink">Case studies</a>
                    @endif
                    <a href="{{ route('marketing.agencies') }}" class="inline-flex min-h-12 items-center hover:text-ink">For agencies</a>
                    <a href="{{ route('marketing.about') }}" class="inline-flex min-h-12 items-center hover:text-ink">About</a>
                    <a href="{{ route('marketing.faqs') }}" class="inline-flex min-h-12 items-center hover:text-ink">FAQs</a>
                    <a href="{{ route('marketing.journal') }}" class="inline-flex min-h-12 items-center hover:text-ink">Journal</a>
                    <button type="button" data-consent-manage class="inline-flex min-h-12 items-center text-left hover:text-ink focus-visible:outline-offset-4">Cookie settings</button>
                    <a href="{{ route('marketing.privacy') }}" class="inline-flex min-h-12 items-center hover:text-ink">Privacy policy</a>
                    <a href="{{ route('marketing.terms') }}" class="inline-flex min-h-12 items-center hover:text-ink">Terms of service</a>
                </nav>
            </div>
            <p class="mx-auto max-w-7xl px-5 pb-8 text-sm text-ink/65 sm:px-8 lg:px-10">DIGIZU LTD is registered in England and Wales under company number 09516524. Our registered office is Unit A, 82 James Carter Road, Mildenhall, IP28 7DE, United Kingdom.</p>
        </footer>

    </div>
</body>
</html>
