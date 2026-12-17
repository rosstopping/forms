<?php

namespace App\Models;

use Database\Factories\TikTokAdsConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TikTokAdsConnection extends Model
{
    /** @use HasFactory<TikTokAdsConnectionFactory> */
    use HasFactory;

    protected $fillable = ['website_id', 'connected_by', 'advertiser_id', 'binding', 'access_token', 'snapshot'];

    protected $hidden = ['access_token', 'binding', 'snapshot'];

    protected function casts(): array
    {
        return ['access_token' => 'encrypted', 'snapshot' => 'encrypted:array'];
    }

    public static function visible(?User $user, ?Website $site): bool
    {
        return $site && $user?->isAdmin() && (string) $user->id === (string) config('services.tiktok_ads.operator_id')
            && is_array(config('services.tiktok_ads.sites.'.$site->id));
    }

    public static function settings(?User $user, Website $site): array
    {
        abort_unless(self::visible($user, $site) && $site->isManageableBy($user), 403);
        $settings = config('services.tiktok_ads.sites.'.$site->id);
        $domain = $settings['domain'] ?? null;
        abort_unless(is_string($domain) && $domain !== '' && $site->domains()->where('verified_domain', $domain)
            ->where('ownership_status', WebsiteDomain::OWNERSHIP_VERIFIED)->whereNotNull('verified_at')->exists(), 403);

        return $settings;
    }

    public static function account(?User $user, Website $site): array
    {
        $account = self::settings($user, $site);
        abort_unless(($account['setup_only'] ?? false) === false, 403);
        $config = config('services.tiktok_ads');
        $id = $account['advertiser_id'] ?? null;
        $domain = $account['domain'];
        abort_unless(is_string($id) && preg_match('/^[1-9][0-9]{0,24}$/D', $id)
            && count(array_filter($config['sites'], fn ($a) => (string) ($a['advertiser_id'] ?? '') === $id)) === 1
            && in_array($account['currency'] ?? null, ['GBP', 'EUR', 'USD'], true)
            && in_array($account['timezone'] ?? null, timezone_identifiers_list(), true)
            && preg_match('/^[1-9][0-9]*$/D', (string) $config['app_id'])
            && ($config['report_scope_id'] === 'inspect' || preg_match('/^[1-9][0-9]*$/D', (string) $config['report_scope_id']))
            && filled($config['secret']), 403);
        $account['binding'] = hash('sha256', json_encode([$site->id, $user->id, $domain, $id, $account['currency'], $account['timezone'], $config['app_id'], $config['report_scope_id']], JSON_THROW_ON_ERROR));

        return $account;
    }

    public static function current(Website $site, array $account): ?self
    {
        return self::query()->where('website_id', $site->id)->where('connected_by', config('services.tiktok_ads.operator_id'))
            ->where('advertiser_id', $account['advertiser_id'])->where('binding', $account['binding'])->first();
    }
}
