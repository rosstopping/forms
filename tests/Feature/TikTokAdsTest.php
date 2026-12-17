<?php

use App\Models\GoogleAdsConnection;
use App\Models\TikTokAdsConnection;
use App\Models\User;
use App\Models\Website;
use App\Services\TikTokAdsClient;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(now()->parse('2026-12-17 10:00 UTC'));
    Http::preventStrayRequests();
    $this->staff = User::factory()->create(['role' => User::ROLE_ADMIN, 'admin_site_access' => 'assigned']);
    $this->site = Website::factory()->create();
    $this->site->domains()->create(['domain' => 'events.test', 'is_primary' => true]);
    $this->staff->assignedWebsites()->attach($this->site);
    $this->key = str_repeat('x', 42);
    $this->account = ['domain' => 'events.test', 'advertiser_id' => '9876543210987654321', 'currency' => 'GBP', 'timezone' => 'Europe/London', 'token_hash' => hash('sha256', $this->key)];
    config(['app.url' => 'https://sitewell-tiktok.test', 'reporting.staff_only_reports' => true, 'services.tiktok_ads' => [
        'app_id' => '765', 'secret' => 'synthetic-secret', 'report_scope_id' => '42', 'operator_id' => $this->staff->id, 'sites' => [$this->site->id => $this->account],
    ]]);
    $this->url = route('admin.reporting.tiktok.index', $this->site);
    $this->api = route('reporting.tiktok.read', $this->site).'?from=2026-12-16&to=2026-12-16';
    $this->dates = ['from' => '2026-12-16', 'to' => '2026-12-16'];
    $this->grant = ['code' => 0, 'data' => ['access_token' => 'synthetic-grant', 'scope' => [42], 'advertiser_ids' => [$this->account['advertiser_id']]]];
    $this->connection = fn () => TikTokAdsConnection::factory()->create(['website_id' => $this->site->id, 'connected_by' => $this->staff->id, 'advertiser_id' => $this->account['advertiser_id'], 'access_token' => 'synthetic-grant', 'binding' => TikTokAdsConnection::account($this->staff, $this->site)['binding']]);
    $this->callback = function () {
        $url = $this->actingAs($this->staff)->post($this->url.'/connect')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        expect($url)->toStartWith('https://business-api.tiktok.com/portal/auth?')->not->toContain('synthetic-secret');
        expect($params['redirect_uri'])->toBe('https://sitewell-tiktok.test/admin/tiktok-ads/callback');

        return route('admin.reporting.tiktok.callback', ['state' => $params['state'], 'auth_code' => 'synthetic-code']);
    };
});

function tiktokRow(int $id = 1, array $overrides = []): array
{
    return ['dimensions' => ['campaign_id' => (string) $id, 'stat_time_day' => '2026-12-16'], 'metrics' => $overrides + ['campaign_name' => 'Same name', 'advertiser_id' => '9876543210987654321', 'currency' => 'GBP', 'timezone' => 'Europe/London', 'clicks' => '4', 'engagements' => '999', 'spend' => '20.05']];
}

function tiktokPage(array $rows, int $page = 1, ?int $total = null): array
{
    $total ??= count($rows);

    return ['code' => 0, 'data' => ['list' => $rows, 'page_info' => ['page' => $page, 'page_size' => 100, 'total_number' => $total, 'total_page' => (int) ceil($total / 100)]]];
}

test('only the configured operator can connect and read in either workspace', function () {
    $this->get($this->url)->assertRedirect();
    $this->actingAs($this->site->owner)->get($this->url)->assertForbidden();
    $other = User::factory()->create(['role' => User::ROLE_ADMIN, 'admin_site_access' => 'all']);
    $this->actingAs($other)->get($this->url)->assertForbidden();
    $this->get(route('admin.reporting.site', $this->site))->assertDontSee('TikTok Ads');
    $this->actingAs($this->staff)->get(route('admin.reporting.site', $this->site))->assertOk()->assertSee($this->url);
    $this->get($this->url)->assertOk()->assertSee('Connect TikTok Ads')->assertDontSee('synthetic-secret');
    config(['reporting.staff_only_reports' => false]);
    $this->get($this->url)->assertOk()->assertSee('Google Ads')->assertSee('Connect TikTok Ads');
    $this->staff->assignedWebsites()->detach();
    $this->post($this->url.'/connect')->assertForbidden();
    Http::assertNothingSent();
});

