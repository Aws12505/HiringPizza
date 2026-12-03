<?php

namespace App\Services;

use App\Jobs\PublishOutboxEventJob;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeAttachment;
use App\Models\EmployeeAvailabilityDay;
use App\Models\EmployeeAvailabilityTime;
use App\Models\EmployeeContact;
use App\Models\EmployeeFinancialInfo;
use App\Models\EmployeeId;
use App\Models\EmployeeMarital;
use App\Models\EmployeeObsession;
use App\Models\EmployeePayHistory;
use App\Models\EmployeePosition;
use App\Models\EmployeeStatusHistory;
use App\Models\EmployeeStore;
use App\Models\Store;
use App\Services\Hiring\DocumentSigningService;
use App\Services\HiringEvents\HiringEventFactory;
use App\Services\HiringEvents\HiringOutboxService;
use App\Services\HiringEvents\ModelChangeSet;
use App\Services\Tcp\TcpEmployeeSyncService;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
class EmployeeWorkflowService
{
    public function resolveStoreByNumber(string $storeNumber): Store
    {
        return Store::query()->where('store_number', $storeNumber)->firstOrFail();
    }

    public function create(Store $store, array $data, ?Request $request = null): Employee
    {
        return DB::transaction(function () use ($store, $data, $request) {
            $employee = Employee::query()->create(Arr::only($data, [
                'first_name',
                'middle_name',
                'last_name',
                'gender',
                'ssn',
                'employment_type',
            ]));

            $this->syncStoreAssignments($employee, $store, $data['store_assignments'] ?? []);
            $this->syncStatusHistory($employee, $store, $data['status_history'] ?? []);
            $this->syncPayHistory($employee, $data['pay_history'] ?? []);
            $this->syncContacts($employee, $data['contacts'] ?? []);
            $this->syncAddresses($employee, $data['addresses'] ?? []);
            $this->syncAvailability($employee, $data['availability'] ?? []);
            $this->syncFinancialInfo($employee, $data['financial_info'] ?? []);
            $this->syncEmployeeIds($employee, $data['employee_ids'] ?? []);
            $this->syncObsession($employee, $data['obsession'] ?? null);
            $this->syncPositions($employee, $data['positions'] ?? []);
            $this->syncMarital($employee, $data['marital_history'] ?? []);
            $this->syncAttachments($employee, $data['attachments'] ?? []);

            $actorUserId = Auth::id();
            $this->createAuditLog($employee, $actorUserId, 'create', [
                'store_number' => $store->store_number,
                'workflow' => 'employee.create',
                'payload' => $this->employeeAuditPayload($data),
            ]);

            $loadedEmployee = $this->loadEmployee($employee->fresh());

            // Push to TCP BEFORE emitting the event. The payload can only
            // be built now, because the scheduling-relevant fields (email,
            // wage, position, store, hire date) live in the child rows the
            // sync* calls above just wrote.
            //
            // A failure throws, which rolls this whole transaction back — no
            // orphan employee, no event, nothing for anyone to reconcile.
            $this->pushToExternalSystems($loadedEmployee, $store);
            $loadedEmployee = $this->loadEmployee($employee->fresh());

            $this->recordEvent('hiring.v1.employee.created', [
                'employee' => $this->snapshotEmployee($loadedEmployee),
                'store_number' => $store->store_number,
            ], $request);

            return $loadedEmployee;
        });
    }

    /**
     * Push the employee to the external systems that must know about them.
     *
     * TCP Manager+ is the system of record for employees, and its own connector
     * carries them into Humanity every 5 minutes:
     *
     *     HiringPizza -> TCP Manager+ -> (TCP connector) -> Humanity
     *
     * An employee who is not in TCP cannot clock in and cannot be scheduled, so
     * the local write is not allowed to succeed without it. A throw here rolls
     * the whole transaction back.
     *
     * We never write Humanity's employee records — TCP's connector owns them,
     * and a second writer is how duplicate people get created.
     */
    private function pushToExternalSystems(Employee $employee, Store $store): void
    {
        app(TcpEmployeeSyncService::class)->upsert($employee, $store);
    }

