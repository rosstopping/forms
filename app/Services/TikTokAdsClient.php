<?php

namespace App\Services;

use App\Models\TikTokAdsConnection;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Single-advertiser read only. Never use a tracking token or infer a mapping from a display name. */
final class TikTokAdsClient
{
    public const ENDPOINT = 'https://business-api.tiktok.com/open_api/v2.0/report/integrated/get/';

    private const PAGE_SIZE = 100;

    private function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw new RuntimeException($message);
        }
    }

    private function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,24}\z/', $value);
    }

    private function number(mixed $value): int
    {
        $this->check(is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value), 'Invalid integer or suppressed metric.');

        return (int) $value;
    }

    private function minor(mixed $value): int
    {
        $this->check(is_string($value) && preg_match('/\A([0-9]{1,8})(?:\.([0-9]{1,2})0*)?\z/', $value, $parts), 'Missing spend or unsupported precision.');

        return ((int) $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public function exchange(#[\SensitiveParameter] string $code, string $advertiser): string
    {
        $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->post('https://business-api.tiktok.com/open_api/v2.0/oauth2/access_token/', [
                'app_id' => (string) config('services.tiktok_ads.app_id'), 'secret' => config('services.tiktok_ads.secret'),
                'auth_code' => $code, 'return_advertiser_ids' => true, 'is_long_term' => true,
            ]);
        $data = $response->json('data');
        $token = $data['access_token'] ?? null;
        $this->check($response->ok() && $response->json('code') === 0 && ($data['advertiser_ids'] ?? null) === [$advertiser]
            && is_string($token) && preg_match('/\A[!-~]+\z/', $token), 'Unexpected TikTok grant.');
        $expected = config('services.tiktok_ads.report_scope_id');
        $scopes = $data['scope'] ?? null;
        if ($expected === 'inspect') {
            // The portal displays permission names. Only report the corresponding numeric IDs to the operator.
            $this->check(is_array($scopes) && array_is_list($scopes) && count($scopes) > 0 && count($scopes) <= 24
                && ! array_filter($scopes, fn ($scope) => ! is_int($scope) || $scope <= 0), 'Invalid scope response.');
            throw new TikTokScopeReview(implode(', ', $scopes));
        }
        $this->check((int) $expected > 0 && $scopes === [(int) $expected], 'Unexpected TikTok grant.');

        return $token;
    }

    public function fetch(TikTokAdsConnection $connection, array $binding, string $from, string $to): array
    {
        $token = $connection->access_token;
        $account = $connection->advertiser_id;
        $zone = $binding['timezone'];
        $currency = $binding['currency'];
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, $zone);
        $this->check($account === $binding['advertiser_id'] && $connection->binding === $binding['binding']
            && $start && $end && $start->toDateString() === $from && $end->toDateString() === $to
            && $start <= $end && $end < $start->addDays(30) && $end < CarbonImmutable::today($zone)
            && ($from === $to || ($binding['range_verified'] ?? false) === true), 'Check closed dates and first-day reconciliation.');
        // The API can report fixed GMT for a London account. Compare every midnight,
        // including the exclusive end. Never treat a summer or transition day as GMT.
        $allowGmt = $zone === 'Europe/London';
        for ($day = $start; $allowGmt && $day <= $end->addDay(); $day = $day->addDay()) {
            $allowGmt = $day->getOffset() === 0;
        }
        $reportedZone = null;
        $rows = [];
        $total = null;
        for ($page = 1; ; $page++) {
            // Use the documented GET example with JSON-encoded arrays. No redirects or write fallback.
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(25)
                ->retry(2, 250, fn (?\Throwable $e) => $e instanceof ConnectionException ||
                    ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)), throw: false)
                ->withHeaders(['Access-Token' => $token])->get(self::ENDPOINT, [
                    'advertiser_ids' => json_encode([$account], JSON_THROW_ON_ERROR),
                    'dimensions' => json_encode(['campaign_id', 'stat_time_day'], JSON_THROW_ON_ERROR),
                    'metrics' => json_encode(['advertiser_id', 'timezone', 'currency', 'campaign_name', 'spend', 'clicks'], JSON_THROW_ON_ERROR),
                    // Retain spend on deleted campaigns in historical comparisons.
                    'filtering' => json_encode([['field_name' => 'campaign_status', 'filter_type' => 'IN', 'filter_values' => ['STATUS_ALL']]], JSON_THROW_ON_ERROR),
                    'start_date' => $from, 'end_date' => $to, 'query_in_utc0' => 'false',
                    'page' => $page, 'page_size' => self::PAGE_SIZE,
                ]);
            $this->check($response->ok() && $response->json('code') === 0, 'Reporting request failed.');
            $info = $response->json('data.page_info');
            $list = $response->json('data.list');
            $total ??= $info['total_number'] ?? null;
            $this->check(is_int($total) && $total > 0 && $total < 20000 && ($info['total_number'] ?? null) === $total
                && ($info['page'] ?? null) === $page && ($info['page_size'] ?? null) === self::PAGE_SIZE
                && ($info['total_page'] ?? null) === (int) ceil($total / self::PAGE_SIZE)
                && is_array($list) && array_is_list($list) && count($list) === min(self::PAGE_SIZE, $total - count($rows)),
                'Incomplete or inconsistent report pagination.');
            foreach ($list as $row) {
                $d = $row['dimensions'] ?? [];
                $m = $row['metrics'] ?? [];
                $reportedZone ??= $m['timezone'] ?? null;
                $this->check(($m['timezone'] ?? null) === $reportedZone
                    && ($reportedZone === $zone || ($allowGmt && $reportedZone === 'Etc/GMT')), 'Incompatible reporting day boundaries.');
                $id = $d['campaign_id'] ?? null;
                $date = $d['stat_time_day'] ?? null;
                $name = $m['campaign_name'] ?? null;
                $this->check($this->id($id) && is_string($date) && $date >= $from && $date <= $to
                    && preg_match('/\A\d{4}-\d\d-\d\d\z/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) substr($date, 0, 4))
                    && ($m['advertiser_id'] ?? null) === $account && ($m['currency'] ?? null) === $currency
                    && is_string($name) && trim($name) !== '' && mb_strlen($name) <= 512 && ! isset($rows["$date/$id"]),
                    'Unexpected advertiser, dimension, currency, time zone or duplicate campaign day.');
                $clicks = $this->number($m['clicks'] ?? null);
                $this->check($clicks <= 999999999, 'Invalid clicks.');
                $minor = $this->minor($m['spend'] ?? null);

                $rows["$date/$id"] = compact('date', 'id', 'name', 'minor', 'clicks');
            }
            if ($page === $info['total_page']) {
                break;
            }
        }
        ksort($rows);

        return ['website_id' => $connection->website_id, 'domain' => $binding['domain'], 'advertiser_id' => $account, 'timezone' => $zone, 'currency' => $currency,
            'from' => $from, 'to' => $to, 'rows' => array_values($rows)];
    }
}
