<?php

use App\Jobs\StartContentGeneration;
use App\Models\ContentGeneration;
use App\Models\ContentPlan;
use App\Models\ContentRequest;
use App\Models\GithubUserAuthorization;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteRepository;
use App\Services\ContentSchedule;
use App\Services\CopilotAgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $this->website = Website::factory()->create();
    $this->repository = WebsiteRepository::factory()->for($this->website)->create();
    $this->plan = ContentPlan::factory()->create([
        'website_id' => $this->website->id,
        'created_by' => $this->admin->id,
        'content_engine' => ContentPlan::ENGINE_AMP,
    ]);
});

function retiredAmpGeneration(array $attributes = []): ContentGeneration
{
    return ContentGeneration::factory()->create([
        'content_plan_id' => test()->plan->id,
        'website_repository_id' => test()->repository->id,
        'requested_by' => test()->admin->id,
        'engine' => ContentPlan::ENGINE_AMP,
        ...$attributes,
    ]);
}

test('a legacy Amp job is skipped without starting Copilot or picking up requests', function (): void {
    Queue::fake();
    GithubUserAuthorization::factory()->for($this->admin)->create();
    $request = ContentRequest::factory()->for($this->website)->create(['created_by' => $this->admin->id]);
    $generation = retiredAmpGeneration();
    $this->mock(CopilotAgentClient::class)->shouldNotReceive('startTask');

    app()->call([new StartContentGeneration($generation), 'handle']);

    expect($generation->fresh()->status)->toBe(ContentGeneration::STATUS_SKIPPED)
        ->and($generation->fresh()->skip_reason)->toBe('The Amp content engine has been retired.')
        ->and($request->fresh()->picked_up_at)->toBeNull()
        ->and(app(ContentSchedule::class)->pauseReason($this->plan->fresh()->forceFill(['enabled' => true])))
        ->toContain('The Amp content engine has been retired.');
    Queue::assertNothingPushed();
});

test('an old Amp run keeps its history and cannot be retried', function (): void {
    Queue::fake();
    $generation = retiredAmpGeneration([
        'status' => ContentGeneration::STATUS_FAILED,
        'agent_thread_id' => 'T-0199aa11-2222-7333-8444-555566667777',
    ]);

    $this->actingAs($this->admin)
        ->post(route('admin.content-generations.retry', [$this->website, $generation]))
        ->assertSessionHas('error', 'The Amp content engine has been retired.');

    expect($generation->fresh()->status)->toBe(ContentGeneration::STATUS_FAILED)
        ->and($generation->fresh()->agentThreadUrl())->toBe('https://ampcode.com/threads/T-0199aa11-2222-7333-8444-555566667777');
    Queue::assertNothingPushed();
});

test('admins cannot select the retired Amp engine', function (): void {
    $this->plan->update(['content_engine' => ContentPlan::ENGINE_COPILOT]);
    $settings = ['enabled' => false, 'weekday' => 1, 'hour' => 8, 'timezone' => 'Europe/London', 'content_engine' => ContentPlan::ENGINE_AMP];

    $this->actingAs($this->admin)->put(route('admin.content-plans.update', $this->website), $settings)
        ->assertSessionHasErrors('content_engine');
    expect($this->plan->fresh()->content_engine)->toBe(ContentPlan::ENGINE_COPILOT);

    $this->actingAs($this->admin)->get(route('admin.websites.section', [$this->website, 'content', 'content_section' => 'automation']))
        ->assertSuccessful()->assertDontSee('<option value="amp"', false);
});
