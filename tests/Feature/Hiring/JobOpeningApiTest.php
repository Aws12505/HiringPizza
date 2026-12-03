<?php

namespace Tests\Feature\Hiring;

use App\Enums\OpeningStatus;
use App\Models\HiringWorkflow;
use App\Models\JobOpening;
use App\Models\Position;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class JobOpeningApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private const STORE = '03759-00001';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();
    }

    private function payload(HiringWorkflow $workflow, array $overrides = []): array
    {
        return array_merge([
            'title' => 'Crew Member',
            'hiring_workflow_id' => $workflow->id,
            'description' => '<p onclick="x()">Make pizza</p><script>alert(1)</script>',
            'location_label' => 'Downtown',
            'pay_min' => 12,
            'pay_max' => 15.5,
            'pay_period' => 'hour',
            'employment_type' => 'W2',
            'shift_type' => 'PM',
            'availability_type' => 'weekday',
        ], $overrides);
    }

    public function test_store_creates_a_draft_opening_with_slug_and_clean_description(): void
    {
        $store = $this->makeStore(self::STORE);
        $workflow = $this->makeWorkflow();
        $position = Position::query()->create(['label' => 'Cook']);

        $response = $this->postJson('/api/v1/stores/'.self::STORE.'/openings', $this->payload($workflow, ['position_id' => $position->id]), $this->headers());

        $response->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.store_number', self::STORE)
            ->assertJsonPath('data.position_label', 'Cook')
            ->assertJsonPath('data.workflow_name', 'Hourly crew')
            ->assertJsonPath('data.active_count', 0)
            ->assertJsonPath('data.total_count', 0)
            ->assertJsonPath('data.created_by_user_id', 9)
            ->assertJsonPath('data.pay_period', 'hour');

        $opening = JobOpening::query()->sole();
        $this->assertSame($store->id, $opening->store_id);
        $this->assertMatchesRegularExpression('/^crew-member-03759-00001-[a-z0-9]{4}$/', $opening->slug);
        $this->assertSame('https://portal.test/apply/'.$opening->slug, $response->json('data.apply_url'));
        $this->assertStringNotContainsString('<script', $opening->description);
        $this->assertStringNotContainsString('onclick', $opening->description);
        $this->assertStringContainsString('Make pizza', $opening->description);
    }

    public function test_store_validation(): void
    {
        $this->makeStore(self::STORE);
        $workflow = $this->makeWorkflow();
        $inactive = $this->makeWorkflow();
        $inactive->update(['is_active' => false]);

        $url = '/api/v1/stores/'.self::STORE.'/openings';

        $this->postJson($url, [], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'hiring_workflow_id']);

        $this->postJson($url, $this->payload($workflow, ['pay_min' => 20, 'pay_max' => 10]), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['pay_max']);

        $this->postJson($url, $this->payload($workflow, ['pay_period' => 'week', 'employment_type' => 'W3', 'shift_type' => 'XX', 'availability_type' => 'never']), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['pay_period', 'employment_type', 'shift_type', 'availability_type']);

        $this->postJson($url, $this->payload($workflow, ['position_id' => 999]), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['position_id']);

        $this->postJson($url, $this->payload($inactive), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['hiring_workflow_id']);

        $this->postJson($url, $this->payload($workflow, ['opens_at' => '2026-12-10', 'closes_at' => '2026-12-01']), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['closes_at']);

        $this->assertSame(0, JobOpening::query()->count());
    }

    public function test_index_lists_with_counts_and_filters(): void
    {
        $store = $this->makeStore(self::STORE);
        $other = $this->makeStore('03759-00002');
        $workflow = $this->makeWorkflow();

        $open = $this->makeOpening($store, $workflow, ['title' => 'Cook', 'status' => OpeningStatus::Open]);
        $draft = $this->makeOpening($store, $workflow, ['title' => 'Driver', 'status' => OpeningStatus::Draft]);
        $this->makeOpening($other, $workflow, ['title' => 'Cook elsewhere']);

        $this->makeApplicant($open);
        $this->makeApplicant($open);
        $this->makeApplicant($open, ['status' => 'rejected']);

        $response = $this->getJson('/api/v1/stores/'.self::STORE.'/openings', $this->headers())->assertOk();
        $this->assertSame(2, $response->json('total'));

        $row = collect($response->json('data'))->firstWhere('id', $open->id);
        $this->assertSame(2, $row['active_count']);
        $this->assertSame(3, $row['total_count']);
        $this->assertSame('Hourly crew', $row['workflow_name']);
        $this->assertSame('https://portal.test/apply/'.$open->slug, $row['apply_url']);

        $this->getJson('/api/v1/stores/'.self::STORE.'/openings?status=draft', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draft->id);

        $this->getJson('/api/v1/stores/'.self::STORE.'/openings?q=driv', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draft->id);

        $this->getJson('/api/v1/stores/'.self::STORE.'/openings?per_page=1', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('per_page', 1);

        $this->getJson('/api/v1/stores/'.self::STORE.'/openings?per_page=1001', $this->headers())
            ->assertUnprocessable();
    }

    public function test_index_global_filters_by_store_numbers_and_returns_store_number(): void
    {
        $one = $this->makeStore(self::STORE);
        $two = $this->makeStore('03759-00002');
        $three = $this->makeStore('03759-00003');
        $workflow = $this->makeWorkflow();

        $this->makeOpening($one, $workflow, ['title' => 'A']);
        $this->makeOpening($two, $workflow, ['title' => 'B']);
        $this->makeOpening($three, $workflow, ['title' => 'C']);

        $response = $this->getJson('/api/v1/openings?storeIds[]='.self::STORE.'&storeIds[]=03759-00002', $this->headers())->assertOk();
        $this->assertEqualsCanonicalizing(
            [self::STORE, '03759-00002'],
            collect($response->json('data'))->pluck('store_number')->all(),
        );

        $this->assertSame(3, $this->getJson('/api/v1/openings', $this->headers())->assertOk()->json('total'));

        $this->getJson('/api/v1/openings?storeIds[]=nope', $this->headers())->assertNotFound();
    }

    public function test_show_returns_workflow_stages_with_counts(): void
    {
        $store = $this->makeStore(self::STORE);
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($store, $workflow);
        $screen = $workflow->stages()->where('type', 'review')->firstOrFail();

        $this->makeApplicant($opening);
        $this->makeApplicant($opening);
        $this->makeApplicant($opening, ['hiring_workflow_stage_id' => $screen->id]);

        $response = $this->getJson('/api/v1/stores/'.self::STORE.'/openings/'.$opening->id, $this->headers())
            ->assertOk()
            ->assertJsonPath('data.id', $opening->id)
            ->assertJsonPath('data.total_count', 3)
            ->assertJsonPath('data.workflow.name', 'Hourly crew')
            ->assertJsonCount(6, 'data.workflow.stages');

        $stages = collect($response->json('data.workflow.stages'));
        $this->assertSame(['collect', 'review', 'interview', 'documents', 'hired', 'rejected'], $stages->pluck('type')->all());
        $this->assertSame([2, 1, 0, 0, 0, 0], $stages->pluck('applicants_count')->all());
        $this->assertSame('age_18', $stages[0]['settings']['questions'][0]['key']);
    }

    public function test_update_changes_fields_and_cleans_description(): void
    {
        $store = $this->makeStore(self::STORE);
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($store, $workflow, ['title' => 'Old']);

        $this->putJson('/api/v1/stores/'.self::STORE.'/openings/'.$opening->id, $this->payload($workflow, [
            'title' => 'New title',
            'description' => '<p>Hi</p><script>x</script>',
        ]), $this->headers())
            ->assertOk()
            ->assertJsonPath('data.title', 'New title');

        $fresh = $opening->fresh();
        $this->assertSame('New title', $fresh->title);
        $this->assertStringNotContainsString('<script', $fresh->description);
        // The public link never changes under a published opening.
        $this->assertSame($opening->slug, $fresh->slug);
    }

    public function test_update_refuses_a_workflow_change_once_there_are_applicants(): void
    {
        $store = $this->makeStore(self::STORE);
        $workflow = $this->makeWorkflow();
        $another = $this->makeWorkflow();
        $opening = $this->makeOpening($store, $workflow);
        $url = '/api/v1/stores/'.self::STORE.'/openings/'.$opening->id;

        // No applicants yet: allowed.
        $this->putJson($url, $this->payload($another), $this->headers())->assertOk();
        $this->assertSame($another->id, $opening->fresh()->hiring_workflow_id);

        $this->makeApplicant($opening);

        $this->putJson($url, $this->payload($workflow), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['hiring_workflow_id']);
        $this->assertSame($another->id, $opening->fresh()->hiring_workflow_id);

        // Same workflow with applicants is fine.
        $this->putJson($url, $this->payload($another, ['title' => 'Renamed']), $this->headers())->assertOk();
    }

    public function test_status_opens_closes_and_keeps_applicants(): void
    {
        $store = $this->makeStore(self::STORE);
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($store, $workflow, ['status' => OpeningStatus::Draft]);
        $applicant = $this->makeApplicant($opening);
        $url = '/api/v1/stores/'.self::STORE.'/openings/'.$opening->id.'/status';

        $this->postJson($url, ['status' => 'open'], $this->headers())
            ->assertOk()->assertJsonPath('data.status', 'open');
        $this->assertNotNull($opening->fresh()->opens_at);

        $opensAt = $opening->fresh()->opens_at;
        $this->postJson($url, ['status' => 'paused'], $this->headers())->assertOk();
        $this->postJson($url, ['status' => 'open'], $this->headers())->assertOk();
        $this->assertTrue($opensAt->equalTo($opening->fresh()->opens_at), 'opens_at is only set when empty');

        $this->postJson($url, ['status' => 'closed'], $this->headers())
            ->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.active_count', 1);
        $this->assertDatabaseHas('applicants', ['id' => $applicant->id, 'status' => 'active']);

        $this->postJson($url, ['status' => 'archived'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->postJson($url, [], $this->headers())->assertUnprocessable();
    }

    public function test_an_opening_of_another_store_is_not_found(): void
    {
        $this->makeStore(self::STORE);
        $other = $this->makeStore('03759-00002');
        $workflow = $this->makeWorkflow();
        $opening = $this->makeOpening($other, $workflow);
        $base = '/api/v1/stores/'.self::STORE.'/openings/'.$opening->id;

        $this->getJson($base, $this->headers())->assertNotFound()->assertExactJson(['message' => 'Not found']);
        $this->putJson($base, $this->payload($workflow), $this->headers())->assertNotFound()->assertExactJson(['message' => 'Not found']);
        $this->postJson($base.'/status', ['status' => 'open'], $this->headers())->assertNotFound()->assertExactJson(['message' => 'Not found']);
        $this->assertSame(OpeningStatus::Open, $opening->fresh()->status);
    }
}
