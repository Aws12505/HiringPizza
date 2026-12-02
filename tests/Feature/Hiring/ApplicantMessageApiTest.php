<?php

namespace Tests\Feature\Hiring;

use App\Models\Applicant;
use App\Models\HiringOutboxEvent;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class ApplicantMessageApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['nats.dev_mode' => false, 'services.lc_portal.url' => 'https://portal.test']);
        $this->fakeAuthServer();

        $opening = $this->makeOpening($this->makeStore('03759-00001'), $this->makeWorkflow(), ['title' => 'Crew Member']);
        $this->applicant = $this->makeApplicant($opening, ['first_name' => 'Sam', 'last_name' => 'Lee', 'email' => 'sam@example.com']);
    }

    private function url(string $path, ?Applicant $applicant = null, string $store = '03759-00001'): string
    {
        return "/api/v1/stores/{$store}/applicants/".($applicant ?? $this->applicant)->id.'/'.$path;
    }

    private function emails()
    {
        return HiringOutboxEvent::query()->where('subject', 'notifications.v1.email.send')->orderBy('id')->get();
    }

    public function test_sends_a_template_as_the_signed_in_user(): void
    {
        $template = MessageTemplate::query()->create(['name' => 'Hello', 'subject' => 'Hello {{first_name}}', 'body' => '<p>Dear {{full_name}}, about {{opening}}.</p>']);

        $this->postJson($this->url('email'), ['message_template_id' => $template->id], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.sent', true);

        $data = $this->emails()->sole()->payload['data'];
        $this->assertSame('Hello Sam', $data['subject']);
        $this->assertSame('sam@example.com', $data['users'][0]['email']);
        $this->assertSame('<p>Dear Sam Lee, about Crew Member.</p>', $data['users'][0]['data']['body_html']);
        $this->assertSame('03759-00001', $data['users'][0]['data']['store']);

        $event = $this->applicant->events()->where('type', 'email_sent')->sole();
        $this->assertSame('user', $event->actor);
        $this->assertSame(9, $event->user_id);
        $this->assertSame($template->id, $event->data['message_template_id']);
    }

    public function test_sends_a_message_written_on_the_spot_and_cleans_it(): void
    {
        $this->postJson($this->url('email'), [
            'subject' => 'About your shift',
            'body' => '<p>Hi {{first_name}}</p><script>alert(1)</script>',
        ], $this->headers())->assertOk();

        $data = $this->emails()->sole()->payload['data'];
        $this->assertSame('About your shift', $data['subject']);
        $this->assertSame('<p>Hi Sam</p>', $data['users'][0]['data']['body_html']);

        $event = $this->applicant->events()->where('type', 'email_sent')->sole();
        $this->assertNull($event->data['message_template_id']);
        $this->assertSame(9, $event->user_id);
    }

    public function test_needs_a_template_or_a_subject_and_body(): void
    {
        $this->postJson($this->url('email'), [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['message_template_id', 'subject']);
        $this->postJson($this->url('email'), ['subject' => 'No body'], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->postJson($this->url('email'), ['message_template_id' => 9999], $this->headers())->assertUnprocessable()->assertJsonValidationErrors(['message_template_id']);

        $this->assertSame(0, $this->emails()->count());
    }

    public function test_an_applicant_without_an_email_is_a_422(): void
    {
        $noEmail = $this->makeApplicant($this->applicant->opening, ['email' => '']);

        $this->postJson($this->url('email', $noEmail), ['subject' => 'Hi', 'body' => 'x'], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->postJson($this->url('portal-link', $noEmail), [], $this->headers())->assertUnprocessable();

        $this->assertSame(0, $this->emails()->count());
    }

    public function test_another_stores_applicant_is_a_404(): void
    {
        $this->makeStore('03759-00002');

        $this->postJson($this->url('email', null, '03759-00002'), ['subject' => 'Hi', 'body' => 'x'], $this->headers())
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found']);
        $this->postJson($this->url('portal-link', null, '03759-00002'), [], $this->headers())->assertNotFound();
        $this->postJson($this->url('email', null, '99999-00000'), ['subject' => 'Hi', 'body' => 'x'], $this->headers())->assertNotFound();

        $this->assertSame(0, $this->emails()->count());
    }

    public function test_portal_link_emails_the_private_link(): void
    {
        $this->postJson($this->url('portal-link'), [], $this->headers())->assertOk()->assertJsonPath('data.sent', true);

        $data = $this->emails()->sole()->payload['data'];
        $this->assertSame('Your application link', $data['subject']);
        $body = $data['users'][0]['data']['body_html'];
        $this->assertStringContainsString('Crew Member', $body);
        $this->assertStringContainsString('href="https://portal.test/applicant/'.$this->applicant->portal_token.'"', $body);

        $this->assertSame(9, $this->applicant->events()->where('type', 'email_sent')->sole()->user_id);
    }
}
