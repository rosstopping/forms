<?php

use App\Ai\Agents\AuditPageComparison;
use App\Jobs\CompareAuditCompetitor;
use App\Mail\WebsiteAuditReport;
use App\Models\AuditCompetitorComparison;
use App\Models\User;
use App\Models\WebsiteAudit;
use App\Services\CompetitorLlmsDirectory;
use App\Services\CompetitorPageFetcher;
use App\Services\PublicCompetitorResearch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->mock(CompetitorLlmsDirectory::class)->shouldReceive('compare')->andReturn([]);
    config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test']);
    $this->audit = WebsiteAudit::factory()->create([
        'website_url' => 'https://studio.example', 'domain' => 'studio.example', 'status' => 'completed',
        'created_at' => now()->subMinutes(10), 'report_requested_at' => now(), 'email' => 'visitor@example.org',
        'insights' => [],
    ]);
    $this->postUrl = route('marketing.website-audits.competitors', $this->audit);
    $this->report = route('marketing.website-audits.show', $this->audit);
    $this->unlock = ['marketing.website_audit_review_ids.'.$this->audit->public_id => true];
});

function auditComparisonRow(string $name, ?int $ownRank): array
{
    return [
        'keyword_data' => ['keyword' => $name, 'keyword_info' => ['search_volume' => 210],
            'search_intent_info' => ['main_intent' => 'commercial']],
        'first_domain_serp_element' => ['rank_group' => 3, 'url' => 'https://rival.example/classes', 'backlinks_info' => ['referring_domains' => 12]],
        'second_domain_serp_element' => $ownRank ? ['rank_group' => $ownRank, 'url' => 'https://studio.example/classes', 'backlinks_info' => ['referring_domains' => 3]] : null,
    ];
}

function auditComparisonResponse(array $items): array
{
    return ['status_code' => 20000, 'tasks' => [['id' => 'sample', 'status_code' => 20000, 'cost' => .01,
        'result' => [['items' => $items, 'total_count' => count($items)]]]]];
}

test('only an unlocked visitor can initiate bounded comparison work', function (): void {
    Queue::fake();
    $this->get($this->report)->assertOk()->assertDontSee('Compare websites');
    $this->post($this->postUrl, ['competitor' => 'rival.example'])->assertForbidden();
    $this->get(URL::temporarySignedRoute('marketing.website-audits.full', now()->addHour(), $this->audit))
        ->assertOk()->assertDontSee('Compare websites');
    Queue::assertNothingPushed();

    $this->withSession($this->unlock)->get($this->report)->assertSee('Compare websites');
    foreach (['http://127.0.0.1', 'https://www.studio.example/path', 'https://name:pw@rival.example'] as $address) {
        $this->post($this->postUrl, ['competitor' => $address])->assertSessionHasErrors('competitor');
    }
    $this->post($this->postUrl, ['competitor' => 'https://WWW.RIVAL.EXAMPLE/classes'])->assertRedirect($this->report.'#compare-a-competitor');
    $this->post($this->postUrl, ['competitor' => 'rival.example'])->assertRedirect();
    $this->get($this->report)->assertSee('Checking rankings')->assertSee('rival.example');
    $this->get(route('marketing.website-audits.status', $this->audit))->assertJsonPath('comparison_states', ['queued']);
    Queue::assertPushed(CompareAuditCompetitor::class, 1);
    Http::assertNothingSent();
});

test('audit ownership expiry and the per-report domain allowance apply to mutations', function (): void {
    Queue::fake();
    $other = WebsiteAudit::factory()->create(['status' => 'completed', 'created_at' => now()->subHour(), 'report_requested_at' => now()]);
    $this->withSession($this->unlock)->post(route('marketing.website-audits.competitors', $other), ['competitor' => 'other.example'])->assertForbidden();
    foreach (['one', 'two', 'three'] as $name) {
        $this->post($this->postUrl, ['competitor' => $name.'.example'])->assertRedirect();
    }
    $this->post($this->postUrl, ['competitor' => 'four.example'])->assertSessionHasErrors('competitor');
    $this->audit->update(['expires_at' => now()->subMinute()]);
    $this->post($this->postUrl, ['competitor' => 'one.example'])->assertForbidden();
    Queue::assertPushed(CompareAuditCompetitor::class, 3);
});

