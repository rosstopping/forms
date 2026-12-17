<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReadTikTokReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $sites = config('services.tiktok_ads.sites');
        $hash = $sites[$this->route('website')]['token_hash'] ?? null;
        $token = $this->bearerToken();

        return is_string($token) && strlen($token) >= 32 && is_string($hash) && hash_equals($hash, hash('sha256', $token))
            && $hash !== config('services.sitewell_agent.token_hash')
            && count(array_filter($sites, fn ($site) => ($site['token_hash'] ?? null) === $hash)) === 1;
    }

    public function rules(): array
    {
        return ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']];
    }
}
