<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReadTikTokReportRequest;
use App\Models\TikTokAdsConnection;
use App\Models\User;
use App\Models\Website;
use Illuminate\Http\JsonResponse;

class TikTokReportController extends Controller
{
    public function __invoke(ReadTikTokReportRequest $request, string $website): JsonResponse
    {
        abort_if($request->except(['from', 'to']), 422);
        $user = User::query()->find(config('services.tiktok_ads.operator_id'));
        abort_unless($user?->isAdmin(), 403);
        $site = Website::query()->accessibleTo($user)->findOrFail($website);
        $account = TikTokAdsConnection::account($user, $site);
        $report = TikTokAdsConnection::current($site, $account)?->snapshot;
        abort_unless($report && $report['website_id'] === $site->id && $report['domain'] === $account['domain']
            && $report['advertiser_id'] === $account['advertiser_id'] && $report['currency'] === $account['currency']
            && $report['timezone'] === $account['timezone']
            && $report['from'] === $request->validated('from') && $report['to'] === $request->validated('to')
            && ($report['from'] === $report['to'] || ($account['range_verified'] ?? false) === true), 404);

        return response()->json($report, 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
