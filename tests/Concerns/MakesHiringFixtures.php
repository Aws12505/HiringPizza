<?php

namespace Tests\Concerns;

use App\Enums\OpeningStatus;
use App\Models\Applicant;
use App\Models\HiringWorkflow;
use App\Models\JobOpening;
use App\Models\Store;
use App\Services\Hiring\PortalToken;
use Database\Seeders\HiringWorkflowSeeder;
use Illuminate\Support\Str;

/**
 * Builders for the hiring feature's tests. Each returns the model.
 */
trait MakesHiringFixtures
{
    protected function makeStore(string $number = '03759-00001'): Store
    {
        return Store::query()->where('store_number', $number)->first()
            ?? Store::query()->create(['id' => ((int) Store::query()->max('id')) + 1, 'store_number' => $number]);
    }

    /**
     * The standard "Hourly crew" workflow: Applied (collect), Screen (review),
     * Interview, Paperwork (documents), Hired, Rejected, plus its one automation.
     */
    protected function makeWorkflow(): HiringWorkflow
    {
        return (new HiringWorkflowSeeder)->create();
    }

    protected function makeOpening(Store $store, HiringWorkflow $workflow, array $attributes = []): JobOpening
    {
        $title = $attributes['title'] ?? 'Crew Member';

        return JobOpening::query()->create(array_merge([
            'store_id' => $store->id,
            'hiring_workflow_id' => $workflow->id,
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
            'status' => OpeningStatus::Open,
        ], $attributes));
    }

    /**
     * Lands in the workflow's first stage unless `hiring_workflow_stage_id` is given.
     */
    protected function makeApplicant(JobOpening $opening, array $attributes = []): Applicant
    {
        $token = PortalToken::issue();

        $applicant = Applicant::query()->create(array_merge([
            'job_opening_id' => $opening->id,
            'hiring_workflow_stage_id' => $opening->workflow()->firstOrFail()->firstStage()->id,
            'first_name' => 'Ava',
            'last_name' => 'Rivera',
            'email' => 'ava.'.Str::lower(Str::random(6)).'@example.com',
            'phone' => '5551230000',
            'portal_token' => $token['plain'],
            'portal_token_hash' => $token['hash'],
            'stage_entered_at' => now(),
        ], $attributes));

        return $applicant->refresh();
    }
}
