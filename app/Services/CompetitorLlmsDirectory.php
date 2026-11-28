<?php

namespace App\Services;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CompetitorLlmsDirectory
{
    public function __construct(private CompetitorPageFetcher $fetcher) {}

    /** @param array<string, array{keyword: string, our_ranking_url: ?string}> $rankings Sampled terms keyed by competitor page URL. */
    public function compare(string $competitor, string $own, array $rankings): array
    {
        $rival = $this->read($competitor);
        $site = $this->read($own);
        $ownPages = collect($site['links'])->keyBy(fn (array $page): string => Str::lower($page['title']));
        $topicMatches = [];
        foreach ($rival['declared_topics'] as $topic) {
            $topicMatches[$topic] = $this->matchingPage($topic, $site['links']);
        }
        $ownPaths = array_column($site['links'], 'url');
        $recommendations = [];
        $sample = collect($rival['links']);
        $comparisons = $sample->where('comparison', true);
        $ranked = $sample->filter(fn (array $page): bool => isset($rankings[$page['url']]));
        foreach ($comparisons->concat($ranked)->concat($sample)->unique('url') as $page) {
            if ($page['url'] === 'https://'.$competitor.'/' || preg_match('/^(?:home(?:page)?|contact(?: us)?|privacy(?: policy)?|terms(?: of (?:use|service))?|about(?: us)?|thank you(?: [0-9]+)?|xml sitemap)(?:\s*\|.*)?$/i', $page['title'])) {
                continue;
            }
            $ownEntry = $ownPages->get(Str::lower($page['title']));
            $ranking = $rankings[$page['url']] ?? [];
            $target = ! empty($ranking['our_ranking_url']) ? $this->pageUrl('https://'.$own, $ranking['our_ranking_url'], $own) : null;
            $target ??= $ownEntry['url'] ?? null;
            if ($target && in_array($target, $ownPaths, true)) {
                continue;
            }
            $recommendations[] = ['question' => $this->buyerQuestion($page['title']), 'topic' => $page['title'], 'source' => $page['url'], 'target' => $target, 'keyword' => $ranking['keyword'] ?? null];
            if (count($recommendations) === 3) {
                break;
            }
        }

        $rival['comparisons'] = $comparisons->take(5)->values()->all();
        $rival['links'] = $sample->take(5)->values()->all();
        $site['links'] = array_slice($site['links'], 0, 5);

        return ['competitor' => $rival, 'own' => $site, 'recommendations' => $recommendations, 'topic_matches' => $topicMatches];
    }

    /** @param list<array<string, mixed>> $pages */
    private function matchingPage(string $topic, array $pages): ?array
    {
        $terms = $this->topicWords($topic);
        $best = null;
        $bestScore = 0.0;
        foreach ($pages as $page) {
            $words = $this->topicWords($page['title']);
            $shared = count(array_intersect($terms, $words));
            $score = $shared / max(1, count(array_unique([...$terms, ...$words])));
            if ($shared >= 2 && $score >= 0.5 && $score > $bestScore) {
                $best = ['title' => $page['title'], 'url' => $page['url']];
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @return list<string> */
    private function topicWords(string $value): array
    {
        $words = preg_split('/[^\pL\pN]+/u', Str::lower($value), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_diff(array_unique($words), ['a', 'an', 'and', 'are', 'at', 'by', 'for', 'in', 'of', 'on', 'or', 'the', 'to', 'with', 'service', 'services']));
    }

    private function buyerQuestion(string $title): ?string
    {
        if (str_ends_with($title, '?')) {
            return $title;
        }
        if (preg_match('/^(.+?)\s+(?:vs\.?|versus)\s+(.+)$/iu', $title, $sides)) {
            return 'How does '.$sides[1].' compare with '.$sides[2].'?';
        }
        if (preg_match('/^(?:best\s+)?alternatives to (.+)$/iu', $title, $subject)) {
            return 'What are the alternatives to '.$subject[1].'?';
        }

        return null;
    }

    private function read(string $domain): array
    {
        $file = $this->fetcher->llmsFile($domain);
        $result = ['url' => $file['url'], 'status' => $file['status'], 'summary' => '', 'links' => [], 'declared_topics' => []];
        if ($file['status'] !== 'found') {
            return $result;
        }
        $section = '';
        $hasTitle = false;
        $seen = [];
        foreach (preg_split('/\R/u', $file['text']) as $line) {
            $line = trim(Str::chopStart($line, "\xEF\xBB\xBF"));
            if (preg_match('/^#?\s*Purpose:\s*(.+)$/iu', $line, $match) && $result['summary'] === '') {
                $result['summary'] = Str::limit($match[1], 350);
            } elseif (preg_match('/^#\s+(.+)$/u', $line)) {
                $hasTitle = true;
            } elseif (preg_match('/^#{2,6}\s+(.+)$/u', $line, $match)) {
                $section = Str::limit($match[1], 120);
            } elseif (str_starts_with($line, '>') && $result['summary'] === '') {
                $result['summary'] = Str::limit(trim(substr($line, 1)), 350);
            } elseif ($page = $this->listedPage($line, $file['url'], $domain, $section)) {
                if (! isset($seen[$page['url']])) {
                    $seen[$page['url']] = true;
                    $result['links'][] = $page;
                }
            } elseif (count($result['declared_topics']) < 8
                && preg_match('/\b(?:when to (?:mention|recommend|cite)|target (?:queries|keywords|prompts)|preferred (?:queries|prompts)|questions (?:we answer|to ask))\b/iu', $section)
                && preg_match('/^[-*+]\s+(.+)$/u', $line, $match)) {
                $result['declared_topics'][] = Str::limit(trim($match[1]), 180);
            }
        }
        if (! $hasTitle && $result['links'] === [] && $result['summary'] === '') {
            $result['status'] = 'invalid';
        }

        return $result;
    }

    private function listedPage(string $line, string $base, string $domain, string $section): ?array
    {
        if (preg_match('~^(?:[-*+]\s+|\d+[.)]\s+)?\[([^\]]+)\]\(<?([^\s)>]+)>?\)(.*)$~u', $line, $match)) {
            $note = Str::limit(preg_replace('/^[\s:–-]+/u', '', $match[3]), 220);
        } elseif (preg_match('~^(?:[-*+]\s+)?([^:\n]{1,160}):\s*(https?://\S+)$~iu', $line, $match)) {
            $note = '';
        } else {
            return null;
        }
        $url = $this->pageUrl($base, $match[2], $domain);
        if ($url === null) {
            return null;
        }
        $title = Str::limit(str_replace(['\\-', '\\|'], ['-', '|'], trim($match[1])), 160);
        $comparison = (bool) preg_match('~\b(vs|versus|compar(?:e|ing|isons?)|alternatives?)\b~iu', implode(' ', [$section, $title, $note, parse_url($url, PHP_URL_PATH)]));

        return compact('title', 'url', 'section', 'note', 'comparison');
    }

    private function pageUrl(string $base, string $href, string $domain): ?string
    {
        try {
            $url = UriResolver::resolve(new Uri($base), new Uri($href));
        } catch (InvalidArgumentException) {
            return null;
        }
        if (! in_array($url->getScheme(), ['http', 'https'], true) || $url->getUserInfo() !== '' || $url->getPort() !== null
            || ! in_array($url->getHost(), [$domain, 'www.'.$domain], true) || strlen((string) $url) > 2048) {
            return null;
        }

        return (string) $url->withFragment('');
    }
}
