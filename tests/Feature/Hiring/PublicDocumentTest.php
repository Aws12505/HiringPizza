<?php

namespace Tests\Feature\Hiring;

use App\Enums\ApplicantStatus;
use App\Enums\DocumentStatus;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantEvent;
use App\Models\DocumentTemplate;
use App\Services\Hiring\ApplicantDocumentService;
use App\Services\Hiring\AutomationEngine;
use App\Services\Hiring\DocumentSigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class PublicDocumentTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private const PNG = ApplicantDocumentTest::PNG;

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);

        $this->applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $this->makeWorkflow()));
    }

    private function send(array $fields, string $body, ?Applicant $applicant = null, string $name = 'Paperwork'): ApplicantDocument
    {
        $template = DocumentTemplate::query()->create(['name' => $name, 'body' => $body, 'fields' => $fields]);

        return app(ApplicantDocumentService::class)->send($applicant ?? $this->applicant, [$template->id])->sole();
    }

    /**
     * One field of every type, SSN included.
     */
    private function fullDocument(?Applicant $applicant = null): ApplicantDocument
    {
        return $this->send([
            ['key' => 'full_name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'prefill' => 'full_name'],
            ['key' => 'born', 'label' => 'Born', 'type' => 'date', 'required' => false, 'prefill' => null],
            ['key' => 'ack', 'label' => 'Agree', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
            ['key' => 'init', 'label' => 'Initials', 'type' => 'initials', 'required' => true, 'prefill' => null],
            ['key' => 'sig', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null],
            ['key' => 'ssn', 'label' => 'SSN', 'type' => 'ssn', 'required' => true, 'prefill' => null],
            ['key' => 'photo', 'label' => 'ID', 'type' => 'upload', 'required' => false, 'prefill' => null],
            ['key' => 'today', 'label' => 'Date', 'type' => 'date', 'required' => false, 'prefill' => 'today'],
        ], '<p>[[field:full_name]] [[field:born]] [[field:ack]] [[field:init]] [[field:sig]] [[field:ssn]] [[field:photo]] [[field:today]]</p>', $applicant);
    }

    private function validValues(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Ava Rivera <b>',
            'born' => '2000-04-02',
            'ack' => 'true',
            'init' => self::PNG,
            'sig' => self::PNG,
            'ssn' => '123-45-6789',
            'today' => '2026-12-02',
        ], $overrides);
    }

    private function url(ApplicantDocument $document, ?Applicant $applicant = null): string
    {
        return '/api/v1/public/applicant/'.($applicant ?? $this->applicant)->portal_token.'/documents/'.$document->id;
    }

    private function submit(ApplicantDocument $document, array $values, array $files = [], ?Applicant $applicant = null)
    {
        return $this->post($this->url($document, $applicant), ['values' => $values, 'files' => $files], ['Accept' => 'application/json']);
    }

    public function test_the_first_open_marks_the_document_viewed(): void
    {
        $document = $this->fullDocument();

        $response = $this->getJson($this->url($document))->assertOk();
        $response->assertJsonPath('data.id', $document->id)
            ->assertJsonPath('data.status', 'viewed')
            ->assertJsonPath('data.fields.0.key', 'full_name')
            ->assertJsonPath('data.fields.0.value', 'Ava Rivera')
            ->assertJsonPath('data.fields.0.required', true)
            ->assertJsonPath('data.fields.2.value', null)
            ->assertJsonPath('data.fields.7.value', now()->format('Y-m-d'));
        $this->assertStringContainsString('[[field:sig]]', $response->json('data.body'));

        $viewedAt = $document->fresh()->viewed_at;
        $this->assertNotNull($viewedAt);

        $this->travel(5)->minutes();
        $this->getJson($this->url($document))->assertOk();

        $this->assertEquals($viewedAt, $document->fresh()->viewed_at);
        $this->assertSame(1, ApplicantEvent::query()->where('type', 'document_viewed')->count());
    }

    public function test_another_applicants_document_or_a_bad_token_is_a_404(): void
    {
        $document = $this->fullDocument();
        $stranger = $this->makeApplicant($this->makeOpening($this->makeStore(), $this->makeWorkflow()));

        $this->getJson($this->url($document, $stranger))->assertNotFound();
        $this->post($this->url($document, $stranger), ['values' => $this->validValues()], ['Accept' => 'application/json'])->assertNotFound();
        $this->getJson('/api/v1/public/applicant/nope/documents/'.$document->id)->assertNotFound();
        $this->assertSame(DocumentStatus::Sent, $document->fresh()->status);
    }

    public function test_a_valid_submission_completes_and_seals_the_document(): void
    {
        $document = $this->fullDocument();
        $this->mock(AutomationEngine::class)->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'documents_completed');

        $response = $this->submit(
            $document,
            $this->validValues(),
            ['photo' => UploadedFile::fake()->create('id.pdf', 100, 'application/pdf')],
        )->assertOk();

        $response->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.fields.5.value', '***-**-6789')
            ->assertJsonPath('data.fields.4.value', self::PNG)
            ->assertJsonPath('data.fields.6.value', ['name' => 'id.pdf'])
            ->assertJsonPath('data.fields.2.value', true);
        $this->assertStringNotContainsString('123-45-6789', $response->getContent());

        $document = $document->fresh();
        $this->assertSame(DocumentStatus::Completed, $document->status);
        $this->assertNotNull($document->completed_at);
        $this->assertSame('127.0.0.1', $document->signer_ip);
        $this->assertNotEmpty($document->signer_user_agent);
        $this->assertSame('123-45-6789', $document->values['ssn']);
        $this->assertSame('photo.pdf', basename($document->values['photo']['path']));
        $this->assertSame('id.pdf', $document->values['photo']['name']);
        $this->assertSame(64, strlen($document->content_hash));
        $this->assertSame(
            hash('sha256', $document->body.json_encode($document->values)),
            $document->content_hash,
        );

        // Values are encrypted at rest.
        $raw = DB::table('applicant_documents')->where('id', $document->id)->value('values');
        $this->assertStringNotContainsString('6789', $raw);

        $disk = Storage::disk('local');
        $disk->assertExists("applicant-documents/{$document->id}/signed.pdf");
        $disk->assertExists($document->values['photo']['path']);
        $this->assertSame("applicant-documents/{$document->id}/signed.pdf", $document->pdf_path);
        $this->assertStringStartsWith('%PDF', $disk->get($document->pdf_path));

        $this->assertSame(1, ApplicantEvent::query()->where('type', 'document_completed')->count());
    }

    public function test_the_pdf_html_masks_the_ssn_and_carries_the_audit_block(): void
    {
        $document = $this->fullDocument();
        $this->mock(AutomationEngine::class)->shouldReceive('fire');

        $this->submit($document, $this->validValues())->assertOk();

        $document = $document->fresh();
        $html = app(DocumentSigningService::class)->renderHtml($document, $this->applicant);

        $this->assertStringNotContainsString('123-45-6789', $html);
        $this->assertStringNotContainsString('123456789', $html);
        $this->assertStringContainsString('***-**-6789', $html);
        $this->assertStringContainsString('Ava Rivera &lt;b&gt;', $html);
        $this->assertStringContainsString('src="'.self::PNG.'"', $html);
        $this->assertStringContainsString('&#9745;', $html);
        $this->assertStringContainsString($document->content_hash, $html);
        $this->assertStringContainsString('127.0.0.1', $html);
        $this->assertStringContainsString($this->applicant->email, $html);
        $this->assertStringContainsString('UTC', $html);
        $this->assertStringNotContainsString('[[field:', $html);
    }

    public function test_documents_completed_fires_only_when_every_document_is_done(): void
    {
        $first = $this->send([['key' => 'ack', 'label' => 'a', 'type' => 'checkbox', 'required' => true, 'prefill' => null]], '<p>[[field:ack]]</p>', null, 'One');
        $second = $this->send([['key' => 'ack', 'label' => 'a', 'type' => 'checkbox', 'required' => true, 'prefill' => null]], '<p>[[field:ack]]</p>', null, 'Two');

        $this->mock(AutomationEngine::class)->shouldReceive('fire')->once()->with(\Mockery::type(Applicant::class), 'documents_completed');

        $this->submit($first, ['ack' => '1'])->assertOk();
        $this->submit($second, ['ack' => '1'])->assertOk();
    }

    public function test_a_closed_application_cannot_open_or_sign_documents(): void
    {
        $document = $this->fullDocument();
        $url = $this->url($document);

        foreach ([ApplicantStatus::Withdrawn, ApplicantStatus::Rejected, ApplicantStatus::Hired] as $status) {
            $this->applicant->forceFill(['status' => $status])->save();

            $this->getJson($url)->assertStatus(409)->assertExactJson(['message' => 'This application is closed.']);
            $this->postJson($url, ['values' => $this->validValues()])->assertStatus(409)->assertExactJson(['message' => 'This application is closed.']);
        }

        $fresh = $document->fresh();
        $this->assertSame(DocumentStatus::Sent, $fresh->status);
        $this->assertNull($fresh->viewed_at);
        $this->assertNull($fresh->values);

        // An unknown document is still a 404, whatever the status.
        $this->getJson('/api/v1/public/applicant/'.$this->applicant->portal_token.'/documents/9999')->assertNotFound();
    }

    public function test_a_completed_document_cannot_be_submitted_again(): void
    {
        $document = $this->send([['key' => 'ack', 'label' => 'a', 'type' => 'checkbox', 'required' => true, 'prefill' => null]], '<p>[[field:ack]]</p>');
        $this->mock(AutomationEngine::class)->shouldReceive('fire')->once();

        $this->submit($document, ['ack' => 'true'])->assertOk();
        $hash = $document->fresh()->content_hash;

        $this->submit($document, ['ack' => 'true'])->assertStatus(409);
        $this->assertSame($hash, $document->fresh()->content_hash);
    }

    public function test_required_fields_must_be_filled(): void
    {
        $document = $this->fullDocument();

        $this->submit($document, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['values.full_name', 'values.ack', 'values.init', 'values.sig', 'values.ssn'])
            ->assertJsonMissingValidationErrors(['values.born', 'values.today', 'files.photo']);

        // An unticked required checkbox is not accepted.
        $this->submit($document, $this->validValues(['ack' => 'false']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('values.ack');

        $this->assertSame(DocumentStatus::Sent, $document->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[DataProvider('badSignatures')]
    public function test_signatures_must_be_small_real_png_data_urls(string $value): void
    {
        $document = $this->fullDocument();

        $this->submit($document, $this->validValues(['sig' => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('values.sig');
    }

    public static function badSignatures(): array
    {
        $oversized = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat('a', 512001));

        return [
            'plain text' => ['I signed'],
            'wrong mime' => ['data:image/jpeg;base64,'.substr(ApplicantDocumentTest::PNG, 22)],
            'not base64' => ['data:image/png;base64,@@@@'],
            'not a png' => ['data:image/png;base64,'.base64_encode('<svg onload=alert(1)>')],
            'too large' => [$oversized],
        ];
    }

    #[DataProvider('badSsns')]
    public function test_ssn_rules(string $ssn, bool $valid): void
    {
        $document = $this->fullDocument();
        $this->mock(AutomationEngine::class)->shouldReceive('fire');

        $response = $this->submit($document, $this->validValues(['ssn' => $ssn]));

        if ($valid) {
            $response->assertOk();
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('values.ssn');
        }
    }

    public static function badSsns(): array
    {
        return [
            'dashes' => ['123-45-6789', true],
            'plain digits' => ['123456789', true],
            'spaces' => ['123 45 6789', true],
            'too short' => ['12-45-6789', false],
            'letters' => ['12a-45-6789', false],
            'all same digit' => ['111-11-1111', false],
            'area 000' => ['000-12-3456', false],
            'area 666' => ['666-12-3456', false],
            'area 9xx' => ['912-12-3456', false],
        ];
    }

    public function test_other_field_types_are_validated(): void
    {
        $document = $this->fullDocument();

        $this->submit($document, $this->validValues([
            'full_name' => str_repeat('a', 1001),
            'born' => '04/02/2000',
        ]), ['photo' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['values.full_name', 'values.born', 'files.photo']);

        $this->submit($document, $this->validValues(), ['photo' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('files.photo');
    }

    public function test_a_required_upload_must_be_attached(): void
    {
        $document = $this->send([['key' => 'photo', 'label' => 'ID', 'type' => 'upload', 'required' => true, 'prefill' => null]], '<p>[[field:photo]]</p>');

        $this->submit($document, [])->assertUnprocessable()->assertJsonValidationErrors('files.photo');
    }

    public function test_a_completed_document_shows_masked_values(): void
    {
        $document = $this->fullDocument();
        $this->mock(AutomationEngine::class)->shouldReceive('fire');
        $this->submit($document, $this->validValues(), ['photo' => UploadedFile::fake()->image('id.png')])->assertOk();

        $response = $this->getJson($this->url($document))->assertOk();

        $response->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.fields.5.value', '***-**-6789')
            ->assertJsonPath('data.fields.6.value', ['name' => 'id.png']);
        $this->assertStringNotContainsString('123-45-6789', $response->getContent());
        $this->assertStringNotContainsString('applicant-documents', $response->getContent());
    }
}
