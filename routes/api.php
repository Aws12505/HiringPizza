<?php

use App\Http\Controllers\Api\ReportDatasetController;
use App\Http\Controllers\Api\V1\ApplicantController;
use App\Http\Controllers\Api\V1\ApplicantDocumentController;
use App\Http\Controllers\Api\V1\ApplicantHireController;
use App\Http\Controllers\Api\V1\ApplicantMessageController;
use App\Http\Controllers\Api\V1\CalendarFeedController;
use App\Http\Controllers\Api\V1\DocumentTemplateController;
use App\Http\Controllers\Api\V1\EmployeeMetricController;
use App\Http\Controllers\Api\V1\EmployeeWorkflowController;
use App\Http\Controllers\Api\V1\HiringAutomationController;
use App\Http\Controllers\Api\V1\HiringRequestController;
use App\Http\Controllers\Api\V1\HiringSetupController;
use App\Http\Controllers\Api\V1\HiringWorkflowController;
use App\Http\Controllers\Api\V1\InterviewBookingController;
use App\Http\Controllers\Api\V1\InterviewSlotController;
use App\Http\Controllers\Api\V1\JobOpeningController;
use App\Http\Controllers\Api\V1\LaborController;
use App\Http\Controllers\Api\V1\ManagerDashboardController;
use App\Http\Controllers\Api\V1\MessageTemplateController;
use App\Http\Controllers\Api\V1\Public\PublicApplicantController;
use App\Http\Controllers\Api\V1\Public\PublicApplyController;
use App\Http\Controllers\Api\V1\Public\PublicDocumentController;
use App\Http\Controllers\Api\V1\Public\PublicInterviewController;
use App\Http\Controllers\Api\V1\ReferenceCatalogController;
use App\Http\Controllers\Api\V1\SeparationRequestController;
use App\Http\Controllers\Api\V1\ShirtCatalogController;
use App\Http\Controllers\Api\V1\ShirtMilestoneController;
use App\Http\Controllers\Api\V1\WorkflowRequestController;
use App\Reports\ReportDatasets;
use Illuminate\Support\Facades\Route;

/*
| Rate limits (AppServiceProvider): `throttle:api` sits next to every
| auth.token.store and runs ahead of the pizzasys call. Reports add their own
| tier on top; the auth.secret.key exports are counted per secret + IP.
*/

Route::get('employees/export/csv', [EmployeeWorkflowController::class, 'export'])
    ->name('api.v1.stores.employees.export')->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);

Route::get('/average-hourly-pay/{store}/{date}', [ManagerDashboardController::class, 'averageHourlyPay'])
    ->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);

Route::get('high-hours-employees/{store}/{date}', [ManagerDashboardController::class, 'highHoursEmployees'])
    ->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);

Route::get('employees/tenure/export/csv', [EmployeeWorkflowController::class, 'exportTenure'])
    ->name('api.v1.employees.tenure.export')->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);

Route::get('employees/separation-statuses/export/csv', [EmployeeWorkflowController::class, 'exportSeparationStatusHistory'])
    ->name('api.v1.employees.separation-statuses.export')->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);

// Every hire (hired/rehired entry) with phone, avg weekly hours over the first 8
// weeks and latest hours. Optional: store_number, from, to (the hire date range).
Route::get('employees/hire-hours/export/csv', [EmployeeWorkflowController::class, 'exportHireHours'])
    ->name('api.v1.employees.hire-hours.export')->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);

Route::get('employees/hiring-temp-bernard/export/csv', [EmployeeWorkflowController::class, 'exportHiringTempBernard'])->name('api.v1.employees.hiring-temp-bernard.export')->middleware(['throttle:service-secret', 'throttle:api-export', 'auth.secret.key']);

// The report dataset contract, the same in every service: the catalog, and one
// literal query route per dataset (never a {key} parameter), so each dataset
// has its own pizzasys auth rule. At the API root, outside v1. The body's
// `stores` are store codes. Dataset queries sit on the heavy tier.
Route::get('report-datasets', [ReportDatasetController::class, 'catalog'])->middleware(['throttle:api', 'auth.token.store']);
foreach (ReportDatasets::DATASETS as $dataset) {
    Route::post('report-datasets/'.$dataset::KEY.'/query', [ReportDatasetController::class, 'query'])
        ->defaults('dataset', $dataset::KEY)->middleware(['throttle:api', 'throttle:api-heavy', 'auth.token.store']);
}