test('public reports contain the gap and only the owner admin report contains the implementation prompt', function (): void {
    Queue::fake();
    Http::fake(['*domain_intersection/live' => fn ($request) => Http::response(auditComparisonResponse($request[0]['intersections']
        ? [auditComparisonRow('dance classes', 12), auditComparisonRow('classes near me', 2)]
        : [auditComparisonRow('beginner classes', null)]))]);
    $this->app->forgetInstance(CompetitorLlmsDirectory::class);
    $fetcher = $this->mock(CompetitorPageFetcher::class);
    $fetcher->shouldReceive('llmsFile')->twice()->andReturnUsing(fn (string $domain): array => [
        'url' => 'https://'.$domain.'/llms.txt', 'status' => 'found',
        'text' => $domain === 'rival.example' ? "# Rival\n## Classes\n- [Group or private dance lessons?](/classes)" : '# Studio',
    ]);
    $fetcher->shouldReceive('sitemapLinks')->once()->andReturn([]);
    $fetcher->shouldReceive('fetch')->twice()->andReturnUsing(fn ($url, $domain) => [
        'title' => 'Dance classes', 'main_content' => $domain === 'rival.example' ? 'Classes include a first session for beginners.' : 'Our timetable lists weekly sessions.',
        'passages' => [['heading' => 'Class timetable', 'text' => $domain === 'rival.example' ? 'Classes include a first session for beginners.' : 'Our timetable lists weekly sessions.']],
        'headings' => [['text' => 'Class timetable']], 'canonical_url' => $url, 'is_indexable' => true,
        'discovered_links' => ['https://'.$domain.'/about', 'https://someone.example/foo'],
    ]);
    $finding = ['case_id' => 0, 'competitor_index' => 0, 'anchor_index' => 0, 'basis_index' => 0,
        'gap' => 'The timetable leaves the first booking step unclear.', 'draft' => 'Choose your first weekly session from the timetable.'];
    AuditPageComparison::fake([['findings' => [[...$finding, 'anchor_index' => 50, 'draft' => 'Unsupported draft'], $finding]]]);

    $this->withSession($this->unlock)->post($this->postUrl, ['competitor' => 'rival.example'])->assertRedirect();
    $comparison = AuditCompetitorComparison::sole();
    $job = new CompareAuditCompetitor($comparison->id, 1);
    $job->handle(app(PublicCompetitorResearch::class));
    $job->handle(app(PublicCompetitorResearch::class));
    $result = $comparison->fresh()->result;
    expect($result['cases'])->toHaveCount(2)
        ->and($result['cases'][0]['findings'])->toHaveCount(1)
        ->and($result['cases'][0]['related'])->toContain('classes near me')
        ->and($result['cases'][1]['term']['own'])->toBeNull()
        ->and($result['pages']['https://studio.example/classes']['internal_links_count'])->toBe(1)
        ->and($result['pages']['https://studio.example/classes'])->not->toHaveKey('excerpt');
    expect($result['llms_comparison']['recommendations'][0])
        ->toMatchArray(['topic' => 'Group or private dance lessons?', 'target' => 'https://studio.example/classes', 'keyword' => 'dance classes']);
    $prompt = $result['cases'][0]['prompt'];
    expect($prompt)->toContain('https://studio.example/classes', 'Class timetable', $finding['draft'])
        ->not->toContain('Unsupported draft');
    $share = URL::temporarySignedRoute('marketing.website-audits.full', now()->addHour(), $this->audit);
    $email = (new WebsiteAuditReport($this->audit))->content()->with['reportUrl'];
    $private = route('admin.onboarding.audits.show', $this->audit);
    $this->get($private)->assertRedirect(route('login'));
    $assertPublic = function ($response) use ($prompt, $finding) {
        $response->assertOk()->assertSee($finding['gap'])->assertSee('Group or private dance lessons?')->assertDontSee('Copy prompt')
            ->assertDontSee($finding['draft'])->assertDontSee(base64_encode($prompt))->assertDontSee('data-competitor-prompt', false);
        preg_match_all('~data:application/json;base64,([^"]+)~', $response->getContent(), $matches);
        expect($matches[1])->not->toBeEmpty();
        foreach ($matches[1] as $payload) {
            expect(base64_decode($payload))->not->toContain($finding['draft'], '"prompt"', '"draft"');
        }
    };
    $assertPublic($this->get($this->report));
    $this->flushSession();
    $this->get($this->report)->assertDontSee($finding['gap']);
    $this->get(route('marketing.website-audits.status', $this->audit))->assertJsonMissingPath('comparison_states');
    $assertPublic($this->get($share));
    $assertPublic($this->get($email));
    $client = User::factory()->create();
    $this->actingAs($client)->get($private)->assertForbidden();
    $assertPublic($this->get($share));
    $other = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $this->actingAs($other);
    $assertPublic($this->get($private));
    $this->post(route('admin.onboarding.audits.competitors', $this->audit), ['competitor' => 'another.example'])->assertForbidden();
    $owner = User::factory()->create(['email' => 'ross@digizu.co.uk', 'role' => User::ROLE_ADMIN]);
    config(['marketing.audit_owner_id' => $owner->id]);
    $this->actingAs($owner);
    $assertPublic($this->get($share));
    $response = $this->get($private)->assertOk()->assertSee('Private edit prompt')->assertSee($finding['draft'])
        ->assertSee(base64_encode($prompt))->assertDontSee('Unsupported draft');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    Http::assertSentCount(2);
});