    /**
     * Delete a stored file only once the surrounding transaction commits.
     *
     * The sync* helpers run inside DB::transaction, and the Humanity push can
     * now roll that transaction back. A rollback restores the database rows but
     * cannot un-delete a file, so deleting eagerly would leave an employee
     * whose attachments and photo have silently vanished.
     */
    private function deleteFileAfterCommit(?string $path): void
    {
        if (blank($path)) {
            return;
        }

        DB::afterCommit(function () use ($path): void {
            Storage::disk('public')->delete($path);
        });
    }

    public function update(Store $store, Employee $employee, array $data, ?Request $request = null): Employee
    {
        $this->assertEmployeeInStore($store, $employee);

        return DB::transaction(function () use ($store, $employee, $data, $request) {
            $beforeSnapshot = $this->snapshotEmployee($this->loadEmployee($employee->fresh()));

            $employee->fill(Arr::only($data, [
                'first_name',
                'middle_name',
                'last_name',
                'gender',
                'ssn',
                'employment_type',
            ]));
            $employee->save();

            if (array_key_exists('store_assignments', $data)) {
                $this->syncStoreAssignments($employee, $store, $data['store_assignments'] ?? []);
            }

            if (array_key_exists('status_history', $data)) {
                $this->syncStatusHistory($employee, $store, $data['status_history'] ?? []);
            }

            if (array_key_exists('pay_history', $data)) {
                $this->syncPayHistory($employee, $data['pay_history'] ?? []);
            }

            if (array_key_exists('contacts', $data)) {
                $this->syncContacts($employee, $data['contacts'] ?? []);
            }

            if (array_key_exists('addresses', $data)) {
                $this->syncAddresses($employee, $data['addresses'] ?? []);
            }

            if (array_key_exists('availability', $data)) {
                $this->syncAvailability($employee, $data['availability'] ?? []);
            }

            if (array_key_exists('financial_info', $data)) {
                $this->syncFinancialInfo($employee, $data['financial_info'] ?? []);
            }

            if (array_key_exists('employee_ids', $data)) {
                $this->syncEmployeeIds($employee, $data['employee_ids'] ?? []);
            }

            if (array_key_exists('obsession', $data)) {
                $this->syncObsession($employee, $data['obsession'] ?? null);
            }

            if (array_key_exists('positions', $data)) {
                $this->syncPositions($employee, $data['positions'] ?? []);
            }

            if (array_key_exists('marital_history', $data)) {
                $this->syncMarital($employee, $data['marital_history'] ?? []);
            }

            if (array_key_exists('attachments', $data)) {
                $this->syncAttachments($employee, $data['attachments'] ?? []);
            }

            $actorUserId = Auth::id();
            $this->createAuditLog($employee, $actorUserId, 'update', [
                'store_number' => $store->store_number,
                'workflow' => 'employee.update',
                'payload' => $this->employeeAuditPayload($data),
            ]);

            $loadedEmployee = $this->loadEmployee($employee->fresh());

            // Same ordering as create(): external systems first, rollback on failure.
            $this->pushToExternalSystems($loadedEmployee, $store);
            $loadedEmployee = $this->loadEmployee($employee->fresh());

            $afterSnapshot = $this->snapshotEmployee($loadedEmployee);

            $changedFields = ModelChangeSet::fromArrays(
                $beforeSnapshot,
                $afterSnapshot,
                $this->snapshotChangeKeys($beforeSnapshot, $afterSnapshot)
            );

            if ($changedFields !== []) {
                $this->recordEvent('hiring.v1.employee.updated', [
                    'employee_id' => $employee->id,
                    'store_number' => $store->store_number,
                    'changed_fields' => $changedFields,
                ], $request);
            }

            return $loadedEmployee;
        });
    }