Route::prefix('v1')->middleware(['throttle:api', 'auth.token.store'])->group(function (): void {
    Route::post('employee-metrics/import', [EmployeeMetricController::class, 'import'])
        ->name('api.v1.employee-metrics.import');

    Route::get('employee-metrics', [EmployeeMetricController::class, 'index'])
        ->name('api.v1.employee-metrics.index');

    Route::get('reference-catalog', [ReferenceCatalogController::class, 'index'])
        ->name('api.v1.reference-catalog.index');

    Route::put('reference-catalog', [ReferenceCatalogController::class, 'sync'])
        ->name('api.v1.reference-catalog.sync');

    // Labor report for any stores over any inclusive range (Business Reports):
    // stores[] query param (store numbers, or stores[]=all), start_date, end_date.
    // Literal path, so it must stay above reports/{store}/{date}.
    Route::get('reports/labor', [LaborController::class, 'range'])
        ->middleware('throttle:api-heavy-multi')
        ->name('api.v1.reports.labor');

    // Total payroll per store and week (payroll weeks model) — Business Reports'
    // final labor. Literal path, so it must stay above reports/{store}/{date}.
    Route::get('reports/payroll-weeks', [LaborController::class, 'payrollWeeks'])
        ->name('api.v1.reports.payroll-weeks');

    // Combined manager-dashboard page report (one call instead of three).
    Route::get('reports/{store}/{date}', [ManagerDashboardController::class, 'reports'])
        ->where(['date' => '[0-9]{4}-[0-9]{2}-[0-9]{2}'])
        ->middleware('throttle:api-heavy')
        ->name('api.v1.reports.show');

    Route::get('employees', [EmployeeWorkflowController::class, 'indexGlobal'])
        ->name('api.v1.employees.index');

    Route::get('requests', [WorkflowRequestController::class, 'indexGlobal'])
        ->name('api.v1.requests.index');

    // Employee Shirt Milestones — the store manager's queue across several
    // stores in one call (storeIds[] = store numbers), same as requests above.
    // Deliberately NOT under shirt-milestones: that name is the fulfilment
    // side's, which the auth server grants by role, not per store.
    Route::get('store-shirt-milestones', [ShirtMilestoneController::class, 'indexForStores'])
        ->name('api.v1.store-shirt-milestones.index');
    // Unified calendar feed. Stores are in the query (stores=a,b), not the path:
    // the pizzasys rule must read store_id_sources.query ["stores"] with policy "all".
    Route::get('calendar/feed', CalendarFeedController::class)
        ->name('api.v1.calendar.feed');

    Route::prefix('stores/{storeId}')
        ->where(['storeId' => '[A-Za-z0-9_-]+'])
        ->group(function (): void {
            Route::get('employees', [EmployeeWorkflowController::class, 'index'])
                ->name('api.v1.stores.employees.index');

            Route::post('employees', [EmployeeWorkflowController::class, 'store'])
                ->name('api.v1.stores.employees.store');

            Route::get('employees/{employee}', [EmployeeWorkflowController::class, 'show'])
                ->name('api.v1.stores.employees.show');

            // Full employee info + operational history (all metric/column values
            // ever recorded for the employee). Pass ?paginated=1 to paginate.
            Route::get('employees/{employee}/operational', [EmployeeWorkflowController::class, 'operational'])
                ->middleware('throttle:api-heavy')
                ->name('api.v1.stores.employees.operational');

            Route::post('employees/{employee}', [EmployeeWorkflowController::class, 'update'])
                ->name('api.v1.stores.employees.update');

            Route::patch('employees/{employee}/status', [EmployeeWorkflowController::class, 'changeStatus'])
                ->name('api.v1.stores.employees.change-status');

            // Separation Request Workflow
            Route::get('requests', [WorkflowRequestController::class, 'index'])
                ->name('api.v1.stores.requests.index');

            Route::post('separation-requests', [SeparationRequestController::class, 'store'])
                ->name('api.v1.stores.separation-requests.store');

            Route::post('separation-requests/{separationRequest}/decision', [SeparationRequestController::class, 'decide'])
                ->name('api.v1.stores.separation-requests.decide');

            // Manager Dashboard
            Route::get('manager-dashboard/{date}', [ManagerDashboardController::class, 'show'])
                ->where(['date' => '[0-9]{4}-[0-9]{2}-[0-9]{2}'])
                ->name('api.v1.stores.manager-dashboard.show');

            // Labor report: store-wide headcount/tenure/turnover/labor snapshot for the
            // business week containing {date}, plus trailing-week trend context.
            // Override the trend window with ?trend_weeks= (default 6, max 12).
            Route::get('labor/{date}', [LaborController::class, 'show'])
                ->where(['date' => '[0-9]{4}-[0-9]{2}-[0-9]{2}'])
                ->middleware('throttle:api-heavy')
                ->name('api.v1.stores.labor.show');

            // Hiring Request Workflow
            Route::post('hiring-requests', [HiringRequestController::class, 'store'])
                ->name('api.v1.stores.hiring-requests.store');

            Route::post('hiring-requests/{hiringRequest}/decision', [HiringRequestController::class, 'decide'])
                ->name('api.v1.stores.hiring-requests.decide');

            // Employee Shirt Milestones — the store manager's side.
            // Every completed month of tenure opens one of these; the manager
            // fills in the shirt form and it moves on to the fulfilment queue.
            Route::get('shirt-milestones', [ShirtMilestoneController::class, 'index'])
                ->name('api.v1.stores.shirt-milestones.index');

            // Create and fill in one call, for giving someone a shirt without
            // waiting for a month to come around.
            Route::post('shirt-milestones', [ShirtMilestoneController::class, 'store'])
                ->name('api.v1.stores.shirt-milestones.store');

            Route::get('shirt-milestones/{shirtMilestone}', [ShirtMilestoneController::class, 'show'])
                ->whereNumber('shirtMilestone')
                ->name('api.v1.stores.shirt-milestones.show');

            Route::post('shirt-milestones/{shirtMilestone}/entry', [ShirtMilestoneController::class, 'entry'])
                ->whereNumber('shirtMilestone')
                ->name('api.v1.stores.shirt-milestones.entry');

            // How many shirts this employee has received so far, plus detail.
            Route::get('employees/{employee}/shirts', [ShirtMilestoneController::class, 'employeeHistory'])
                ->whereNumber('employee')
                ->name('api.v1.stores.employees.shirts');

            // Hiring workflow (applicant tracking). See docs/hiring-workflow.md.
            // Openings
            Route::get('openings', [JobOpeningController::class, 'index'])
                ->name('api.v1.stores.openings.index');
            Route::post('openings', [JobOpeningController::class, 'store'])
                ->name('api.v1.stores.openings.store');
            Route::get('openings/{opening}', [JobOpeningController::class, 'show'])
                ->whereNumber('opening')->name('api.v1.stores.openings.show');
            Route::put('openings/{opening}', [JobOpeningController::class, 'update'])
                ->whereNumber('opening')->name('api.v1.stores.openings.update');
            Route::post('openings/{opening}/status', [JobOpeningController::class, 'status'])
                ->whereNumber('opening')->name('api.v1.stores.openings.status');

            // Applicants
            Route::get('applicants', [ApplicantController::class, 'index'])
                ->name('api.v1.stores.applicants.index');
            Route::get('applicants/{applicant}', [ApplicantController::class, 'show'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.show');
            Route::post('applicants/{applicant}/move', [ApplicantController::class, 'move'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.move');
            Route::post('applicants/{applicant}/reject', [ApplicantController::class, 'reject'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.reject');
            Route::post('applicants/{applicant}/notes', [ApplicantController::class, 'note'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.note');
            Route::post('applicants/{applicant}/owner', [ApplicantController::class, 'owner'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.owner');
            Route::get('applicants/{applicant}/resume', [ApplicantController::class, 'resume'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.resume');
            // Answer keys are question keys, e.g. "work_permit".
            Route::get('applicants/{applicant}/answers/{key}/file', [ApplicantController::class, 'answerFile'])
                ->whereNumber('applicant')->where('key', '[A-Za-z0-9_]+')
                ->name('api.v1.stores.applicants.answers.file');

            // Applicant email
            Route::post('applicants/{applicant}/email', [ApplicantMessageController::class, 'send'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.email');
            Route::post('applicants/{applicant}/portal-link', [ApplicantMessageController::class, 'portalLink'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.portal-link');

            // Interviews
            Route::get('interview-slots', [InterviewSlotController::class, 'index'])
                ->name('api.v1.stores.interview-slots.index');
            Route::post('interview-slots', [InterviewSlotController::class, 'store'])
                ->name('api.v1.stores.interview-slots.store');
            Route::put('interview-slots/{slot}', [InterviewSlotController::class, 'update'])
                ->whereNumber('slot')->name('api.v1.stores.interview-slots.update');
            Route::delete('interview-slots/{slot}', [InterviewSlotController::class, 'destroy'])
                ->whereNumber('slot')->name('api.v1.stores.interview-slots.destroy');
            Route::post('applicants/{applicant}/bookings', [InterviewBookingController::class, 'store'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.bookings.store');
            Route::post('interview-bookings/{booking}/outcome', [InterviewBookingController::class, 'outcome'])
                ->whereNumber('booking')->name('api.v1.stores.interview-bookings.outcome');

            // Documents and hire
            Route::post('applicants/{applicant}/documents', [ApplicantDocumentController::class, 'send'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.documents.send');
            Route::get('applicants/{applicant}/documents/{document}/pdf', [ApplicantDocumentController::class, 'pdf'])
                ->whereNumber(['applicant', 'document'])->name('api.v1.stores.applicants.documents.pdf');
            Route::get('applicants/{applicant}/documents/{document}/files/{key}', [ApplicantDocumentController::class, 'file'])
                ->whereNumber(['applicant', 'document'])
                ->where(['key' => '[A-Za-z0-9_-]+'])
                ->name('api.v1.stores.applicants.documents.file');
            Route::post('applicants/{applicant}/hire', [ApplicantHireController::class, 'hire'])
                ->whereNumber('applicant')->name('api.v1.stores.applicants.hire');
        });

    // Employee Shirt Milestones — the fulfilment side, which works across every
    // store. Authorization is the auth server's call, same as every other route
    // here: auth.token.store sends it the route name and method and requires
    // ext.authorized back.
    Route::get('shirt-milestones', [ShirtMilestoneController::class, 'indexGlobal'])
        ->name('api.v1.shirt-milestones.index');

    Route::get('shirt-milestones/{shirtMilestone}', [ShirtMilestoneController::class, 'showGlobal'])
        ->whereNumber('shirtMilestone')
        ->name('api.v1.shirt-milestones.show');

    Route::post('shirt-milestones/{shirtMilestone}/order', [ShirtMilestoneController::class, 'order'])
        ->whereNumber('shirtMilestone')
        ->name('api.v1.shirt-milestones.order');

    Route::patch('shirt-milestones/{shirtMilestone}/delivery-date', [ShirtMilestoneController::class, 'updateDeliveryDate'])
        ->whereNumber('shirtMilestone')
        ->name('api.v1.shirt-milestones.delivery-date');

    Route::post('shirt-milestones/{shirtMilestone}/deliver', [ShirtMilestoneController::class, 'deliver'])
        ->whereNumber('shirtMilestone')
        ->name('api.v1.shirt-milestones.deliver');

    Route::post('shirt-milestones/{shirtMilestone}/cancel', [ShirtMilestoneController::class, 'cancel'])
        ->whereNumber('shirtMilestone')
        ->name('api.v1.shirt-milestones.cancel');

    // The single catalogue read: colours, logos and templates in one call, for
    // the entry form and its live preview. Pass ?include_inactive=1 for the
    // management view, which also needs the deactivated rows.
    Route::get('shirt-catalog', [ShirtCatalogController::class, 'catalog'])
        ->name('api.v1.shirt-catalog.index');

    // Catalogue management. DELETE deactivates, never removes — milestones
    // reference these rows historically.
    Route::post('shirt-colors', [ShirtCatalogController::class, 'storeColor'])
        ->name('api.v1.shirt-colors.store');
    Route::put('shirt-colors/{color}', [ShirtCatalogController::class, 'updateColor'])
        ->whereNumber('color')->name('api.v1.shirt-colors.update');
    Route::delete('shirt-colors/{color}', [ShirtCatalogController::class, 'destroyColor'])
        ->whereNumber('color')->name('api.v1.shirt-colors.destroy');

    Route::post('shirt-logos', [ShirtCatalogController::class, 'storeLogo'])
        ->name('api.v1.shirt-logos.store');
    Route::post('shirt-logos/{logo}', [ShirtCatalogController::class, 'updateLogo'])
        ->whereNumber('logo')->name('api.v1.shirt-logos.update');
    Route::delete('shirt-logos/{logo}', [ShirtCatalogController::class, 'destroyLogo'])
        ->whereNumber('logo')->name('api.v1.shirt-logos.destroy');

    Route::post('shirt-templates', [ShirtCatalogController::class, 'storeTemplate'])
        ->name('api.v1.shirt-templates.store');
    Route::post('shirt-templates/{template}', [ShirtCatalogController::class, 'updateTemplate'])
        ->whereNumber('template')->name('api.v1.shirt-templates.update');
    Route::delete('shirt-templates/{template}', [ShirtCatalogController::class, 'destroyTemplate'])
        ->whereNumber('template')->name('api.v1.shirt-templates.destroy');

    // Hiring workflow (applicant tracking), across stores / setup. Literal
    // paths first, then the {param} ones. See docs/hiring-workflow.md.
    Route::get('openings', [JobOpeningController::class, 'indexGlobal'])
        ->name('api.v1.openings.index');
    Route::get('applicants', [ApplicantController::class, 'indexGlobal'])
        ->name('api.v1.applicants.index');
    Route::get('interview-slots', [InterviewSlotController::class, 'indexGlobal'])
        ->name('api.v1.interview-slots.index');
    Route::get('hiring-setup', [HiringSetupController::class, 'catalog'])
        ->name('api.v1.hiring-setup.index');

    Route::post('hiring-workflows', [HiringWorkflowController::class, 'store'])
        ->name('api.v1.hiring-workflows.store');
    Route::put('hiring-workflows/{workflow}', [HiringWorkflowController::class, 'update'])
        ->whereNumber('workflow')->name('api.v1.hiring-workflows.update');
    Route::delete('hiring-workflows/{workflow}', [HiringWorkflowController::class, 'destroy'])
        ->whereNumber('workflow')->name('api.v1.hiring-workflows.destroy');
    Route::put('hiring-workflows/{workflow}/stages/{stage}/automations', [HiringAutomationController::class, 'sync'])
        ->whereNumber(['workflow', 'stage'])->name('api.v1.hiring-workflows.stages.automations.sync');

    Route::post('message-templates', [MessageTemplateController::class, 'store'])
        ->name('api.v1.message-templates.store');
    Route::put('message-templates/{template}', [MessageTemplateController::class, 'update'])
        ->whereNumber('template')->name('api.v1.message-templates.update');
    Route::delete('message-templates/{template}', [MessageTemplateController::class, 'destroy'])
        ->whereNumber('template')->name('api.v1.message-templates.destroy');

    Route::post('document-templates', [DocumentTemplateController::class, 'store'])
        ->name('api.v1.document-templates.store');
    Route::put('document-templates/{template}', [DocumentTemplateController::class, 'update'])
        ->whereNumber('template')->name('api.v1.document-templates.update');
    Route::delete('document-templates/{template}', [DocumentTemplateController::class, 'destroy'])
        ->whereNumber('template')->name('api.v1.document-templates.destroy');
});

// The public apply pages and the applicant portal: no auth.token.store and no
// pizzasys rule. The applicant's secret portal token in the path is the only
// credential, and the limits are per IP (AppServiceProvider).
Route::prefix('v1/public')
    ->middleware('throttle:public')
    ->where(['slug' => '[A-Za-z0-9_-]+', 'token' => '[A-Za-z0-9]+'])
    ->group(function (): void {
        Route::get('openings/{slug}', [PublicApplyController::class, 'opening'])
            ->name('api.v1.public.openings.show');
        Route::post('openings/{slug}/apply', [PublicApplyController::class, 'apply'])
            ->middleware('throttle:public-apply')
            ->name('api.v1.public.openings.apply');

        Route::get('applicant/{token}', [PublicApplicantController::class, 'show'])
            ->name('api.v1.public.applicant.show');
        Route::post('applicant/{token}/answers', [PublicApplicantController::class, 'answers'])
            ->name('api.v1.public.applicant.answers');
        Route::post('applicant/{token}/withdraw', [PublicApplicantController::class, 'withdraw'])
            ->name('api.v1.public.applicant.withdraw');

        Route::get('applicant/{token}/slots', [PublicInterviewController::class, 'slots'])
            ->name('api.v1.public.applicant.slots');
        Route::post('applicant/{token}/bookings', [PublicInterviewController::class, 'book'])
            ->name('api.v1.public.applicant.bookings.store');
        Route::post('applicant/{token}/bookings/{booking}/cancel', [PublicInterviewController::class, 'cancel'])
            ->whereNumber('booking')->name('api.v1.public.applicant.bookings.cancel');

        Route::get('applicant/{token}/documents/{document}', [PublicDocumentController::class, 'show'])
            ->whereNumber('document')->name('api.v1.public.applicant.documents.show');
        Route::post('applicant/{token}/documents/{document}', [PublicDocumentController::class, 'submit'])
            ->whereNumber('document')->name('api.v1.public.applicant.documents.submit');
    });
