<?php

namespace App\Services;

use App\Ai\Agents\AuditPageComparison;
use App\Models\WebsiteAudit;
use App\Services\DataForSEO\DomainIntersectionService;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PublicCompetitorResearch
{
    public const TERM_LIMIT = 25;

    public const PAGE_PAIR_LIMIT = 3;

    public function __construct(private DomainIntersectionService $rankings, private CompetitorPageFetcher $fetcher, private CompetitorDomain $domains) {}

    public function compare(WebsiteAudit $audit, string $competitor, ?array $previous = null): array
    {
        $own = $this->domains->normalize($audit->domain);
        $location = (int) data_get($audit->insights, 'seo.location_code', config('services.dataforseo.location_code', 2826));
        $language = (string) data_get($audit->insights, 'seo.language_code', config('services.dataforseo.language_code', 'en'));
        $samples = $previous['samples'] ?? [];
        $unavailable = [];
        foreach (['shared', 'missing'] as $kind) {
            if (isset($samples[$kind])) {
                continue;
            }
            try {
                $key = 'public-audit-term-comparison:v1:'.hash('sha256', implode('|', [$own, $competitor, $location, $language, $kind]));
                $samples[$kind] = Cache::remember($key, now()->addDays(7), fn (): array => $this->sample($competitor, $own, $location, $language, $kind));
            } catch (Throwable $exception) {
                report($exception);
                $unavailable[] = $kind;
            }
        }

        $candidates = collect($samples['shared']['terms'] ?? [])->filter(fn (array $term): bool => $term['competitor']['position'] < $term['own']['position'])
            ->concat($samples['missing']['terms'] ?? [])
            ->reject(fn (array $term): bool => $term['intent'] === 'navigational' || ! $term['competitor']['url'])
            ->unique(fn (array $term): string => $term['competitor']['url'].'|'.($term['own']['url'] ?? ''))
            ->take(self::PAGE_PAIR_LIMIT)->values();
        $pages = [];
        $cases = [];
        $inventory = $candidates->isEmpty() ? [] : $this->inventory($audit, $own);
        foreach ($candidates as $term) {
            foreach ([[$term['competitor']['url'], $competitor], [$term['own']['url'] ?? null, $own]] as [$url, $domain]) {
                if ($url && ! array_key_exists($url, $pages)) {
                    $pages[$url] = $this->page($url, $domain);
                }
            }
            $ownUrl = $this->target($term, $inventory, $own, $pages);
            $ranked = $term['own']['url'] ?? null;
            $targetCheck = null;
            if ($ownUrl && $ranked && $ownUrl !== $ranked) {
                $linked = collect($pages[$ranked]['internal_urls'] ?? [])->contains(fn (string $url): bool => rtrim($url, '/') === rtrim($ownUrl, '/'));
                $targetCheck = $linked
                    ? 'The ranking page already links to the dedicated page.'
                    : 'The sampled links on the ranking page did not include the dedicated page.';
            }
            $related = collect($samples['shared']['terms'] ?? [])->concat($samples['missing']['terms'] ?? [])
                ->filter(fn (array $row): bool => $row['competitor']['url'] === $term['competitor']['url'] && $row['term'] !== $term['term'])
                ->pluck('term')->unique()->take(8)->values()->all();
            $cases[] = ['term' => $term, 'own_url' => $ownUrl, 'target_check' => $targetCheck, 'related' => $related, 'findings' => [], 'signals' => $this->signals($term, $pages)];
        }

        $contentStatus = $this->compareContent($cases, $pages, Str::limit((string) data_get($audit->insights, 'business_context'), 1800));
        foreach ($cases as &$case) {
            $case['prompt'] = $this->prompt($case);
        }
        unset($case);
        foreach ($pages as &$page) {
            if ($page !== null) {
                unset($page['excerpt'], $page['passages'], $page['internal_urls']);
            }
        }
        unset($page);

        $rankings = collect($samples['shared']['terms'] ?? [])->concat($samples['missing']['terms'] ?? [])
            ->unique('competitor.url')->mapWithKeys(fn (array $term): array => [($term['competitor']['url'] ?? '') => [
                'keyword' => $term['term'], 'our_ranking_url' => $term['own']['url'] ?? null,
            ]])->all();
        $directory = app(CompetitorLlmsDirectory::class)->compare($competitor, $own, $rankings);

        return ['edit_version' => 1, 'llms_comparison' => $directory, ...compact('location', 'language', 'samples', 'unavailable', 'pages', 'cases', 'contentStatus')];
    }

    private function sample(string $competitor, string $own, int $location, string $language, string $kind): array
    {
        $shared = $kind === 'shared';
        $response = $this->rankings->compare($competitor, $own, $location, $language, $shared, self::TERM_LIMIT);
        $items = data_get($response->results, '0.items');
        if ($items === null && data_get($response->results, '0.total_count') === 0) {
            $items = [];
        }
        if (! is_array($items)) {
            throw new RuntimeException('Ranking sample unavailable.');
        }

        $terms = [];
        foreach (array_slice($items, 0, self::TERM_LIMIT) as $item) {
            $name = data_get($item, 'keyword_data.keyword');
            $first = $this->ranking($item['first_domain_serp_element'] ?? [], $competitor);
            $second = $this->ranking($item['second_domain_serp_element'] ?? [], $own);
            if (! is_string($name) || trim($name) === '' || ! $first || ($shared && ! $second) || (! $shared && $second)) {
                throw new RuntimeException('Incomplete domain comparison row.');
            }
            $terms[] = [
                'term' => $name, 'competitor' => $first, 'own' => $second,
                'intent' => data_get($item, 'keyword_data.search_intent_info.main_intent'),
                'volume' => data_get($item, 'keyword_data.keyword_info.search_volume'),
                'search_date' => data_get($item, 'keyword_data.serp_info.last_updated_time'),
            ];
        }

        return ['terms' => $terms, 'retrieved' => now()->toDateString(), 'cost_usd' => $response->cost];
    }

    private function ranking(array $element, string $domain): ?array
    {
        if ((int) ($element['rank_group'] ?? 0) < 1) {
            return null;
        }
        $url = (string) ($element['url'] ?? '');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $validUrl = ! preg_match('/[\\\\\x00-\x20\x7f]/', $url) && filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_PASS) && ! parse_url($url, PHP_URL_PORT)
            && ($host === $domain || str_ends_with($host, '.'.$domain));

        return [
            'position' => (int) $element['rank_group'], 'url' => $validUrl ? $url : null,
            'referring_domains' => data_get($element, 'backlinks_info.referring_domains'),
            'backlinks' => data_get($element, 'backlinks_info.backlinks'),
            'links_updated' => data_get($element, 'backlinks_info.time_update'),
        ];
    }

    private function inventory(WebsiteAudit $audit, string $domain): array
    {
        $inventory = [];
        try {
            $urls = Cache::remember('public-audit-target-sitemap:v1:'.$domain, now()->addDay(),
                fn (): array => $this->fetcher->sitemapLinks($audit->website_url, $domain, 250));
            $inventory = array_fill_keys($urls, '');
        } catch (Throwable $exception) {
            report($exception);
        }
        foreach (data_get($audit->insights, 'service_pages.result.pages', []) as $page) {
            if (! empty($page['url'])) {
                $inventory[$page['url']] = $page['title'] ?? '';
            }
        }

        return $inventory;
    }

    private function words(string $text): array
    {
        return array_unique(preg_split('/[^\pL\pN]+/u', Str::lower($text), -1, PREG_SPLIT_NO_EMPTY));
    }

    private function target(array $term, array $inventory, string $domain, array &$pages): ?string
    {
        $ranked = $term['own']['url'] ?? null;
        $words = $this->words($term['term']);
        $terms = array_diff($words, ['a', 'an', 'the', 'in', 'for', 'and', 'of', 'near', 'me', 'agency', 'agencies', 'company', 'companies', 'service', 'services']);
        if ($terms === []) {
            return $ranked;
        }
        $covers = fn (string $text): bool => array_diff($terms, $this->words($text)) === [];
        $commercial = in_array($term['intent'], ['commercial', 'transactional'], true);
        $score = function (string $url, string $title, string $heading = '') use ($covers, $commercial): int {
            $path = trim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
            $score = 3 * (int) $covers(basename($path)) + 2 * (int) $covers($title) + 2 * (int) $covers($heading);
            if ($commercial && preg_match('~(?:^|/)(?:blog|news|guides?|resources|insights|case-studies)(?:/|$)~i', $path)) {
                return 0;
            }

            return $score;
        };
        $current = $pages[$ranked ?? ''] ?? [];
        $best = $ranked;
        $bestScore = $ranked ? $score($ranked, $current['title'] ?? '', $current['headings'][0] ?? '') : 0;
        if ($bestScore === 7) {
            return $ranked;
        }
        $shortlist = [];
        foreach ($inventory as $url => $title) {
            if (rtrim($url, '/') === rtrim($ranked ?? '', '/') || ! in_array(parse_url($url, PHP_URL_HOST), [$domain, 'www.'.$domain], true)) {
                continue;
            }
            $priority = $score($url, $title);
            if ($priority > 0) {
                $shortlist[$url] = $priority;
            }
        }
        arsort($shortlist);
        foreach (array_keys(array_slice($shortlist, 0, 3, true)) as $url) {
            if (! array_key_exists($url, $pages)) {
                $pages[$url] = $this->page($url, $domain);
            }
            $page = $pages[$url];
            if (! $page || ($page['is_indexable'] ?? null) !== true) {
                continue;
            }
            $final = $page['final_url'] ?? $url;
            try {
                $canonical = (string) UriResolver::resolve(new Uri($final), new Uri($page['canonical_url'] ?? ''));
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (rtrim($canonical, '/') !== rtrim($final, '/') || rtrim($url, '/') !== rtrim($final, '/')) {
                continue;
            }
            $title = $page['title'];
            $heading = $page['headings'][0] ?? '';
            $verified = $score($url, $title, $heading);
            if ($verified > $bestScore && ($covers($title) || $covers($heading))) {
                $best = $url;
                $bestScore = $verified;
            }
        }

        return $best;
    }

    private function page(string $url, string $domain): ?array
    {
        try {
            return Cache::remember('public-audit-comparison-page:v4:'.hash('sha256', $domain.'|'.$url), now()->addDays(7), function () use ($url, $domain): array {
                $analysis = $this->fetcher->fetch($url, $domain, true);
                $internal = collect($analysis['discovered_links'] ?? [])->filter(fn (string $href): bool => in_array(strtolower((string) parse_url($href, PHP_URL_HOST)), [$domain, 'www.'.$domain], true));

                return [
                    ...Arr::only($analysis, ['final_url', 'is_indexable', 'canonical_url', 'word_count']),
                    'internal_links_count' => $internal->unique()->count(),
                    'internal_urls' => $internal->unique()->take(250)->values()->all(),
                    'title' => Str::limit((string) ($analysis['title'] ?? ''), 240),
                    'description' => Str::limit((string) ($analysis['meta_description'] ?? ''), 350),
                    'headings' => collect($analysis['headings'] ?? [])->take(40)->pluck('text')->all(),
                    'schema' => array_slice($analysis['structured_data_types'] ?? [], 0, 10),
                    'passages' => $analysis['passages'] ?? [],
                    'excerpt' => Str::limit((string) ($analysis['main_content'] ?? ''), 12000, ''),
                    'checked' => now()->toDateString(),
                ];
            });
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function signals(array $term, array $pages): array
    {
        $first = $term['competitor'];
        $second = $term['own'];
        $signals = [];
        if ($second === null) {
            $signals[] = 'Only the competitor appeared in this search sample. Check your existing pages for this topic before deciding where it belongs.';
        } else {
            $signals[] = 'The competitor ranked '.($second['position'] - $first['position']).' places ahead in the organic results.';
            $links = $first['referring_domains'];
            $ours = $second['referring_domains'];
            if (is_numeric($links) && is_numeric($ours) && $links > $ours) {
                $signals[] = "The competitor page had links from {$links} domains and yours had {$ours}. Relevant links may help explain part of the difference. The counts alone can’t establish their quality.";
            }
            $ownPage = $pages[$second['url']] ?? null;
            if (($ownPage['is_indexable'] ?? null) === false) {
                $signals[] = 'Your fetched HTML contains an indexing restriction. Check the current directive and whether this page is intended to appear in search.';
            }
            $otherPage = $pages[$first['url']] ?? null;
            if ($ownPage && $otherPage && $ownPage['title'] === '' && $otherPage['title'] !== '') {
                $signals[] = 'Your HTML had no page title. The competitor supplied one. A descriptive title can help search engines interpret your page.';
            }
        }

        $otherPage = $pages[$first['url']] ?? null;
        if ($otherPage && Str::contains($otherPage['title'], $term['term'], ignoreCase: true)) {
            $signals[] = 'The competitor uses the search phrase in its page title, “'.$otherPage['title'].'”. This makes the subject explicit to someone choosing a result.';
        }

        return $signals;
    }

    private function compareContent(array &$cases, array $pages, string $businessContext): string
    {
        $contexts = [];
        foreach ($cases as $index => $case) {
            $term = $case['term'];
            $first = $pages[$term['competitor']['url']] ?? null;
            $second = $pages[$case['own_url'] ?? ''] ?? null;
            if (! empty($first['passages']) && ! empty($second['passages'])) {
                $contexts[$index] = ['case_id' => $index, 'query' => $term['term'], 'intent' => $term['intent'],
                    'competitor' => $first['passages'], 'own' => $second['passages'], 'own_text' => $second['excerpt']];
            }
        }
        if ($contexts === []) {
            return 'insufficient';
        }
        try {
            $answer = (new AuditPageComparison)->prompt(json_encode(['business_context' => $businessContext, 'cases' => array_values($contexts)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), timeout: 40);
            foreach (array_slice($answer['findings'] ?? [], 0, 6) as $finding) {
                $context = $contexts[$finding['case_id'] ?? -1] ?? null;
                if (! $context || $cases[$context['case_id']]['findings'] !== []) {
                    continue;
                }
                $rival = $context['competitor'][$finding['competitor_index'] ?? -1] ?? null;
                $anchor = $context['own'][$finding['anchor_index'] ?? -1] ?? null;
                $basis = $context['own'][$finding['basis_index'] ?? -1] ?? null;
                if (! $rival || ! $anchor || ! $basis || ! filled($anchor['heading'])
                    || ! filled($finding['gap'] ?? null) || ! filled($finding['draft'] ?? null)
                    || Str::contains($context['own_text'], $finding['draft'], ignoreCase: true)) {
                    continue;
                }
                $cases[$context['case_id']]['findings'][] = [
                    'gap' => $finding['gap'], 'draft' => $finding['draft'], 'heading' => $anchor['heading'],
                    'competitor_quote' => $rival['text'], 'basis_quote' => $basis['text'],
                    'own_quote' => $anchor['text'],
                ];
            }
        } catch (Throwable $exception) {
            report($exception);

            return 'unavailable';
        }

        return 'completed';
    }

    private function prompt(array $case): ?string
    {
        $finding = $case['findings'][0] ?? null;
        if (! $case['own_url'] || ! $finding) {
            return null;
        }

        return "Edit {$case['own_url']} for “{$case['term']['term']}”.\n\n"
            ."Under “{$finding['heading']}”, insert the following sentence after the paragraph containing “{$finding['own_quote']}”.\n\n"
            ."“{$finding['draft']}”";
    }
}