    public function changeStatus(Store $store, Employee $employee, array $data, ?Request $request = null): Employee
    {
        $this->assertEmployeeInStore($store, $employee);

        return DB::transaction(function () use ($store, $employee, $data, $request) {
            $beforeSnapshot = $this->snapshotEmployee($this->loadEmployee($employee->fresh()));

            EmployeeStatusHistory::query()->create([
                'employee_id' => $employee->id,
                'status' => $data['status'],
                'effective_date' => $data['effective_date'] ?? now()->toDateString(),
                'store_id' => $store->id,
                'notes' => $data['notes'] ?? null,
            ]);

            $actorUserId = Auth::id();
            $this->createAuditLog($employee, $actorUserId, 'status_change', [
                'store_number' => $store->store_number,
                'status' => $data['status'],
                'effective_date' => $data['effective_date'] ?? null,
                'payload' => $this->normalizeAuditPayload($data),
            ]);

            $loadedEmployee = $this->loadEmployee($employee->fresh());

            // Same ordering as create(): external systems first, rollback on failure.
            $this->pushToExternalSystems($loadedEmployee, $store);
            $loadedEmployee = $this->loadEmployee($employee->fresh());

            $afterSnapshot = $this->snapshotEmployee($loadedEmployee);

            $changedFields = ModelChangeSet::fromArrays(
                $beforeSnapshot,
                $afterSnapshot,
                $this->snapshotChangeKeys($beforeSnapshot, $afterSnapshot)
            );

            if ($changedFields !== []) {
                $this->recordEvent('hiring.v1.employee.updated', [
                    'employee_id' => $employee->id,
                    'store_number' => $store->store_number,
                    'changed_fields' => $changedFields,
                ], $request);
            }

            return $loadedEmployee;
        });
    }

    public function loadForStore(Store $store, Employee $employee): Employee
    {
        $this->assertEmployeeInStore($store, $employee);

        return $this->loadEmployee($employee);
    }

    public function assertEmployeeInStore(Store $store, Employee $employee): void
    {
        $latestStoreId = EmployeeStore::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->value('store_id');

        if ($latestStoreId === null || (int) $latestStoreId !== $store->id) {
            throw (new ModelNotFoundException())->setModel(Employee::class, [$employee->id]);
        }
    }

    /**
     * Public because `hiring:republish-employees` builds the same snapshot for
     * its backfill events. This eager-load list IS the wire shape consumed by
     * OperationsPizza, so there must be exactly one copy of it.
     */
    public function loadEmployee(Employee $employee): Employee
    {
        $employee->load([
            'statusHistories.store',
            'payHistories',
            'contacts',
            'addresses',
            'availabilityDays.times',
            'financialInfos',
            'ids.idType',
            'obsession',
            'positions.position',
            'stores.store',
            'maritals.maritalStatus',
            'attachments.attachmentType',
        ]);

        return $this->sortRelationsByEffectiveDate($employee);
    }

    private function sortRelationsByEffectiveDate(Employee $employee): Employee
    {
        if ($employee->relationLoaded('statusHistories')) {
            $employee->setRelation('statusHistories', $this->sortedByEffectiveDate($employee->statusHistories));
        }

        if ($employee->relationLoaded('payHistories')) {
            $employee->setRelation('payHistories', $this->sortedByEffectiveDate($employee->payHistories));
        }

        if ($employee->relationLoaded('financialInfos')) {
            $employee->setRelation('financialInfos', $this->sortedByEffectiveDate($employee->financialInfos));
        }

        if ($employee->relationLoaded('positions')) {
            $employee->setRelation('positions', $this->sortedByEffectiveDate($employee->positions));
        }

        if ($employee->relationLoaded('stores')) {
            $employee->setRelation('stores', $this->sortedByEffectiveDate($employee->stores));
        }

        if ($employee->relationLoaded('maritals')) {
            $employee->setRelation('maritals', $this->sortedByEffectiveDate($employee->maritals));
        }

        return $employee;
    }

    private function sortedByEffectiveDate($collection)
    {
        if ($collection->isEmpty()) {
            return $collection;
        }

        return $collection->sort(function ($left, $right) {
            $leftDate = $left->effective_date instanceof DateTimeInterface
                ? $left->effective_date->getTimestamp()
                : 0;
            $rightDate = $right->effective_date instanceof DateTimeInterface
                ? $right->effective_date->getTimestamp()
                : 0;

            if ($leftDate === $rightDate) {
                return $right->id <=> $left->id;
            }

            return $rightDate <=> $leftDate;
        })->values();
    }

