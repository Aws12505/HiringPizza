<?php

namespace App\Services\Hiring;

use App\Enums\ApplicantStatus;
use App\Jobs\PublishOutboxEventJob;
use App\Models\Applicant;
use App\Services\EmployeeWorkflowService;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Turns an applicant into an Employee. Everything happens in one transaction:
 * if the employee cannot be created (or pushed to TCP) the applicant stays
 * exactly where they were.
 */
class ApplicantHireService
{
    /**
     * @param  array<string, mixed>  $data  the employee-create payload
     * @return array{applicant_id:int,employee_id:int,stage:array{id:int,name:string,type:string}}
     */
    public function hire(Applicant $applicant, array $data, ?Request $request = null): array
    {
        $opening = $applicant->opening()->firstOrFail();
        $store = $opening->store()->firstOrFail();
        $hired = $opening->workflow()->firstOrFail()->hiredStage()
            ?? throw new \RuntimeException('The workflow has no hired stage.');
        $userId = Auth::id();

        return DB::transaction(function () use ($applicant, $data, $request, $store, $hired, $userId) {
            // The request checked this without a lock: two hires at once would
            // both pass it. Re-check on the locked row.
            $applicant = Applicant::query()->lockForUpdate()->findOrFail($applicant->id);

            if ($applicant->employee_id !== null || $applicant->status === ApplicantStatus::Hired) {
                throw new HttpResponseException(response()->json(['message' => 'The applicant is already hired.'], 409));
            }

            if ($applicant->status !== ApplicantStatus::Active) {
                throw new HttpResponseException(response()->json(['message' => 'The applicant is not active.'], 409));
            }

            $employee = app(EmployeeWorkflowService::class)->create($store, $data, $request);

            $applicant->forceFill(['employee_id' => $employee->id])->save();

            app(ApplicantPipelineService::class)->moveTo($applicant, $hired, 'user', $userId);

            ApplicantTimeline::record($applicant, 'hired', ['employee_id' => $employee->id], 'user', $userId);

            $this->recordEvent('hiring.v1.applicant.hired', [
                'applicant_id' => $applicant->id,
                'employee_id' => $employee->id,
                'store_number' => $store->store_number,
            ]);

            return [
                'applicant_id' => $applicant->id,
                'employee_id' => $employee->id,
                'stage' => ['id' => $hired->id, 'name' => $hired->name, 'type' => $hired->type->value],
            ];
        });
    }

    private function recordEvent(string $subject, array $data): void
    {
        $factory = app(HiringEventFactory::class);
        $outbox = app(HiringOutboxService::class);

        $envelope = $factory->make($subject, $data);
        $row = $outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }
}
