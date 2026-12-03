<?php

namespace Tests\Feature\Hiring;

use App\Enums\StageType;
use App\Models\HiringAutomation;
use App\Models\MessageTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesHiringFixtures;
use Tests\TestCase;

class MessageTemplateApiTest extends TestCase
{
    use FakesAuthServer, MakesHiringFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->fakeAuthServer();
    }

    public function test_store_cleans_the_body_and_keeps_merge_fields(): void
    {
        $response = $this->postJson('/api/v1/message-templates', [
            'name' => 'Welcome',
            'subject' => 'Hi {{first_name}}',
            'body' => '<p onclick="x()">Hello {{first_name}}</p><script>alert(1)</script><a href="{{portal_link}}">go</a>',
        ], $this->headers());

        $response->assertCreated()->assertJsonPath('data.name', 'Welcome')->assertJsonPath('data.subject', 'Hi {{first_name}}');

        $body = MessageTemplate::query()->sole()->body;
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onclick', $body);
        $this->assertStringContainsString('Hello {{first_name}}', $body);
        $this->assertStringContainsString('href="{{portal_link}}"', $body);
    }

    public function test_validation(): void
    {
        $this->postJson('/api/v1/message-templates', ['name' => '', 'subject' => str_repeat('a', 201), 'body' => ''], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'subject', 'body']);

        $this->postJson('/api/v1/message-templates', ['name' => 'Big', 'subject' => 'x', 'body' => str_repeat('a', 50001)], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body']);

        $this->assertSame(0, MessageTemplate::query()->count());
    }

    public function test_update_replaces_the_template(): void
    {
        $template = MessageTemplate::query()->create(['name' => 'Old', 'subject' => 'Old subject', 'body' => '<p>old</p>']);

        $this->putJson("/api/v1/message-templates/{$template->id}", [
            'name' => 'New',
            'subject' => 'New subject',
            'body' => '<p>new <img src=x onerror=y></p>',
        ], $this->headers())->assertOk()->assertJsonPath('data.name', 'New');

        $template->refresh();
        $this->assertSame('New subject', $template->subject);
        $this->assertSame('<p>new </p>', $template->body);

        $this->putJson('/api/v1/message-templates/9999', ['name' => 'a', 'subject' => 'b', 'body' => 'c'], $this->headers())->assertNotFound();
    }

    public function test_destroy_deletes_an_unused_template(): void
    {
        $template = MessageTemplate::query()->create(['name' => 'Spare', 'subject' => 's', 'body' => 'b']);

        $this->deleteJson("/api/v1/message-templates/{$template->id}", [], $this->headers())->assertNoContent();

        $this->assertSame(0, MessageTemplate::query()->count());
    }

    public function test_destroy_is_refused_while_an_automation_sends_it(): void
    {
        $used = MessageTemplate::query()->create(['name' => 'Used', 'subject' => 's', 'body' => 'b']);
        $other = MessageTemplate::query()->create(['name' => 'Other', 'subject' => 's', 'body' => 'b']);
        $workflow = $this->makeWorkflow();

        HiringAutomation::query()->create([
            'hiring_workflow_stage_id' => $workflow->stages()->where('type', StageType::Review->value)->value('id'),
            'name' => 'Sends the used one',
            'trigger' => 'entered_stage',
            'actions' => [
                ['type' => 'notify_roles', 'roles' => ['Hiring Manager'], 'title' => 't', 'body' => ''],
                ['type' => 'send_email', 'message_template_id' => $used->id],
            ],
            'delay_minutes' => 0,
            'is_active' => true,
            'position' => 0,
        ]);

        $this->deleteJson("/api/v1/message-templates/{$used->id}", [], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('automations.0.name', 'Sends the used one');

        $this->assertSame(2, MessageTemplate::query()->count());

        $this->deleteJson("/api/v1/message-templates/{$other->id}", [], $this->headers())->assertNoContent();
    }
}
