<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReadTikTokReportRequest;
use App\Models\GoogleAdsConnection;
use App\Models\TikTokAdsConnection;
use App\Models\User;
use App\Models\Website;
use App\Services\GoogleAdsClient;
use App\Services\TikTokAdsClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Throwable;

final class DailyAdReportController extends Controller
{
    public function __invoke(ReadTikTokReportRequest $request, string $website, string $provider, GoogleAdsClient $google, TikTokAdsClient $tiktok): JsonResponse
    {
        $day = $request->validated('from');
        abort_if($request->except(['from', 'to']) || $day !== $request->validated('to'), 422);
        $owner = User::find(config('services.tiktok_ads.operator_id'));
        abort_unless($owner?->isAdmin(), 403);
        $site = Website::query()->accessibleTo($owner)->findOrFail($website);
        $binding = TikTokAdsConnection::account($owner, $site);
        abort_unless(($binding['daily_enabled'] ?? false) === true && ($binding['range_verified'] ?? false) === true, 403);
        $today = CarbonImmutable::today($binding['timezone']);
        abort_unless($day < $today->toDateString() && $day >= $today->subDays(7)->toDateString(), 422);

        if ($provider === 'google') {
            $account = $binding['daily_google_customer'] ?? null;
            abort_unless(is_string($account) && preg_match('/^[1-9][0-9]{9}$/D', $account), 403);
            $connection = GoogleAdsConnection::query()->where('website_id', $site->id)->where('customer_id', $account)
                ->where('currency_code', $binding['currency'])->firstOrFail();
        } else {
            $account = $binding['advertiser_id'];
            $connection = TikTokAdsConnection::current($site, $binding);
            abort_unless($connection, 404);
        }

        $keys = $provider === 'google' ? ['website_id', 'connected_by', 'customer_id', 'currency_code'] : ['website_id', 'connected_by', 'advertiser_id', 'binding'];
        $original = $connection->only($keys);
        try {
            $data = $provider === 'google'
                ? $google->dailyWebsiteReport($connection, $binding, $day)
                : $tiktok->dailyDestinationReport($connection, $binding, $day);
        } catch (Throwable) {
            return response()->json(['error' => 'Daily report unavailable'], 503, ['Cache-Control' => 'private, no-store']);
        }

        abort_unless($connection->fresh()?->only($keys) === $original, 409);

        return response()->json([
            'website_id' => $site->id, 'domain' => $binding['domain'], 'provider' => $provider, 'account' => $account,
            'date' => $day, 'currency' => $binding['currency'], 'timezone' => $binding['timezone'],
        ] + $data, 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