test('an unavailable ranking group can be retried while successful samples are preserved', function (): void {
    Queue::fake();
    Http::fakeSequence()->push(auditComparisonResponse([]))->push(['status_code' => 40000])
        ->push(auditComparisonResponse([]));
    $this->withSession($this->unlock)->post($this->postUrl, ['competitor' => 'rival.example']);
    $comparison = AuditCompetitorComparison::sole();
    (new CompareAuditCompetitor($comparison->id, 1))->handle(app(PublicCompetitorResearch::class));
    expect($comparison->fresh()->status)->toBe('partial');
    $this->get($this->report)->assertOk()->assertSee('Retry comparison')->assertSee('No terms returned');
    $this->post($this->postUrl, ['competitor' => 'rival.example']);
    (new CompareAuditCompetitor($comparison->id, 2))->handle(app(PublicCompetitorResearch::class));
    expect($comparison->fresh()->status)->toBe('completed')->and($comparison->fresh()->result['cases'])->toBe([]);
    Http::assertSentCount(3);
});

test('an unreachable candidate is not presented as a verified target', function (): void {
    $this->audit->update(['insights' => ['service_pages' => ['result' => ['pages' => [
        ['title' => 'Beginner classes in town', 'url' => 'https://studio.example/start'],
    ]]]]]);
    Http::fake(['*' => fn ($request) => Http::response(auditComparisonResponse($request[0]['intersections'] ? [] : [auditComparisonRow('beginner classes', null)]))]);
    $fetcher = $this->mock(CompetitorPageFetcher::class);
    $fetcher->shouldReceive('sitemapLinks')->once()->andReturn([]);
    $fetcher->shouldReceive('fetch')->twice()->andThrow(new RuntimeException('Unavailable'));
    $result = app(PublicCompetitorResearch::class)->compare($this->audit, 'rival.example');
    expect($result['cases'][0]['own_url'])->toBeNull()
        ->and($result['cases'][0]['term']['own'])->toBeNull()
        ->and($result['cases'][0]['findings'])->toBe([])
        ->and($result['cases'][0]['prompt'])->toBeNull()
        ->and($result['contentStatus'])->toBe('insufficient');
});

test('the email recipient can start a comparison from a new browser but a read-only share cannot grant that capability', function (): void {
    Queue::fake();
    $share = URL::temporarySignedRoute('marketing.website-audits.full', $this->audit->expires_at, $this->audit);
    $this->get($share.'&compare=1')->assertForbidden();
    $email = (new WebsiteAuditReport($this->audit))->content()->with['reportUrl'];
    $this->get($email)->assertOk()->assertSee('Compare websites');
    $this->post($this->postUrl, ['competitor' => 'rival.example'])->assertRedirect($email.'#compare-a-competitor');
    $this->get($email)->assertOk()->assertSee('Checking rankings');
    Queue::assertPushed(CompareAuditCompetitor::class, 1);
    Http::assertNothingSent();
});

