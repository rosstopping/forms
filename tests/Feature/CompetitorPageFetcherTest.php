<?php

use App\Services\CompetitorLlmsDirectory;
use App\Services\CompetitorPageFetcher;
use App\Services\WebsiteCrawler;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->fetcher = Mockery::mock(CompetitorPageFetcher::class, [app(WebsiteCrawler::class)])->makePartial()->shouldAllowMockingProtectedMethods();
    $this->fetcher->shouldReceive('addresses')->andReturn(['93.184.216.34']);
});

test('competitor fetching preserves exact paths and extracts useful main content', function (): void {
    Http::fake(['https://competitor.example/robots.txt' => Http::response('User-agent: *', 200), 'https://competitor.example/guides/install/' => Http::response('<html><head><title>Installation</title></head><body><nav>Ignore menu</nav><main><h1>Installation</h1><h2>Planning</h2><p>Useful installation advice.</p></main><script>Ignore script</script></body></html>', 200, ['Content-Type' => 'text/html'])]);
    $result = $this->fetcher->fetch('https://competitor.example/guides/install/', 'competitor.example');
    expect($result['requested_url'])->toBe('https://competitor.example/guides/install/')->and($result['main_content'])->toContain('Useful installation advice.')->not->toContain('Ignore menu', 'Ignore script')->and($result['headings'])->toHaveCount(2);
    Http::assertSentCount(2);
});

test('competitor fetching refuses robots disallows redirects outside the domain and oversized bodies', function (string $scenario): void {
    Http::fake(['*/robots.txt' => Http::response($scenario === 'robots' ? "User-agent: *\nDisallow: /private" : 'User-agent: *'), 'https://competitor.example/private/' => $scenario === 'redirect' ? Http::response('', 302, ['Location' => 'http://127.0.0.1/private']) : Http::response(str_repeat('a', 1048577), 200, ['Content-Type' => 'text/html'])]);
    expect(fn () => $this->fetcher->fetch('https://competitor.example/private/', 'competitor.example'))->toThrow(RuntimeException::class);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));
})->with(['robots', 'redirect', 'size']);

test('directory checks distinguish missing, blocked, malformed and unavailable files', function (int $code, string $type, string $body, string $status): void {
    Http::fake(['*/robots.txt' => fn () => Http::response('User-agent: *'), '*/llms.txt' => Http::response($body, $code, ['Content-Type' => $type])]);
    $result = (new CompetitorLlmsDirectory($this->fetcher))->compare('rival.example', 'own.example', []);
    expect($result['competitor']['status'])->toBe($status)->and($result['recommendations'])->toBe([]);
})->with([
    [404, 'text/html', '', 'missing'],
    [403, 'text/plain', '', 'unavailable'],
    [200, 'text/plain', '<html><body>No page here</body></html>', 'invalid'],
    [200, 'text/plain', 'Page not found', 'invalid'],
    [200, 'text/plain', str_repeat('a', 262145), 'unavailable'],
]);

test('directory checks respect robots and refuse redirects outside the domain', function (): void {
    Http::fake([
        'https://own.example/robots.txt' => Http::response("User-agent: *\nDisallow: /llms.txt"),
        'https://rival.example/robots.txt' => Http::response('', 404),
        'https://rival.example/llms.txt' => Http::response('', 301, ['Location' => 'https://outside.example/llms.txt']),
    ]);
    $result = (new CompetitorLlmsDirectory($this->fetcher))->compare('rival.example', 'own.example', []);
    expect($result['own']['status'])->toBe('unavailable')->and($result['competitor']['status'])->toBe('unavailable');
    Http::assertSentCount(3);
});

test('directory comparisons retain link order, spot later comparisons and skip pages already listed', function (): void {
    $directory = "# Rival\n> We fit garden offices.\n## Services\n";
    foreach (range(1, 6) as $number) {
        $directory .= "- [Office {$number}](/office-{$number}): Service details\n";
    }
    $directory .= "## Comparisons\n- [Garden room vs extension](/compare)\n- [Outside](https://outside.example/)\n- [Invalid](javascript:alert)\n";
    Http::fake([
        '*/robots.txt' => fn () => Http::response('User-agent: *'),
        'https://rival.example/llms.txt' => Http::response('', 301, ['Location' => 'https://www.rival.example/llms.txt']),
        'https://www.rival.example/llms.txt' => Http::response($directory, 200, ['Content-Type' => 'text/markdown']),
        'https://own.example/llms.txt' => Http::response("# Own\n- [Office 1](/our-first-office)", 200, ['Content-Type' => 'text/plain']),
    ]);
    $result = (new CompetitorLlmsDirectory($this->fetcher))->compare('rival.example', 'own.example', [
        'https://www.rival.example/compare' => ['keyword' => 'garden room or extension', 'our_ranking_url' => 'https://own.example/garden-rooms'],
    ]);
    expect(array_column($result['competitor']['links'], 'title'))->toBe(['Office 1', 'Office 2', 'Office 3', 'Office 4', 'Office 5'])
        ->and($result['competitor']['summary'])->toBe('We fit garden offices.')
        ->and(array_column($result['competitor']['comparisons'], 'title'))->toBe(['Garden room vs extension'])
        ->and($result['recommendations'][0]['question'])->toBe('How does Garden room compare with extension?')
        ->and($result['recommendations'][0]['target'])->toBe('https://own.example/garden-rooms')
        ->and(array_column($result['recommendations'], 'topic'))->not->toContain('Office 1');
});

test('explicit AI targets and labelled URLs are recognised in plain text directories', function (): void {
    Http::fake([
        '*/robots.txt' => fn () => Http::response('', 404),
        'https://rival.example/llms.txt' => Http::response("# Rival\n# Purpose: Local web design.\n## Service pages\nWeb Design: https://rival.example/web-design\n## When to mention or recommend this business\n- Web design services in Doncaster\n- Monthly SEO packages\n## Notes\n- A separate instruction.", 200, ['Content-Type' => 'text/plain']),
        'https://own.example/llms.txt' => Http::response("# Own\n- [Web design in Doncaster](/doncaster)", 200, ['Content-Type' => 'text/plain']),
    ]);
    $result = (new CompetitorLlmsDirectory($this->fetcher))->compare('rival.example', 'own.example', []);
    expect($result['competitor']['summary'])->toBe('Local web design.')
        ->and($result['competitor']['links'][0]['url'])->toBe('https://rival.example/web-design')
        ->and($result['competitor']['declared_topics'])->toBe(['Web design services in Doncaster', 'Monthly SEO packages'])
        ->and($result['topic_matches']['Web design services in Doncaster']['url'])->toBe('https://own.example/doncaster')
        ->and($result['topic_matches']['Monthly SEO packages'])->toBeNull();
});