test('single-account grant and idempotent preview through both entry points', function () {
    Http::fakeSequence()->push($this->grant)->push([], 503)->push(tiktokPage([tiktokRow()]))->push(tiktokPage([tiktokRow()]));
    $callback = ($this->callback)();
    $this->get($callback)->assertRedirect($this->url)->assertSessionHasNoErrors();
    $this->get($callback)->assertForbidden();
    $connection = TikTokAdsConnection::sole();
    expect($connection->getRawOriginal('access_token'))->not->toContain('synthetic-grant');
    $this->get($this->url)->assertOk()->assertSee('Fetch report')->assertDontSee('synthetic-grant');
    for ($i = 0; $i < 2; $i++) {
        $this->post($this->url.'/preview', ['from' => $this->dates['from']])->assertRedirect($this->url)->assertSessionHasNoErrors();
        $this->withToken($this->key)->getJson($this->api)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['website_id' => $this->site->id, 'domain' => 'events.test', 'advertiser_id' => $this->account['advertiser_id'], 'currency' => 'GBP', 'timezone' => 'Europe/London', ...$this->dates,
                'rows' => [['date' => '2026-12-16', 'id' => '1', 'name' => 'Same name', 'minor' => 2005, 'clicks' => 4]]]);
    }
    $this->get($this->url)->assertOk()->assertSee('20.05')->assertSee('Same name')->assertDontSee('synthetic-grant');
    expect($connection->fresh()->getRawOriginal('snapshot'))->not->toContain('Same name');
    Http::assertSentCount(4);
    $this->delete($this->url)->assertRedirect();
    $this->getJson($this->api)->assertNotFound();
    expect(TikTokAdsConnection::count())->toBe(0);
});

test('site keys cannot read other sites or override account scope', function () {
    $site = Website::factory()->create();
    $this->staff->assignedWebsites()->attach($site);
    $path = 'services.tiktok_ads.sites.'.$site->id;
    config([$path => ['token_hash' => hash('sha256', str_repeat('y', 42)), 'advertiser_id' => '222'] + $this->account]);
    $this->getJson($this->api)->assertForbidden();
    $this->withToken($this->key)->getJson(route('reporting.tiktok.read', $site))->assertForbidden();
    $this->getJson($this->api.'&advertiser_id=222')->assertUnprocessable();
    config([$path.'.token_hash' => $this->account['token_hash']]);
    $this->getJson($this->api)->assertForbidden();
    config([$path => [], 'services.sitewell_agent.token_hash' => $this->account['token_hash']]);
    $this->getJson($this->api)->assertForbidden();
    config(['services.sitewell_agent.token_hash' => null]);
    $this->site->domains()->update(['ownership_status' => 'pending']);
    $this->getJson($this->api)->assertForbidden();
    Http::assertNothingSent();
});

test('stale grant callbacks and unapproved scopes cannot connect', function () {
    $callback = ($this->callback)();
    $this->travel(11)->minutes();
    $this->get($callback)->assertForbidden();
    $callback = ($this->callback)();
    $this->staff->assignedWebsites()->detach();
    $this->get($callback)->assertNotFound();
    Http::assertNothingSent();
    $this->staff->assignedWebsites()->attach($this->site);
    $sequence = Http::fakeSequence();
    foreach ([['scope' => [42, 43]], ['advertiser_ids' => ['222']], ['access_token' => null]] as $bad) {
        $sequence->push(['code' => 0, 'data' => $bad + $this->grant['data']]);
        $this->get(($this->callback)())->assertSessionHasErrors('tiktok');
    }
    expect(TikTokAdsConnection::count())->toBe(0);
});