test('competitor-only observations cite the fetched source and cannot invent evidence for the visitor site', function (): void {
    Http::fake(['*' => fn ($request) => Http::response(auditComparisonResponse($request[0]['intersections'] ? [] : [auditComparisonRow('dance classes', null)]))]);
    $fetcher = $this->mock(CompetitorPageFetcher::class);
    $fetcher->shouldReceive('sitemapLinks')->once()->andReturn([]);
    $fetcher->shouldReceive('fetch')->once()->andReturn(['main_content' => 'A trial session lets beginners try the class.']);
    $result = app(PublicCompetitorResearch::class)->compare($this->audit, 'rival.example');
    expect($result['cases'][0]['findings'])->toBe([])
        ->and($result['cases'][0]['prompt'])->toBeNull();

});

test('a dedicated existing page must beat the ranking page and pass the live checks', function (bool $indexable, string $canonical, bool $dedicatedWins): void {
    $candidate = 'https://studio.example/dance-york/';
    Http::fake(['*' => fn ($request) => Http::response(auditComparisonResponse($request[0]['intersections']
        ? [auditComparisonRow('york dance company', 12)] : []))]);
    $fetcher = $this->mock(CompetitorPageFetcher::class);
    $fetcher->shouldReceive('sitemapLinks')->once()->andReturn([$candidate]);
    $fetcher->shouldReceive('fetch')->times(3)->andReturnUsing(fn ($url) => [
        'final_url' => $url, 'title' => $url === $candidate ? 'Dance services in York' : 'Classes',
        'canonical_url' => $url === $candidate ? $canonical : $url,
        'is_indexable' => $url === $candidate ? $indexable : true,
        'discovered_links' => [$candidate],
        'headings' => [['text' => $url === $candidate ? 'Dance in York' : 'Classes']],
    ]);
    $case = app(PublicCompetitorResearch::class)->compare($this->audit, 'rival.example')['cases'][0];
    $observed = 'https://studio.example/classes';
    expect($case['own_url'])->toBe($dedicatedWins ? $candidate : $observed)
        ->and($case['target_check'] !== null)->toBe($dedicatedWins)
        ->and($case['prompt'])->toBeNull()
        ->and($case['term']['own']['url'])->toBe($observed)
        ->and($case['term']['own']['position'])->toBe(12);
})->with([[true, '/dance-york/', true], [false, '/dance-york/', false], [true, '/classes', false]]);

test('legacy prompts stay private and the owner can regenerate them from the admin report', function (): void {
    Queue::fake();
    $legacy = AuditCompetitorComparison::create(['website_audit_id' => $this->audit->id, 'domain' => 'rival.example', 'status' => 'completed', 'attempts' => 1,
        'result' => ['location' => 2826, 'language' => 'en', 'contentStatus' => 'completed', 'samples' => ['shared' => ['retrieved' => '2026-11-27', 'terms' => []]], 'cases' => [
            ['term' => ['term' => 'dance', 'competitor' => ['url' => 'https://rival.example/', 'position' => 1], 'own' => null], 'own_url' => null,
                'signals' => [], 'prompt' => 'Legacy secret directive', 'findings' => [['edit' => 'Old private edit']]],
        ]]]);
    $this->withSession($this->unlock)->get($this->report)->assertOk()->assertDontSee('Legacy secret directive')->assertDontSee('Old private edit');
    $owner = User::factory()->create(['email' => 'ross@digizu.co.uk', 'role' => User::ROLE_ADMIN]);
    config(['marketing.audit_owner_id' => $owner->id]);
    $private = route('admin.onboarding.audits.show', $this->audit);
    $this->actingAs($owner)->get($private)->assertOk()->assertSee('Generate private edits')->assertDontSee('Legacy secret directive');
    $this->post(route('admin.onboarding.audits.competitors', $this->audit), ['competitor' => $legacy->domain])->assertRedirect($private.'#compare-a-competitor');
    Queue::assertPushed(CompareAuditCompetitor::class, 1);
});
