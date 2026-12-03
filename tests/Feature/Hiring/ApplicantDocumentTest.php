<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\DocumentStatus;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantEvent;
use App\Models\DocumentTemplate;
use App\Services\Hiring\ApplicantDocumentService;
use App\Services\Hiring\DocumentSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class ApplicantDocumentTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    public const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();

        $store = $this->makeStore();
        $this->applicant = $this->makeApplicant($this->makeOpening($store, $this->makeWorkflow(), ['location_label' => 'Downtown']));
    }

    private function template(string $name = 'Handbook', ?array $fields = null, ?string $body = null): DocumentTemplate
    {
        return DocumentTemplate::query()->create([
            'name' => $name,
            'body' => $body ?? '<p>Hi {{first_name}}, welcome to {{location}}. [[field:ack]] [[field:sig]]</p>',
            'fields' => $fields ?? [
                ['key' => 'ack', 'label' => 'I agree', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
                ['key' => 'sig', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null],
            ],
        ]);
    }

    private function url(string $suffix = '', ?Applicant $applicant = null): string
    {
        return '/api/v1/stores/03759-00001/applicants/'.($applicant ?? $this->applicant)->id.'/'.ltrim($suffix, '/');
    }

    public function test_send_snapshots_templates_and_records_one_timeline_event(): void
    {
        $a = $this->template('Handbook');
        $b = $this->template('Payroll');

        $response = $this->postJson($this->url('documents'), ['document_template_ids' => [$a->id, $b->id]], $this->headers())
            ->assertCreated()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'sent')
            ->assertJsonMissingPath('data.0.values');

        $document = ApplicantDocument::query()->findOrFail($response->json('data.0.id'));
        $this->assertSame(DocumentStatus::Sent, $document->status);
        $this->assertSame(9, $document->sent_by_user_id);
        $this->assertSame($a->id, $document->document_template_id);
        $this->assertStringContainsString('Hi Ava, welcome to Downtown.', $document->body);
        $this->assertStringContainsString('[[field:ack]]', $document->body);
        $this->assertSame($a->fields, $document->fields);

        $event = ApplicantEvent::query()->where('type', 'documents_sent')->sole();
        $this->assertSame(['Handbook', 'Payroll'], $event->data['documents']);
        $this->assertSame(9, $event->user_id);
    }

    public function test_a_template_that_is_already_out_is_not_sent_again(): void
    {
        $a = $this->template('Handbook');
        $b = $this->template('Payroll');
        $service = app(ApplicantDocumentService::class);

        $first = $service->send($this->applicant, [$a->id], 9);
        $second = $service->send($this->applicant, [$a->id, $b->id], 9);

        $this->assertCount(2, $second);
        $this->assertSame($first->first()->id, $second->first()->id);
        $this->assertSame(2, $this->applicant->documents()->count());
        $this->assertSame(2, ApplicantEvent::query()->where('type', 'documents_sent')->count());

        // Nothing new to send: no extra timeline row.
        $service->send($this->applicant, [$a->id, $b->id], 9);
        $this->assertSame(2, ApplicantEvent::query()->where('type', 'documents_sent')->count());

        // A completed document can be sent again.
        $first->first()->forceFill(['status' => DocumentStatus::Completed])->save();
        $service->send($this->applicant, [$a->id], 9);
        $this->assertSame(3, $this->applicant->documents()->count());
    }

    public function test_send_is_scoped_and_validated(): void
    {
        $template = $this->template();
        $otherStore = $this->makeStore('03759-00002');
        $stranger = $this->makeApplicant($this->makeOpening($otherStore, $this->makeWorkflow()));

        $this->postJson($this->url('documents', $stranger), ['document_template_ids' => [$template->id]], $this->headers())
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found']);

        $this->applicant->forceFill(['status' => ApplicantStatus::Rejected])->save();
        $this->postJson($this->url('documents'), ['document_template_ids' => [$template->id]], $this->headers())
            ->assertStatus(409);

        $this->applicant->forceFill(['status' => ApplicantStatus::Active])->save();
        $this->postJson($this->url('documents'), ['document_template_ids' => []], $this->headers())
            ->assertUnprocessable();
        $this->postJson($this->url('documents'), ['document_template_ids' => [9999]], $this->headers())
            ->assertUnprocessable();
    }

    private function completedDocument(): ApplicantDocument
    {
        $template = $this->template('Packet', [
            ['key' => 'ack', 'label' => 'I agree', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
            ['key' => 'photo_id', 'label' => 'Photo ID', 'type' => 'upload', 'required' => true, 'prefill' => null],
        ], '<p>[[field:ack]] [[field:photo_id]]</p>');

        $document = app(ApplicantDocumentService::class)->send($this->applicant, [$template->id])->sole();

        return app(DocumentSigningService::class)->complete(
            $document,
            ['ack' => true],
            ['photo_id' => UploadedFile::fake()->image('id-card.jpg')],
            '203.0.113.9',
            'PHPUnit',
        );
    }

    public function test_staff_can_download_the_signed_pdf_and_uploaded_files(): void
    {
        $document = $this->completedDocument();

        $pdf = $this->get($this->url("documents/{$document->id}/pdf"), $this->headers());
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());

        $file = $this->get($this->url("documents/{$document->id}/files/photo_id"), $this->headers());
        $file->assertOk()->assertDownload('id-card.jpg');

        // Not an upload field, unknown key: 404.
        $this->get($this->url("documents/{$document->id}/files/ack"), $this->headers())->assertNotFound();
        $this->get($this->url("documents/{$document->id}/files/nope"), $this->headers())->assertNotFound();
    }

    public function test_downloads_need_a_completed_document_in_the_right_store(): void
    {
        $document = $this->completedDocument();
        $open = app(ApplicantDocumentService::class)->send($this->applicant, [$this->template('Other')->id])->sole();

        $this->get($this->url("documents/{$open->id}/pdf"), $this->headers())->assertNotFound();

        $stranger = $this->makeApplicant($this->makeOpening($this->makeStore('03759-00002'), $this->makeWorkflow()));
        $this->get($this->url("documents/{$document->id}/pdf", $stranger), $this->headers())->assertNotFound();
        $this->get($this->url("documents/{$document->id}/pdf"), $this->headers())->assertOk();
    }

    public function test_files_never_land_on_the_public_disk(): void
    {
        Storage::fake('public');
        $document = $this->completedDocument();

        Storage::disk('local')->assertExists($document->pdf_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