    private function syncStoreAssignments(Employee $employee, Store $currentStore, array $rows): void
    {
        if ($rows === []) {
            $rows = [
                [
                    'store_id' => $currentStore->id,
                    'effective_date' => now()->toDateString(),
                ]
            ];
        }

        EmployeeStore::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeStore::query()->create([
                'employee_id' => $employee->id,
                'store_id' => $row['store_id'] ?? $currentStore->id,
                'effective_date' => $row['effective_date'] ?? now()->toDateString(),
            ]);
        }
    }

    private function syncStatusHistory(Employee $employee, Store $store, array $rows): void
    {
        if ($rows === []) {
            $rows = [
                [
                    'status' => 'hired',
                    'effective_date' => now()->toDateString(),
                    'store_id' => $store->id,
                ]
            ];
        }

        EmployeeStatusHistory::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeStatusHistory::query()->create([
                'employee_id' => $employee->id,
                'status' => $row['status'],
                'effective_date' => $row['effective_date'] ?? now()->toDateString(),
                'store_id' => $row['store_id'] ?? $store->id,
                'notes' => $row['notes'] ?? null,
            ]);
        }
    }

    private function syncPayHistory(Employee $employee, array $rows): void
    {
        EmployeePayHistory::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeePayHistory::query()->create([
                'employee_id' => $employee->id,
                'base_pay' => $row['base_pay'],
                'performance_pay' => $row['performance_pay'],
                'effective_date' => $row['effective_date'],
            ]);
        }
    }

    private function syncContacts(Employee $employee, array $rows): void
    {
        EmployeeContact::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeContact::query()->create([
                'employee_id' => $employee->id,
                'contact_name' => $row['contact_name'],
                'contact_type' => $row['contact_type'],
                'contact_value' => $row['contact_value'],
                'is_primary' => $row['is_primary'] ?? false,
            ]);
        }
    }

    private function syncAddresses(Employee $employee, array $rows): void
    {
        EmployeeAddress::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeAddress::query()->create([
                'employee_id' => $employee->id,
                'address_name' => $row['address_name'],
                'address_1' => $row['address_1'],
                'address_2' => $row['address_2'] ?? null,
                'city' => $row['city'],
                'state' => $row['state'],
                'zip_code' => $row['zip_code'],
                'country' => $row['country'] ?? 'US',
                'is_primary' => $row['is_primary'] ?? false,
            ]);
        }
    }

    private function syncAvailability(Employee $employee, array $rows): void
    {
        $dayIds = EmployeeAvailabilityDay::query()
            ->where('employee_id', $employee->id)
            ->pluck('id');

        if ($dayIds->isNotEmpty()) {
            EmployeeAvailabilityTime::query()->whereIn('availability_day_id', $dayIds)->delete();
        }

        EmployeeAvailabilityDay::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            $day = EmployeeAvailabilityDay::query()->create([
                'employee_id' => $employee->id,
                'day_of_week' => $row['day_of_week'],
                'shift_type' => $row['shift_type'],
            ]);

            foreach (($row['times'] ?? []) as $time) {
                EmployeeAvailabilityTime::query()->create([
                    'availability_day_id' => $day->id,
                    'available_from' => $time['available_from'],
                    'available_to' => $time['available_to'],
                ]);
            }
        }
    }

    private function syncFinancialInfo(Employee $employee, array $rows): void
    {
        EmployeeFinancialInfo::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeFinancialInfo::query()->create([
                'employee_id' => $employee->id,
                'account_number' => $row['account_number'],
                'routing_number' => $row['routing_number'],
                'account_type' => $row['account_type'],
                'effective_date' => $row['effective_date'],
            ]);
        }
    }

    private function syncEmployeeIds(Employee $employee, array $rows): void
    {
        EmployeeId::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeId::query()->create([
                'employee_id' => $employee->id,
                'id_type_id' => $row['id_type_id'],
                'id_value' => $row['id_value'],
            ]);
        }
    }

    private function syncObsession(Employee $employee, ?array $row): void
    {
        $existingObsession = EmployeeObsession::query()
            ->where('employee_id', $employee->id)
            ->first();

        if ($row === null) {
            if ($existingObsession?->image_path) {
                $this->deleteFileAfterCommit($existingObsession->image_path);
            }

            EmployeeObsession::query()->where('employee_id', $employee->id)->delete();

            return;
        }

        $imagePath = $existingObsession?->image_path;

        if (isset($row['image']) && $row['image'] instanceof UploadedFile) {
            if ($existingObsession?->image_path) {
                $this->deleteFileAfterCommit($existingObsession->image_path);
            }

            $imagePath = $row['image']->store('employee-obsessions/' . $employee->id, 'public');
        }

        EmployeeObsession::query()->updateOrCreate(
            ['employee_id' => $employee->id],
            [
                't_shirt' => $row['t_shirt'] ?? null,
                'birth_date' => $row['birth_date'],
                'image_path' => $imagePath,
                'religion' => $row['religion'] ?? null,
                'race' => $row['race'] ?? null,
                'notes' => $row['notes'] ?? null,
            ]
        );
    }

    private function syncPositions(Employee $employee, array $rows): void
    {
        EmployeePosition::query()->where('employee_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeePosition::query()->create([
                'employee_id' => $employee->id,
                'position_id' => $row['position_id'],
                'effective_date' => $row['effective_date'],
            ]);
        }
    }

    private function syncMarital(Employee $employee, array $rows): void
    {
        EmployeeMarital::query()->where('emp_id', $employee->id)->delete();

        foreach ($rows as $row) {
            EmployeeMarital::query()->create([
                'emp_id' => $employee->id,
                'marital_id' => $row['marital_id'],
                'effective_date' => $row['effective_date'],
            ]);
        }
    }

    private function syncAttachments(Employee $employee, array $rows): void
    {
        $existingAttachments = EmployeeAttachment::query()->where('emp_id', $employee->id)->get();

        foreach ($existingAttachments as $attachment) {
            if ($attachment->file_path) {
                $this->deleteFileAfterCommit($attachment->file_path);
            }
        }

        EmployeeAttachment::query()->where('emp_id', $employee->id)->delete();

        foreach ($rows as $row) {
            $storedPath = $row['file']->store('employee-attachments/' . $employee->id, 'public');

            EmployeeAttachment::query()->create([
                'emp_id' => $employee->id,
                'type_id' => $row['type_id'],
                'file_path' => $storedPath,
                'original_name' => $row['file']->getClientOriginalName(),
                'mime_type' => $row['file']->getClientMimeType(),
                'file_size' => $row['file']->getSize(),
            ]);
        }
    }

    private function createAuditLog(Employee $employee, ?int $actorUserId, string $action, array $details): void
    {
        if ($actorUserId === null) {
            return;
        }

        AuditLog::query()->create([
            'user_id' => $actorUserId,
            'employee_id' => $employee->id,
            'action' => $action,
            'action_details' => $details,
        ]);
    }

    private function recordEvent(string $subject, array $data, ?Request $request = null): void
    {
        $factory = app(HiringEventFactory::class);
        $outbox = app(HiringOutboxService::class);

        $envelope = $factory->make($subject, $data, $request);
        $row = $outbox->record($subject, $envelope);

        PublishOutboxEventJob::dispatch($row->id);
    }

    /**
     * Public for the same reason as loadEmployee(): the republish backfill must
     * emit a byte-identical payload to a real `employee.created`.
     */
    public function snapshotEmployee(Employee $employee): array
    {
        return $employee->toArray();
    }

    private function snapshotChangeKeys(array $before, array $after): array
    {
        return array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
    }

    /**
     * The audit copy of an employee create/update payload: everything the
     * request carried, except the SSN, which is kept masked (last four only).
     */
    private function employeeAuditPayload(array $data): array
    {
        $payload = $this->normalizeAuditPayload($data);

        if (isset($payload['ssn']) && is_string($payload['ssn']) && $payload['ssn'] !== '') {
            $payload['ssn'] = DocumentSigningService::maskSsn($payload['ssn']);
        }

        return $payload;
    }

    private function normalizeAuditPayload(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeAuditPayload($item);
            }

            return $normalized;
        }

        if ($value instanceof UploadedFile) {
            return [
                'original_name' => $value->getClientOriginalName(),
                'mime_type' => $value->getClientMimeType(),
                'file_size' => $value->getSize(),
            ];
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_class($value);
        }

        return $value;
    }
}
