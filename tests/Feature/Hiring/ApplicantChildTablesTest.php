<?php

namespace Tests\Feature\Hiring;

use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantEvent;
use App\Models\DocumentTemplate;
use App\Services\Hiring\ApplicantQueryService;
use App\Services\Hiring\ApplicantTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

/**
 * The applicant side keeps no JSON: answers, event data, template fields and
 * document fields / values live in child tables and come back through the
 * attributes of the old names, in the old shapes.
 */
class ApplicantChildTablesTest extends TestCase
{
    use MakesHiringFixtures, RefreshDatabase;

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applicant = $this->makeApplicant($this->makeOpening($this->makeStore(), $this->makeWorkflow()));
    }

    public function test_no_json_column_is_left(): void
    {
        foreach ([
            'applicants' => 'answers', 'applicant_events' => 'data', 'document_templates' => 'fields',
            'applicant_documents' => 'fields',
        ] as $table => $column) {
            $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column} should be gone");
        }

        foreach (['applicant_answers', 'applicant_event_items', 'document_template_fields', 'applicant_document_fields', 'applicant_document_values'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    public function test_answers_round_trip_in_the_old_shape_and_are_replaced_on_save(): void
    {
        $answers = [
            'age_18' => 'yes',
            'years' => 3,
            'ratio' => 1.5,
            'confirmed' => false,
            'shifts' => ['Morning', 'Night'],
            'none' => [],
            'blank' => null,
            'permit' => ['path' => 'applicant-files/1/permit.pdf', 'name' => 'Work permit.pdf'],
        ];

        $this->applicant->forceFill(['answers' => $answers])->save();

        $this->assertSame($answers, Applicant::query()->find($this->applicant->id)->answers);
        $this->assertSame(2, DB::table('applicant_answers')->where('applicant_id', $this->applicant->id)->where('question_key', 'shifts')->count());

        $this->applicant->update(['answers' => ['age_18' => 'no']]);

        $this->assertSame(['age_18' => 'no'], Applicant::query()->find($this->applicant->id)->answers);
        $this->assertSame(1, DB::table('applicant_answers')->where('applicant_id', $this->applicant->id)->count());
    }

    public function test_answers_can_be_set_at_create_and_are_read_before_they_are_saved(): void
    {
        $applicant = new Applicant(['answers' => ['age_18' => false]]);

        $this->assertSame(['age_18' => false], $applicant->answers);
        $this->assertSame([], $this->applicant->answers);
    }

    public function test_the_applicant_json_carries_answers_and_still_hides_the_private_columns(): void
    {
        $this->applicant->forceFill(['answers' => ['age_18' => 'yes'], 'resume_path' => 'applicant-files/1/cv.pdf'])->save();

        $json = Applicant::query()->with('answerRows')->find($this->applicant->id)->toArray();

        $this->assertSame(['age_18' => 'yes'], $json['answers']);
        $this->assertArrayNotHasKey('answerRows', $json);
        $this->assertArrayNotHasKey('answer_rows', $json);
        $this->assertArrayNotHasKey('resume_path', $json);
        $this->assertArrayNotHasKey('portal_token', $json);
    }

    public function test_the_applicant_list_does_not_query_answers_per_row(): void
    {
        foreach (range(1, 4) as $i) {
            $this->makeApplicant($this->applicant->opening, ['answers' => ['age_18' => 'yes']]);
        }

        $store = $this->applicant->opening->store;
        DB::enableQueryLog();
        app(ApplicantQueryService::class)->index($store, [], []);
        $answerQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'applicant_answers'))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $answerQueries);
    }

    public function test_each_event_type_keeps_only_the_keys_it_wrote(): void
    {
        $record = fn (string $type, array $data) => ApplicantTimeline::record($this->applicant, $type, $data);
        $fresh = fn (ApplicantEvent $event) => ApplicantEvent::query()->with('items')->find($event->id)->data;

        $cases = [
            ['stage_changed', ['from_stage_id' => 1, 'from_stage' => 'Applied', 'to_stage_id' => 2, 'to_stage' => 'Screen']],
            ['stage_changed', ['to_stage_id' => 2, 'to_stage' => 'Screen', 'reason' => 'No fit']],
            ['owner_changed', ['from_user_id' => null, 'from_name' => null, 'to_user_id' => 9, 'to_name' => 'Sam']],
            ['email_sent', ['subject' => 'Hello', 'message_template_id' => null]],
            ['interview_booked', ['booking_id' => 5, 'slot_id' => 6, 'starts_at' => '2026-12-10T10:00:00Z', 'location' => null]],
            ['interview_cancelled', ['booking_id' => 5, 'slot_id' => 6, 'starts_at' => '2026-12-10T10:00:00Z', 'reason' => 'rescheduled']],
            ['interview_outcome', ['booking_id' => 5, 'status' => 'attended', 'note' => null, 'starts_at' => '2026-12-10T10:00:00Z']],
            ['note', ['body' => 'Called, no answer']],
            ['documents_sent', ['documents' => ['Handbook', 'Payroll details']]],
            ['document_viewed', ['document_id' => 4, 'name' => 'Handbook']],
            ['hired', ['employee_id' => 77]],
            ['answers_submitted', ['stage_id' => 3]],
            ['automation_ran', [
                'automation_id' => 2, 'name' => 'Welcome', 'trigger' => 'entered_stage',
                'actions' => [['type' => 'send_email', 'result' => 'done'], ['type' => 'move_to_stage', 'result' => 'failed', 'error' => 'Gone']],
                'result' => 'failed', 'error' => 'move_to_stage: Gone',
            ]],
            ['automation_ran', ['automation_id' => 2, 'name' => 'Welcome', 'trigger' => 'idle', 'actions' => [], 'result' => 'done']],
        ];

        foreach ($cases as [$type, $data]) {
            $this->assertSame($data, $fresh($record($type, $data)), $type);
        }

        $this->assertNull($fresh($record('withdrawn', [])));
        $this->assertNull($fresh($record('applied', [])));
        $this->assertSame(['source' => 'Indeed'], $fresh($record('applied', ['source' => 'Indeed'])));
    }

    public function test_event_items_are_stored_in_order_and_the_event_json_hides_the_columns(): void
    {
        $event = ApplicantTimeline::record($this->applicant, 'documents_sent', ['documents' => ['B', 'A']]);

        $this->assertSame(['B', 'A'], DB::table('applicant_event_items')->where('applicant_event_id', $event->id)->orderBy('position')->pluck('label')->all());

        $json = ApplicantEvent::query()->with('items')->find($event->id)->toArray();

        $this->assertSame(['documents' => ['B', 'A']], $json['data']);
        $this->assertSame(['id', 'applicant_id', 'type', 'actor', 'user_id', 'created_at', 'updated_at', 'data'], array_keys($json));
    }

    public function test_an_event_drops_and_reports_data_its_type_does_not_have(): void
    {
        $reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)
            ->reportable(function (\InvalidArgumentException $e) use (&$reported) {
                $reported[] = $e->getMessage();
            });

        $event = ApplicantTimeline::record($this->applicant, 'note', ['body' => 'Called back', 'subject' => 'x']);

        $this->assertSame(['body' => 'Called back'], ApplicantEvent::query()->find($event->id)->data);
        $this->assertSame(['The applicant event type [note] has no [subject] data.'], $reported);
    }

    public function test_template_fields_round_trip_replace_and_show_in_the_json(): void
    {
        $fields = [
            ['key' => 'ack', 'label' => 'I agree', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
            ['key' => 'signed_on', 'label' => 'Date', 'type' => 'date', 'required' => false, 'prefill' => 'today'],
        ];
        $template = DocumentTemplate::query()->create(['name' => 'Handbook', 'body' => '<p>[[field:ack]] [[field:signed_on]]</p>', 'fields' => $fields]);

        $this->assertSame($fields, DocumentTemplate::query()->find($template->id)->fields);

        $template->update(['fields' => [$fields[1]]]);

        $this->assertSame([$fields[1]], DocumentTemplate::query()->find($template->id)->fields);
        $this->assertSame(1, DB::table('document_template_fields')->where('document_template_id', $template->id)->count());

        $json = $template->refresh()->toArray();
        $this->assertSame([$fields[1]], $json['fields']);
        $this->assertArrayNotHasKey('field_rows', $json);
    }

    public function test_document_fields_and_values_round_trip_with_the_values_encrypted_and_hidden(): void
    {
        $fields = [
            ['key' => 'ack', 'label' => 'I agree', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
            ['key' => 'ssn', 'label' => 'SSN', 'type' => 'ssn', 'required' => true, 'prefill' => null],
            ['key' => 'photo', 'label' => 'ID', 'type' => 'upload', 'required' => false, 'prefill' => null],
            ['key' => 'note', 'label' => 'Note', 'type' => 'text', 'required' => false, 'prefill' => null],
        ];
        $values = [
            'ack' => true,
            'ssn' => '123-45-6789',
            'photo' => ['path' => 'applicant-documents/1/photo.jpg', 'name' => 'id.jpg', 'mime' => 'image/jpeg', 'size' => 2048],
            'note' => null,
        ];

        $document = $this->applicant->documents()->create(['name' => 'Payroll', 'body' => '<p>x</p>', 'fields' => $fields]);

        $this->assertNull($document->fresh()->values);

        $document->forceFill(['values' => $values])->save();

        $fresh = ApplicantDocument::query()->find($document->id);
        $this->assertSame($fields, $fresh->fields);
        $this->assertSame($values, $fresh->values);

        $raw = DB::table('applicant_document_values')->where('applicant_document_id', $document->id)->where('field_key', 'ssn')->value('value');
        $this->assertNotSame('123-45-6789', $raw);
        $this->assertStringNotContainsString('123-45-6789', json_encode(DB::table('applicant_document_values')->get()));

        $json = $fresh->toArray();
        $this->assertSame($fields, $json['fields']);
        $this->assertArrayNotHasKey('values', $json);
        $this->assertArrayNotHasKey('value_rows', $json);
        $this->assertStringNotContainsString('123-45-6789', json_encode($json));

        $document->forceFill(['values' => ['ack' => false]])->save();

        $this->assertSame(['ack' => false], ApplicantDocument::query()->find($document->id)->values);
        $this->assertSame(1, DB::table('applicant_document_values')->where('applicant_document_id', $document->id)->count());
    }
}