test('pagination preserves ids and zero while rejecting partial retries', function () {
    $connection = ($this->connection)();
    $rows = array_map(fn ($id) => tiktokRow($id), range(1, 100));
    Http::fakeSequence()->push(tiktokPage($rows, 1, 101))->push(tiktokPage([tiktokRow(101, ['clicks' => '0', 'spend' => '0.00'])], 2, 101))
        ->push(tiktokPage($rows, 1, 101))->push(tiktokPage([tiktokRow(1)], 2, 101));
    $this->actingAs($this->staff)->post($this->url.'/preview', $this->dates)->assertSessionHasNoErrors();
    $report = $connection->fresh()->snapshot;
    expect($report['rows'])->toHaveCount(101);
    expect(collect($report['rows'])->firstWhere('id', '101'))->toMatchArray(['clicks' => 0, 'minor' => 0]);
    $this->post($this->url.'/preview', $this->dates)->assertSessionHasErrors('tiktok');
    expect($connection->fresh()->snapshot)->toBe($report);
    Http::assertSent(function ($request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET' && str_starts_with($request->url(), TikTokAdsClient::ENDPOINT.'?') && $request->hasHeader('Access-Token', 'synthetic-grant')
            && $query['page'] === '2' && json_decode($query['advertiser_ids'], true) === [$this->account['advertiser_id']]
            && json_decode($query['filtering'], true) === [['field_name' => 'campaign_status', 'filter_type' => 'IN', 'filter_values' => ['STATUS_ALL']]]
            && json_decode($query['dimensions'], true) === ['campaign_id', 'stat_time_day'] && ! str_contains($query['metrics'], 'engagements');
    });
});

test('unverified ranges, open dates, provider errors and invalid metrics never publish', function () {
    $connection = ($this->connection)();
    $this->actingAs($this->staff);
    foreach ([['from' => '2026-12-15'], ['to' => '2026-12-17']] as $change) {
        $this->post($this->url.'/preview', $change + $this->dates)->assertSessionHasErrors('tiktok');
    }
    Http::assertNothingSent();
    $sequence = Http::fakeSequence()->push(['code' => 123])->push([], 302, ['Location' => 'https://example.invalid/'])->push(tiktokPage([tiktokRow()], 1, 101));
    foreach ([['currency' => 'EUR'], ['timezone' => 'Europe/Paris'], ['advertiser_id' => '3'], ['spend' => '1.234'], ['clicks' => '<5'], ['clicks' => null]] as $change) {
        $sequence->push(tiktokPage([tiktokRow(1, $change)]));
    }
    for ($i = 0; $i < 9; $i++) {
        $this->post($this->url.'/preview', $this->dates)->assertSessionHasErrors('tiktok');
    }
    Http::assertSentCount(9);
    expect($connection->fresh()->snapshot)->toBeNull();
});

test('rechecked site membership and account binding gate historical reports', function () {
    ($this->connection)();
    $path = 'services.tiktok_ads.sites.'.$this->site->id;
    config([$path.'.range_verified' => true]);
    Http::fakeSequence()->push(tiktokPage([tiktokRow()]));
    $this->actingAs($this->staff)->post($this->url.'/preview', ['from' => '2026-11-18'] + $this->dates)->assertSessionHasNoErrors();
    $url = str_replace('from=2026-12-16', 'from=2026-11-18', $this->api);
    $this->withToken($this->key)->getJson($url)->assertOk()->assertJsonCount(1, 'rows');
    $this->getJson($this->api)->assertNotFound();
    config([$path.'.range_verified' => false]);
    $this->getJson($url)->assertNotFound();
    config([$path.'.range_verified' => true]);
    $this->staff->assignedWebsites()->detach();
    $this->getJson($url)->assertNotFound();
    $this->staff->assignedWebsites()->attach($this->site);
    config([$path.'.advertiser_id' => '222']);
    $this->getJson($url)->assertNotFound();
    $this->get($this->url)->assertSee('Account details changed')->assertDontSee('Same name');
    $this->post($this->url.'/preview', $this->dates)->assertStatus(409);
    $this->delete($this->url)->assertRedirect();
    Http::assertSentCount(1);
});

