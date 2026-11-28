<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class CompetitorPageFetcher
{
    public function __construct(private WebsiteCrawler $crawler) {}

    /** @return array<string, mixed> */
    public function fetch(string $url, string $domain, bool $includeLinks = false): array
    {
        $originalUrl = $url;
        [$url, $response] = $this->allowedResponse($url, $domain);
        if (! $response->successful() || ! Str::contains(strtolower($response->header('Content-Type') ?? ''), ['text/html', 'application/xhtml+xml'])) {
            throw new RuntimeException('The page did not return HTML.');
        }
        $html = $this->body($response, 1048576);
        $analysis = $this->crawler->analyseHtml($html, $url);
        if (! $includeLinks) {
            unset($analysis['discovered_links']);
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $types = [];
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode($script->textContent, true);
            if (is_array($data)) {
                array_walk_recursive($data, function (mixed $value, string|int $key) use (&$types): void {
                    if ($key === '@type' && is_string($value)) {
                        $types[] = Str::limit($value, 100, '');
                    }
                });
            }
        }
        foreach ($xpath->query('//script|//style|//nav|//footer|//header|//noscript') as $node) {
            $node->parentNode?->removeChild($node);
        }
        $headings = [];
        foreach ($xpath->query('//h1|//h2|//h3') as $heading) {
            $headings[] = ['level' => $heading->nodeName, 'text' => Str::limit(trim($heading->textContent), 250, '')];
        }
        $main = $xpath->query('//main|//article')->item(0) ?? $xpath->query('//body')->item(0);
        $content = preg_replace('/\s+/u', ' ', $main?->textContent ?? '') ?? '';

        $passages = [];
        if ($main && $includeLinks) {
            $heading = null;
            $length = 0;
            foreach ($xpath->query('.//h1|.//h2|.//h3|.//p|.//li[not(.//p or .//li)]|.//dd[not(.//p)]', $main) as $element) {
                $text = Str::squish($element->textContent);
                if (in_array($element->nodeName, ['h1', 'h2', 'h3'], true)) {
                    $heading = Str::limit($text, 250, '');
                } elseif (mb_strlen($text) >= 12) {
                    $passages[] = ['heading' => $heading, 'text' => Str::limit($text, 700, '')];
                    $length += mb_strlen($text);
                    if (count($passages) >= 90 || $length >= 16000) {
                        break;
                    }
                }
            }
        }

        return [...$analysis, 'passages' => $passages, 'requested_url' => $originalUrl, 'final_url' => $url, 'headings' => array_slice($headings, 0, 40), 'main_content' => Str::limit(trim($content), 12000, ''), 'structured_data_types' => array_values(array_unique($types))];
    }

    /** @return array{url: string, status: string, text?: string} */
    public function llmsFile(string $domain): array
    {
        $url = 'https://'.$domain.'/llms.txt';
        try {
            [$url, $response] = $this->allowedResponse($url, $domain, microtime(true) + 12);
            if (in_array($response->status(), [404, 410], true)) {
                return ['url' => $url, 'status' => 'missing'];
            }
            if (! $response->successful()) {
                return ['url' => $url, 'status' => 'unavailable'];
            }
            $type = strtolower(trim(explode(';', $response->header('Content-Type') ?? '')[0]));
            $text = $this->body($response, 262144);
            if (! in_array($type, ['', 'text/plain', 'text/markdown', 'text/x-markdown', 'application/octet-stream'], true)
                || ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")
                || preg_match('/<(?:!doctype\s+html|html|body|head)\b/i', $text)) {
                return ['url' => $url, 'status' => 'invalid'];
            }

            return ['url' => $url, 'status' => 'found', 'text' => $text];
        } catch (RuntimeException|InvalidArgumentException|ConnectionException) {
            return ['url' => $url, 'status' => 'unavailable'];
        }
    }

    /** @return array{string, Response} */
    private function allowedResponse(string $url, string $domain, ?float $deadline = null): array
    {
        $seen = [];
        for ($redirect = 0; $redirect <= 5; $redirect++) {
            $host = $this->validateUrl($url, $domain);
            if (isset($seen[$url])) {
                throw new RuntimeException('Redirect loop.');
            }
            $seen[$url] = true;
            $origin = parse_url($url, PHP_URL_SCHEME).'://'.$host;
            $robotsUrl = $origin.'/robots.txt';
            $robots = $this->request($robotsUrl, $domain, $deadline);
            for ($hop = 0; $hop < 2 && $robots->redirect() && $robots->header('Location'); $hop++) {
                $robotsUrl = (string) UriResolver::resolve(new Uri($robotsUrl), new Uri($robots->header('Location')));
                $robots = $this->request($robotsUrl, $domain, $deadline);
            }
            if ($robots->status() !== 404 && (! $robots->successful() || ! $this->robotsAllow($this->body($robots, 128000), $url))) {
                throw new RuntimeException('Crawling is restricted or robots.txt is unavailable.');
            }
            $response = $this->request($url, $domain, $deadline);
            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $location = $response->header('Location');
                if (! $location) {
                    throw new RuntimeException('Redirect has no destination.');
                }
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));

                continue;
            }

            return [$url, $response];
        }
        throw new RuntimeException('Too many redirects.');
    }

    /** @return array<int, string> */
    public function sitemapLinks(string $websiteUrl, string $domain, int $limit = 60): array
    {
        $origin = parse_url($websiteUrl, PHP_URL_SCHEME).'://'.parse_url($websiteUrl, PHP_URL_HOST);
        $limit = min(250, max(1, $limit));
        $pending = [$origin.'/sitemap.xml'];
        $links = [];
        for ($reads = 0; $pending !== [] && $reads < 3; $reads++) {
            $url = array_shift($pending);
            $response = $this->request($url, $domain);
            if (! $response->successful()) {
                continue;
            }
            $xml = $this->body($response, 256000);
            if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                continue;
            }
            $document = new DOMDocument;
            $previous = libxml_use_internal_errors(true);
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (! $loaded) {
                continue;
            }
            $xpath = new DOMXPath($document);
            foreach ($xpath->query('//*[local-name()="loc"]') as $node) {
                $link = trim($node->textContent);
                try {
                    $this->validateUrl($link, $domain);
                } catch (RuntimeException) {
                    continue;
                }
                if ($document->documentElement?->localName === 'sitemapindex') {
                    $pending = array_slice(array_values(array_unique([...$pending, $link])), 0, 2);
                } elseif (count($links) < $limit) {
                    $links[] = $link;
                }
            }
        }

        return array_values(array_unique($links));
    }

    protected function validateUrl(string $url, string $domain): string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (preg_match('/[\\\\\x00-\x20\x7f]/', $url) || ! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || ! in_array($host, [$domain, 'www.'.$domain], true)) {
            throw new RuntimeException('The URL is outside the competitor domain.');
        }

        return $host;
    }

    /** @return array<int, string> */
    protected function addresses(string $host): array
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = array_values(array_filter(array_map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null, $records ?: [])));
        if ($addresses === []) {
            throw new RuntimeException('Domain does not resolve.');
        }
        foreach ($addresses as $address) {
            if (! app(PhpSecurityChecker::class)->isPublicAddress($address)) {
                throw new RuntimeException('Private or reserved addresses are prohibited.');
            }
        }

        return $addresses;
    }

    private function request(string $url, string $domain, ?float $deadline = null): Response
    {
        $host = $this->validateUrl($url, $domain);
        $addresses = $this->addresses($host);
        $address = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];
        $port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;

        $timeout = $deadline === null ? 8 : min(8, $deadline - microtime(true));
        if ($timeout <= 0.01) {
            throw new RuntimeException('Directory check timed out.');
        }

        return Http::withUserAgent('SitewellCompetitorBot')->accept('text/html,text/plain')->connectTimeout(min(3, $timeout))->timeout($timeout)
            ->setHandler(new CurlHandler)
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions([
                'allow_redirects' => false, 'proxy' => '', 'decode_content' => false,
                'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$address]],
                'progress' => static function (int $total, int $received): void {
                    if (max($total, $received) > 1048576) {
                        throw new RuntimeException('Response is too large.');
                    }
                },
            ])->get($url);
    }

    private function body(Response $response, int $limit): string
    {
        if ((int) $response->header('Content-Length') > $limit) {
            throw new RuntimeException('Response is too large.');
        }
        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        while (! $stream->eof() && strlen($body) <= $limit) {
            $body .= $stream->read(min(8192, $limit + 1 - strlen($body)));
        }
        $stream->close();
        if (strlen($body) > $limit) {
            throw new RuntimeException('Response is too large.');
        }

        return $body;
    }

    private function robotsAllow(string $robots, string $url): bool
    {
        $groups = [];
        $agents = [];
        $rules = [];
        foreach (explode("\n", $robots."\nUser-agent: end") as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = array_map('trim', explode(':', $line, 2));
            $name = strtolower($name);
            if ($name === 'user-agent') {
                if ($rules !== []) {
                    $groups[] = [$agents, $rules];
                    $agents = [];
                    $rules = [];
                }
                $agents[] = strtolower($value);
            } elseif (in_array($name, ['allow', 'disallow'], true) && $agents !== [] && $value !== '') {
                $rules[] = [$name, $value];
            }
        }
        $specific = collect($groups)->contains(fn (array $group): bool => in_array('sitewellcompetitorbot', $group[0], true));
        $path = (parse_url($url, PHP_URL_PATH) ?: '/').(parse_url($url, PHP_URL_QUERY) ? '?'.parse_url($url, PHP_URL_QUERY) : '');
        $matched = [];
        foreach ($groups as [$agents, $rules]) {
            if (! in_array($specific ? 'sitewellcompetitorbot' : '*', $agents, true)) {
                continue;
            }
            foreach ($rules as [$name, $pattern]) {
                $regex = str_replace(['\\*', '\\$'], ['.*', '$'], preg_quote($pattern, '~'));
                if (preg_match('~^'.$regex.'~', $path)) {
                    $matched[] = ['length' => strlen($pattern), 'allow' => $name === 'allow'];
                }
            }
        }
        usort($matched, fn (array $a, array $b): int => [$b['length'], $b['allow']] <=> [$a['length'], $a['allow']]);

        return $matched[0]['allow'] ?? true;
    }
}
