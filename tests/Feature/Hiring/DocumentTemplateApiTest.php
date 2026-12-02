<?php

namespace Tests\Feature\Hiring;

use App\Models\ApplicantDocument;
use App\Models\DocumentTemplate;
use App\Services\Hiring\ApplicantDocumentService;
use Database\Seeders\HiringDocumentTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class DocumentTemplateApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Handbook',
            'body' => '<p>Read it. [[field:ack]]</p><p>Sign: [[field:sig]]</p>',
            'fields' => [
                ['key' => 'ack', 'label' => 'I agree', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
                ['key' => 'sig', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null],
            ],
        ], $overrides);
    }

    public function test_store_creates_a_template_with_a_cleaned_body(): void
    {
        $response = $this->postJson('/api/v1/document-templates', $this->payload([
            'body' => '<p>Read it. [[field:ack]]</p><script>alert(1)</script><p>Sign: [[field:sig]]</p>',
        ]), $this->headers())->assertCreated();

        $template = DocumentTemplate::query()->findOrFail($response->json('data.id'));

        $this->assertStringNotContainsString('script', $template->body);
        $this->assertStringContainsString('[[field:ack]]', $template->body);
        $this->assertSame(['ack', 'sig'], array_column($template->fields, 'key'));
        $this->assertNull($template->fields[0]['prefill']);
    }

    public function test_a_placeholder_without_a_field_is_rejected(): void
    {
        $this->postJson('/api/v1/document-templates', $this->payload([
            'body' => '<p>[[field:ack]] [[field:sig]] [[field:ghost]]</p>',
        ]), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');
    }

    public function test_a_field_missing_from_the_body_is_rejected(): void
    {
        $this->postJson('/api/v1/document-templates', $this->payload([
            'body' => '<p>[[field:ack]]</p>',
        ]), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fields.1.key');
    }

    public function test_a_field_placed_twice_is_rejected(): void
    {
        $this->postJson('/api/v1/document-templates', $this->payload([
            'body' => '<p>[[field:ack]] [[field:ack]] [[field:sig]]</p>',
        ]), $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fields.0.key');
    }

    public function test_field_definitions_are_validated(): void
    {
        $bad = $this->payload(['fields' => [
            ['key' => 'Bad Key', 'label' => 'x', 'type' => 'checkbox', 'required' => true],
            ['key' => 'sig', 'label' => 'x', 'type' => 'hologram', 'required' => true],
            ['key' => 'sig', 'label' => 'x', 'type' => 'text', 'required' => true, 'prefill' => 'shoe_size'],
        ]]);

        $this->postJson('/api/v1/document-templates', $bad, $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fields.0.key', 'fields.1.type', 'fields.2.prefill', 'fields.1.key']);
    }

    public function test_update_replaces_the_template(): void
    {
        $template = DocumentTemplate::query()->create($this->payload());

        $this->putJson("/api/v1/document-templates/{$template->id}", $this->payload([
            'name' => 'Handbook v2',
            'body' => '<p>[[field:name]]</p>',
            'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => false, 'prefill' => 'full_name']],
        ]), $this->headers())->assertOk()->assertJsonPath('data.name', 'Handbook v2');

        $this->assertSame('full_name', $template->fresh()->fields[0]['prefill']);
        $this->putJson('/api/v1/document-templates/999', $this->payload(), $this->headers())->assertNotFound();
    }

    public function test_destroy_keeps_documents_already_sent(): void
    {
        $template = DocumentTemplate::query()->create($this->payload());
        $applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $this->makeWorkflow()));

        $document = app(ApplicantDocumentService::class)->send($applicant, [$template->id])->sole();

        $this->deleteJson("/api/v1/document-templates/{$template->id}", [], $this->headers())->assertNoContent();

        $this->assertDatabaseMissing('document_templates', ['id' => $template->id]);
        $document = ApplicantDocument::query()->findOrFail($document->id);
        $this->assertNull($document->document_template_id);
        $this->assertSame('Handbook', $document->name);
        $this->assertCount(2, $document->fields);
    }

    public function test_the_seeder_is_idempotent(): void
    {
        (new HiringDocumentTemplateSeeder)->run();
        (new HiringDocumentTemplateSeeder)->run();

        $this->assertSame(
            ['ID upload', 'Payroll details', 'Policies acknowledgement'],
            DocumentTemplate::query()->orderBy('name')->pluck('name')->all(),
        );

        // Every seeded template is itself valid: body and fields agree.
        foreach (DocumentTemplate::query()->get() as $template) {
            $this->postJson('/api/v1/document-templates', [
                'name' => $template->name.' copy',
                'body' => $template->body,
                'fields' => $template->fields,
            ], $this->headers())->assertCreated();
        }
    }
}