test('Google Ads remains available in the full workspace without any TikTok config', function () {
    config(['services.tiktok_ads.sites' => [], 'reporting.staff_only_reports' => false, 'services.google_ads.client_id' => 'test-client', 'services.google_ads.client_secret' => 'test-secret']);
    $this->actingAs($this->staff)->get($this->url)->assertForbidden();
    $this->get(route('admin.google-ads.index', $this->site))->assertOk()->assertSee('Google Ads')->assertDontSee('TikTok Ads');
    $response = $this->get(route('admin.google-ads.connect', $this->site))->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('https://accounts.google.com/')->toContain('adwords')->not->toContain('business-api.tiktok.com');
    Http::assertNothingSent();
});

test('setup mode shows only the official callback to the assigned operator and denies every grant action', function () {
    $path = 'services.tiktok_ads.sites.'.$this->site->id;
    config([$path => ['domain' => 'events.test', 'setup_only' => true], 'services.tiktok_ads.secret' => null]);
    $this->actingAs($this->staff)->get($this->url)->assertOk()->assertSee('Set up reporting')
        ->assertSee('https://sitewell-tiktok.test/admin/tiktok-ads/callback')->assertDontSee('Connect TikTok Ads')->assertDontSee('Fetch report')
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex');
    $this->actingAs($this->site->owner)->get($this->url)->assertForbidden();
    $other = User::factory()->create(['role' => User::ROLE_ADMIN, 'admin_site_access' => 'all']);
    $this->actingAs($other)->get($this->url)->assertForbidden();
    $this->actingAs($this->staff);
    config([$path => ['setup_only' => true] + $this->account, 'services.tiktok_ads.secret' => 'synthetic-secret']);
    $this->post($this->url.'/connect')->assertForbidden();
    $this->post($this->url.'/preview', $this->dates)->assertForbidden();
    $this->delete($this->url)->assertForbidden();
    $this->withToken($this->key)->getJson($this->api)->assertForbidden();
    $this->site->domains()->update(['ownership_status' => 'pending']);
    $this->get($this->url)->assertForbidden();
    Http::assertNothingSent();
});

test('scope inspection reports only numeric IDs for the expected advertiser and never connects', function () {
    config(['services.tiktok_ads.report_scope_id' => 'inspect']);
    $this->actingAs($this->staff)->get($this->url)->assertOk()->assertSee('Check reporting access');
    $sequence = Http::fakeSequence();
    foreach ([['scope' => [42]], ['scope' => [42, 73]], ['scope' => ['synthetic-grant']], ['advertiser_ids' => ['222']]] as $i => $change) {
        $sequence->push(['code' => 0, 'data' => $change + $this->grant['data']]);
        $callback = ($this->callback)();
        $response = $this->get($callback)->assertRedirect($this->url);
        if ($i >= 2) {
            $response->assertSessionHasErrors('tiktok');
        }
        $page = $this->get($this->url)->assertDontSee('synthetic-grant')->assertDontSee('synthetic-code');
        if ($i < 2) {
            $page->assertSee('Scope IDs for this advertiser are '.implode(', ', $change['scope']).'. No token saved.');
        } else {
            $page->assertDontSee('Scope IDs for');
        }
        expect(TikTokAdsConnection::count())->toBe(0);
        $this->get($callback)->assertForbidden();
    }
    $this->withToken($this->key)->getJson($this->api)->assertNotFound();
});

test('fixed GMT aligns with London only when every reporting boundary matches', function () {
    $connection = ($this->connection)();
    $this->actingAs($this->staff);
    $gmt = tiktokRow(1, ['timezone' => 'Etc/GMT']);
    $sequence = Http::fakeSequence()->push(tiktokPage([$gmt]))->push(tiktokPage([$gmt, tiktokRow(2)]));
    $this->post($this->url.'/preview', $this->dates)->assertSessionHasNoErrors();
    $saved = $connection->fresh()->snapshot;
    expect($saved['timezone'])->toBe('Europe/London');
    $this->post($this->url.'/preview', $this->dates)->assertSessionHasErrors('tiktok');
    foreach (['2026-03-29', '2026-08-01', '2026-10-25'] as $date) {
        $gmt['dimensions']['stat_time_day'] = $date;
        $sequence->push(tiktokPage([$gmt]));
        $this->post($this->url.'/preview', ['from' => $date])->assertSessionHasErrors('tiktok');
    }
    expect($connection->fresh()->snapshot)->toBe($saved);
});

