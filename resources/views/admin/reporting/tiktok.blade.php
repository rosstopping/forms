@extends('layouts.app')
@section('content')
<header class="space-y-2">
    <a class="font-medium text-teal-800 underline underline-offset-4" href="{{ route('admin.reporting.site', $website) }}">{{ $website->name }} reports</a>
    <h1 class="text-3xl font-semibold tracking-tight">TikTok Ads</h1>
    @unless (isset($callback))
        <p class="break-words text-slate-600">Advertiser {{ $account['advertiser_id'] }} · {{ $account['currency'] }} · {{ $account['timezone'] }}</p>
    @endunless
</header>
@if (isset($callback))
    <section class="max-w-2xl space-y-4">
        <h2 class="text-xl font-semibold">Set up reporting</h2>
        <p class="text-slate-600">TikTok Ads is disconnected. Spend and destination clicks are unavailable. Automatic sync is off.</p>
        <ol class="list-decimal space-y-4 pl-5">
            <li>In TikTok for Business, open <strong>My Apps</strong> and select the existing developer app. Under <strong>Scope of permission</strong>, choose <strong>Edit</strong> and request <strong>Reporting → Consolidated Report</strong> only.</li>
            <li>Register this callback URL for advertiser authorisation.
                <code class="mt-2 block select-all break-all rounded-lg bg-white p-3 text-sm">{{ $callback }}</code>
            </li>
            <li>After approval, verify the advertiser ID, currency and time zone in Ads Manager. Configure the grant securely in Sitewell before connecting this account.</li>
        </ol>
        <a href="https://business-api.tiktok.com/portal/docs/app-permissions/v2.0" rel="noreferrer" class="inline-block font-medium text-teal-800 underline underline-offset-4">TikTok app permissions guide</a>
    </section>
@else
@if ($errors->any())
    <p class="font-medium text-red-800" role="alert">{{ $errors->first() }}</p>
@endif
@if (! $connection && ! $stale)
    <form method="post" action="{{ route('admin.reporting.tiktok.connect', $website) }}" class="space-y-4">
        @csrf
        <p>Confirm the advertiser ID in TikTok Ads Manager. Authorise only this account and consolidated reporting. Sitewell can read spend and destination clicks.</p>
        @if (config('services.tiktok_ads.report_scope_id') === 'inspect')
            @if ($scopeIds = session('tiktok_scope_'.$account['binding']))
                <p role="status">Scope IDs for this advertiser are {{ $scopeIds }}. No token saved. Verify the reporting permission before connecting.</p>
            @endif
            <p>Check the permission IDs for this advertiser. Sitewell discards the token and leaves reporting disconnected.</p>
            <button type="submit" class="ui-button ui-button-primary">Check reporting access</button>
        @else
            <button type="submit" class="ui-button ui-button-primary">Connect TikTok Ads</button>
        @endif
    </form>
@elseif ($connection)
    <section class="space-y-3">
        <h2 class="text-xl font-semibold">Preview a report</h2>
        <p class="text-slate-600">{{ $rangeEnabled ? 'Select up to 30 closed days.' : 'Choose one closed day with known spend for the first comparison.' }} Each successful preview replaces the saved report for this website. Automatic sync is off.</p>
        <form method="post" action="{{ route('admin.reporting.tiktok.preview', $website) }}" class="flex flex-wrap items-end gap-4">
            @csrf
            @foreach ($rangeEnabled ? ['from' => 'From', 'to' => 'To'] : ['from' => 'Report date'] as $key => $label)
                <label class="grid min-w-0 gap-1 text-sm font-medium">{{ $label }}
                    <input class="ui-input min-w-0" type="date" name="{{ $key }}" value="{{ $snapshot[$key] ?? $yesterday }}" max="{{ $yesterday }}" required>
                </label>
            @endforeach
            <button class="ui-button ui-button-primary" type="submit">Fetch report</button>
        </form>
    </section>
    @if ($snapshot)
        <section class="min-w-0 space-y-3">
            <h2 class="text-xl font-semibold">Saved preview</h2>
            <p class="text-sm font-medium text-slate-800">{{ $period }} · {{ $coverage }}</p>
            <p class="text-sm text-slate-600">Missing days remain unavailable. Destination clicks can include in-app destinations. They do not confirm page loads.</p>
            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Campaign days">
                <table class="block w-full text-left text-sm tabular-nums sm:table">
                    <thead class="hidden sm:table-header-group"><tr class="border-b border-slate-300"><th class="py-3 pr-4">Date</th><th class="pr-4">Campaign and ID</th><th class="pr-4 text-right">Spend ({{ $snapshot['currency'] }})</th><th class="text-right">Destination clicks</th></tr></thead>
                    <tbody class="block sm:table-row-group">
                    @foreach ($snapshot['rows'] as $row)
                        <tr class="grid grid-cols-2 gap-y-2 border-b border-slate-200 py-4 sm:table-row">
                            <td class="col-span-2 whitespace-nowrap text-slate-600 sm:py-3 sm:pr-4">{{ $row['date'] }}</td>
                            <th scope="row" class="col-span-2 font-medium break-all sm:pr-4">{{ $row['name'] }} <span class="block text-slate-600">ID {{ $row['id'] }}</span></th>
                            <td class="sm:pr-4 sm:text-right"><span class="block text-slate-600 sm:hidden">Spend ({{ $snapshot['currency'] }})</span>{{ number_format($row['minor']/100, 2) }}</td>
                            <td class="text-right"><span class="block text-slate-600 sm:hidden">Destination clicks</span>{{ number_format($row['clicks']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@else
    <p>Account details changed. Disconnect the saved grant before reconnecting.</p>
@endif
@if ($connection || $stale)
    <form method="post" action="{{ route('admin.reporting.tiktok.disconnect', $website) }}" class="space-y-2 border-t border-slate-200 pt-5">
        @csrf
        @method('DELETE')
        <p class="text-sm text-slate-600">Disconnecting deletes the local grant and saved preview. Revoke access separately in TikTok.</p>
        <button type="submit" class="ui-button ui-button-secondary">Disconnect from Sitewell</button>
    </form>
@endif
@endif
@endsection
