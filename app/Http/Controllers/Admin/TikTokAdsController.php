<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TikTokAdsConnection;
use App\Models\Website;
use App\Services\TikTokAdsClient;
use App\Services\TikTokScopeReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Throwable;

class TikTokAdsController extends Controller
{
    private function callbackUrl(): string
    {
        $callback = rtrim(config('app.url'), '/').route('admin.reporting.tiktok.callback', [], false);
        abort_unless(str_starts_with($callback, 'https://'), 403);

        return $callback;
    }

    private function page(array $data): Response
    {
        return response()->view('admin.reporting.tiktok', $data)
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer');
    }

    public function index(Request $request, Website $website): Response
    {
        if ((TikTokAdsConnection::settings($request->user(), $website)['setup_only'] ?? false) === true) {
            return $this->page(['website' => $website, 'callback' => $this->callbackUrl()]);
        }

        $account = TikTokAdsConnection::account($request->user(), $website);
        $connection = TikTokAdsConnection::current($website, $account);
        $snapshot = $connection?->snapshot;
        $stale = ! $connection && TikTokAdsConnection::query()->where('website_id', $website->id)->exists();
        $rangeEnabled = ($account['range_verified'] ?? false) === true;
        $period = $coverage = null;
        if ($snapshot) {
            $start = CarbonImmutable::parse($snapshot['from'], $account['timezone']);
            $end = CarbonImmutable::parse($snapshot['to'], $account['timezone']);
            $period = $start->format('j M Y').($start->eq($end) ? '' : ' to '.$end->format('j M Y'));
            $days = count(array_unique(array_column($snapshot['rows'], 'date')));
            $required = 1 + (int) $start->diffInDays($end);
            $coverage = $days.' of '.$required.' '.Str::plural('day', $required).' reported';
        }
        $yesterday = now($account['timezone'])->subDay()->toDateString();

        return $this->page(compact('website', 'account', 'connection', 'snapshot', 'yesterday', 'stale', 'rangeEnabled', 'period', 'coverage'));
    }

    public function connect(Request $request, Website $website): RedirectResponse
    {
        $account = TikTokAdsConnection::account($request->user(), $website);
        abort_if(TikTokAdsConnection::query()->where('website_id', $website->id)->exists(), 409);
        $state = Str::random(64);
        $request->session()->put('tiktok_grant', ['site' => $website->id, 'binding' => $account['binding'], 'state' => $state, 'expires' => now()->addMinutes(10)->timestamp]);

        return redirect()->away('https://business-api.tiktok.com/portal/auth?'.http_build_query([
            'app_id' => config('services.tiktok_ads.app_id'), 'redirect_uri' => $this->callbackUrl(), 'state' => $state,
        ]))->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function callback(Request $request, TikTokAdsClient $client): RedirectResponse
    {
        $grant = $request->session()->pull('tiktok_grant');
        $state = $request->query('state');
        $code = $request->query('auth_code');
        abort_unless($grant && is_string($state) && hash_equals($grant['state'], $state) && now()->timestamp < $grant['expires']
            && is_string($code) && filled($code) && strlen($code) <= 2048, 403);
        $website = Website::query()->accessibleTo($request->user())->findOrFail($grant['site']);
        $account = TikTokAdsConnection::account($request->user(), $website);
        abort_unless(hash_equals($grant['binding'], $account['binding']), 403);
        $redirect = to_route('admin.reporting.tiktok.index', $website)->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'private, no-store');
        try {
            $token = $client->exchange($code, $account['advertiser_id']);
            TikTokAdsConnection::query()->create(['website_id' => $website->id, 'connected_by' => $request->user()->id,
                'binding' => $account['binding'], 'advertiser_id' => $account['advertiser_id'], 'access_token' => $token]);
        } catch (TikTokScopeReview $review) {
            return $redirect->with('tiktok_scope_'.$account['binding'], $review->getMessage());
        } catch (Throwable) {
            return $redirect->withErrors(['tiktok' => 'Could not verify a reporting-only grant for this advertiser. Check the app permissions and account.']);
        }

        return $redirect;
    }

    public function preview(Request $request, Website $website, TikTokAdsClient $client): RedirectResponse
    {
        $account = TikTokAdsConnection::account($request->user(), $website);
        $connection = TikTokAdsConnection::current($website, $account);
        abort_unless($connection, 409);
        if (! $request->has('to') && ($account['range_verified'] ?? false) !== true) {
            $request->merge(['to' => $request->input('from')]);
        }
        $dates = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $redirect = to_route('admin.reporting.tiktok.index', $website);
        try {
            $connection->snapshot = $client->fetch($connection, $account, $dates['from'], $dates['to']);
        } catch (Throwable) {
            return $redirect->withErrors(['tiktok' => 'Report unavailable or invalid. Check the dates and grant. The last saved report is unchanged.']);
        }
        // Never resurrect a disconnected account or overwrite another preview fetched concurrently.
        $saved = TikTokAdsConnection::query()->whereKey($connection->id)->where('revision', $connection->revision)
            ->update(['snapshot' => $connection->getAttributes()['snapshot'], 'revision' => $connection->revision + 1]);
        abort_unless($saved === 1, 409);

        return $redirect;
    }

    public function disconnect(Request $request, Website $website): RedirectResponse
    {
        TikTokAdsConnection::account($request->user(), $website);
        $request->session()->forget('tiktok_grant');
        TikTokAdsConnection::query()->where('website_id', $website->id)->delete();

        return to_route('admin.reporting.tiktok.index', $website);
    }
}