test('daily controls require explicit activation, site key and one recent closed date', function () {
    $url = str_replace('/tiktok?', '/daily/tiktok?', $this->api);
    $this->getJson($url)->assertForbidden();
    $this->withToken($this->key)->getJson($url)->assertForbidden();
    config(['services.tiktok_ads.sites.'.$this->site->id => $this->account + ['range_verified' => true, 'daily_enabled' => true]]);
    $this->getJson(str_replace('/websites/'.$this->site->id.'/', '/websites/0/', $url))->assertForbidden();
    $this->getJson(str_replace('2026-12-16', '2026-12-17', $url))->assertUnprocessable();
    $this->getJson(str_replace('2026-12-16', '2026-12-01', $url))->assertUnprocessable();
    $this->getJson($url.'&customer=123')->assertUnprocessable();
    $this->getJson(str_replace('/daily/tiktok', '/daily/google', $url))->assertForbidden();
    Http::assertNothingSent();
    ($this->connection)();
    $control = tiktokRow();
    $control['dimensions']['advertiser_id'] = $this->account['advertiser_id'];
    $bad = $control;
    $bad['metrics']['clicks'] = '5';
    Http::fakeSequence()->push(tiktokPage([tiktokRow()]))->push(tiktokPage([$control]))->push(tiktokPage([tiktokRow()]))->push(tiktokPage([$bad]));
    $this->getJson($url)->assertOk()->assertJsonPath('metric', 'platform_destination')->assertJsonPath('clicks', 4)
        ->assertJsonPath('cost_micros', 20050000)->assertDontSee('Same name')->assertDontSee('synthetic-grant');
    $this->getJson($url)->assertStatus(503);
    expect(TikTokAdsConnection::sole()->snapshot)->toBeNull();
});

test('daily Google checks the pinned customer and excludes non-website and foreign destinations', function () {
    $url = str_replace('/tiktok?', '/daily/google?', $this->api);
    $id = '1234567890';
    $path = 'services.tiktok_ads.sites.'.$this->site->id;
    config([$path => $this->account + ['range_verified' => true, 'daily_enabled' => true, 'daily_google_customer' => $id],
        'services.google_ads.api_url' => 'https://googleads.test/v25']);
    $this->withToken($this->key)->getJson($url)->assertNotFound();
    GoogleAdsConnection::factory()->create(['website_id' => $this->site->id, 'customer_id' => $id, 'currency_code' => 'GBP', 'connected_by' => $this->staff->id]);
    $base = ['customer' => ['id' => $id, 'currencyCode' => 'GBP', 'timeZone' => 'Europe/London'], 'segments' => ['date' => '2026-12-16']];
    $customer = $base + ['metrics' => ['clicks' => '8', 'costMicros' => '3400000']];
    $campaign = $customer + ['campaign' => ['id' => '3']];
    $page = $base + ['campaign' => ['id' => '3'], 'metrics' => ['clicks' => '3']];
    $rows = [$page + ['landingPageView' => ['unexpandedFinalUrl' => 'https://events.test/?private=sample']], $page + ['landingPageView' => ['unexpandedFinalUrl' => 'https://events.test.invalid']]];
    $seq = Http::fakeSequence();
    foreach (['8', '7'] as $value) {
        $campaign['metrics']['clicks'] = $value;
        $seq->push([['results' => [$customer]]])->push([['results' => [$campaign]]])->push([['results' => $rows]]);
    }
    $this->getJson($url)->assertOk()->assertJsonPath('metric', 'verified_website')->assertJsonPath('clicks', 3)
        ->assertJsonPath('cost_micros', 3400000)->assertDontSee('private=sample');
    $this->getJson($url)->assertStatus(503);
    Http::assertSentCount(6);
});
