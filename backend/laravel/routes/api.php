<?php

use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BiteController;
use App\Http\Controllers\Api\BootstrapController;
use App\Http\Controllers\Api\BpController;
use App\Http\Controllers\Api\ChildController;
use App\Http\Controllers\Api\CommunityHealthServiceController;
use App\Http\Controllers\Api\LoginAttemptController;
use App\Http\Controllers\Api\MaternalController;
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\PurokController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VaccineInventoryController;
use App\Http\Middleware\AuthenticateApiSession;
use App\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'ok' => true,
        'service' => 'laravel',
    ]);
});

Route::middleware('web')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])->name('api.auth.login');

    Route::middleware(AuthenticateApiSession::class)->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('api.auth.me');
        Route::get('/bootstrap', BootstrapController::class)->name('api.bootstrap');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
            ->name('api.auth.password.update');

        Route::get('/puroks', [PurokController::class, 'index'])->name('api.puroks.index');
        Route::get('/puroks/{id}', [PurokController::class, 'show'])
            ->whereNumber('id')
            ->name('api.puroks.show');

        Route::get('/patients', [PatientController::class, 'index'])->name('api.patients.index');
        Route::post('/patients', [PatientController::class, 'store'])->name('api.patients.store');
        Route::get('/patients/{id}', [PatientController::class, 'show'])->whereNumber('id')->name('api.patients.show');
        Route::put('/patients/{id}', [PatientController::class, 'update'])->whereNumber('id')->name('api.patients.update');
        Route::delete('/patients/{id}', [PatientController::class, 'destroy'])->whereNumber('id')->name('api.patients.destroy');

        Route::get('/children', [ChildController::class, 'index'])->name('api.children.index');
        Route::post('/children', [ChildController::class, 'store'])->name('api.children.store');
        Route::get('/children/{id}', [ChildController::class, 'show'])->whereNumber('id')->name('api.children.show');
        Route::put('/children/{id}', [ChildController::class, 'update'])->whereNumber('id')->name('api.children.update');
        Route::delete('/children/{id}', [ChildController::class, 'destroy'])->whereNumber('id')->name('api.children.destroy');
        Route::get('/children/{id}/immunizations', [ChildController::class, 'immunizations'])
            ->whereNumber('id')->name('api.children.immunizations.index');
        Route::post('/children/{id}/immunizations', [ChildController::class, 'addImmunization'])
            ->whereNumber('id')->name('api.children.immunizations.store');
        Route::put('/immunizations/{id}', [ChildController::class, 'updateImmunization'])
            ->whereNumber('id')->name('api.immunizations.update');
        Route::delete('/immunizations/{id}', [ChildController::class, 'deleteImmunization'])
            ->whereNumber('id')->name('api.immunizations.destroy');

        Route::get('/vaccine-inventory', [VaccineInventoryController::class, 'index'])
            ->name('api.vaccine-inventory.index');
        Route::get('/vaccine-inventory/report.csv', [VaccineInventoryController::class, 'reportCsv'])
            ->name('api.vaccine-inventory.report');
        Route::get('/vaccine-inventory/items', [VaccineInventoryController::class, 'items'])
            ->name('api.vaccine-inventory.items');
        Route::get('/vaccine-inventory/schedule-rules', [VaccineInventoryController::class, 'rules'])
            ->name('api.vaccine-inventory.rules');
        Route::get('/vaccine-inventory/lots', [VaccineInventoryController::class, 'lots'])
            ->name('api.vaccine-inventory.lots');
        Route::post('/vaccine-inventory/administrations', [VaccineInventoryController::class, 'administer'])
            ->name('api.vaccine-inventory.administrations.store');

        Route::get('/maternal-records', [MaternalController::class, 'index'])->name('api.maternal.index');
        Route::post('/maternal-records', [MaternalController::class, 'store'])->name('api.maternal.store');
        Route::get('/maternal-records/{id}', [MaternalController::class, 'show'])->whereNumber('id')->name('api.maternal.show');
        Route::put('/maternal-records/{id}', [MaternalController::class, 'update'])->whereNumber('id')->name('api.maternal.update');
        Route::delete('/maternal-records/{id}', [MaternalController::class, 'destroy'])->whereNumber('id')->name('api.maternal.destroy');
        Route::get('/maternal-records/{id}/visits', [MaternalController::class, 'visits'])
            ->whereNumber('id')->name('api.maternal.visits.index');
        Route::post('/maternal-records/{id}/visits', [MaternalController::class, 'addVisit'])
            ->whereNumber('id')->name('api.maternal.visits.store');
        Route::put('/prenatal-visits/{id}', [MaternalController::class, 'updateVisit'])
            ->whereNumber('id')->name('api.prenatal-visits.update');
        Route::delete('/prenatal-visits/{id}', [MaternalController::class, 'deleteVisit'])
            ->whereNumber('id')->name('api.prenatal-visits.destroy');

        Route::get('/bp-records', [BpController::class, 'index'])->name('api.bp-records.index');
        Route::post('/bp-records', [BpController::class, 'store'])->name('api.bp-records.store');
        Route::get('/bp-records/{id}', [BpController::class, 'show'])->whereNumber('id')->name('api.bp-records.show');
        Route::put('/bp-records/{id}', [BpController::class, 'update'])->whereNumber('id')->name('api.bp-records.update');
        Route::delete('/bp-records/{id}', [BpController::class, 'destroy'])->whereNumber('id')->name('api.bp-records.destroy');

        Route::get('/animal-bite-cases', [BiteController::class, 'index'])->name('api.bites.index');
        Route::post('/animal-bite-cases', [BiteController::class, 'store'])->name('api.bites.store');
        Route::get('/animal-bite-cases/{id}', [BiteController::class, 'show'])->whereNumber('id')->name('api.bites.show');
        Route::put('/animal-bite-cases/{id}', [BiteController::class, 'update'])->whereNumber('id')->name('api.bites.update');
        Route::delete('/animal-bite-cases/{id}', [BiteController::class, 'destroy'])->whereNumber('id')->name('api.bites.destroy');
        Route::get('/animal-bite-cases/{id}/pep-doses', [BiteController::class, 'doses'])
            ->whereNumber('id')->name('api.bites.doses.index');
        Route::post('/animal-bite-cases/{id}/pep-doses', [BiteController::class, 'addDose'])
            ->whereNumber('id')->name('api.bites.doses.store');
        Route::put('/pep-doses/{id}', [BiteController::class, 'updateDose'])
            ->whereNumber('id')->name('api.pep-doses.update');
        Route::delete('/pep-doses/{id}', [BiteController::class, 'deleteDose'])
            ->whereNumber('id')->name('api.pep-doses.destroy');

        Route::get('/referrals', [ReferralController::class, 'index'])->name('api.referrals.index');
        Route::post('/referrals', [ReferralController::class, 'store'])->name('api.referrals.store');
        Route::get('/referrals/{id}', [ReferralController::class, 'show'])->whereNumber('id')->name('api.referrals.show');
        Route::put('/referrals/{id}', [ReferralController::class, 'update'])->whereNumber('id')->name('api.referrals.update');
        Route::delete('/referrals/{id}', [ReferralController::class, 'destroy'])->whereNumber('id')->name('api.referrals.destroy');

        Route::get('/analytics/overview', [ReportsController::class, 'overview'])->name('api.analytics.overview');
        Route::get('/analytics/puroks', [ReportsController::class, 'puroks'])->name('api.analytics.puroks');
        Route::get('/analytics/immunization', [ReportsController::class, 'immunization'])->name('api.analytics.immunization');
        Route::get('/analytics/maternal', [ReportsController::class, 'maternal'])->name('api.analytics.maternal');
        Route::get('/analytics/blood-pressure', [ReportsController::class, 'bloodPressure'])->name('api.analytics.blood-pressure');
        Route::get('/analytics/animal-bite', [ReportsController::class, 'animalBite'])->name('api.analytics.animal-bite');
        Route::get('/analytics/bhw-workload', [ReportsController::class, 'bhwWorkload'])->name('api.analytics.bhw-workload');
        Route::get('/analytics/prescriptive', [ReportsController::class, 'prescriptive'])->name('api.analytics.prescriptive');
        Route::get('/analytics/drilldown', [ReportsController::class, 'drilldown'])->name('api.analytics.drilldown');
        Route::get('/reports/{type}', [ReportsController::class, 'report'])
            ->whereIn('type', ['patients', 'maternal', 'immunization', 'blood-pressure', 'animal-bites', 'referrals', 'puroks', 'follow-ups', 'bhw-workload'])
            ->name('api.reports.export');

        Route::get('/community-services/inventory/medicine-lots', [CommunityHealthServiceController::class, 'medicineLots'])
            ->name('api.community-services.medicine-lots');
        Route::get('/community-services/{service}/beneficiaries', [CommunityHealthServiceController::class, 'beneficiaries'])
            ->where('service', 'tuli|dental|blood-letting|free-medicine|family-planning')->name('api.community-services.beneficiaries.index');
        Route::post('/community-services/{service}/beneficiaries', [CommunityHealthServiceController::class, 'registerBeneficiary'])
            ->where('service', 'tuli|dental|blood-letting|free-medicine|family-planning')->name('api.community-services.beneficiaries.store');
        Route::put('/community-services/{service}/beneficiaries/{id}', [CommunityHealthServiceController::class, 'updateBeneficiary'])
            ->where(['service' => 'tuli|dental|blood-letting|free-medicine|family-planning', 'id' => '[0-9]+'])
            ->name('api.community-services.beneficiaries.update');
        Route::delete('/community-services/{service}/beneficiaries/{id}', [CommunityHealthServiceController::class, 'withdrawBeneficiary'])
            ->where(['service' => 'tuli|dental|blood-letting|free-medicine|family-planning', 'id' => '[0-9]+'])
            ->name('api.community-services.beneficiaries.destroy');
        Route::get('/community-services/{service}/records', [CommunityHealthServiceController::class, 'records'])
            ->where('service', 'tuli|dental|blood-letting|free-medicine|family-planning')->name('api.community-services.records.index');
        Route::post('/community-services/{service}/records', [CommunityHealthServiceController::class, 'storeRecord'])
            ->where('service', 'tuli|dental|blood-letting|free-medicine|family-planning')->name('api.community-services.records.store');
        Route::put('/community-services/{service}/records/{id}', [CommunityHealthServiceController::class, 'updateRecord'])
            ->where(['service' => 'tuli|dental|blood-letting|free-medicine|family-planning', 'id' => '[0-9]+'])
            ->name('api.community-services.records.update');
        Route::delete('/community-services/{service}/records/{id}', [CommunityHealthServiceController::class, 'voidRecord'])
            ->where(['service' => 'tuli|dental|blood-letting|free-medicine|family-planning', 'id' => '[0-9]+'])
            ->name('api.community-services.records.destroy');

        Route::middleware(RequireAdmin::class)->group(function (): void {
            Route::post('/vaccine-inventory/items', [VaccineInventoryController::class, 'storeItem'])
                ->name('api.vaccine-inventory.items.store');
            Route::put('/vaccine-inventory/items/{id}', [VaccineInventoryController::class, 'updateItem'])
                ->whereNumber('id')->name('api.vaccine-inventory.items.update');
            Route::post('/vaccine-inventory/schedule-rules', [VaccineInventoryController::class, 'storeRule'])
                ->name('api.vaccine-inventory.rules.store');
            Route::delete('/vaccine-inventory/schedule-rules/{id}', [VaccineInventoryController::class, 'deactivateRule'])
                ->whereNumber('id')->name('api.vaccine-inventory.rules.destroy');
            Route::post('/vaccine-inventory/lots', [VaccineInventoryController::class, 'receiveLot'])
                ->name('api.vaccine-inventory.lots.store');
            Route::post('/vaccine-inventory/lots/{id}/movements', [VaccineInventoryController::class, 'recordLotMovement'])
                ->whereNumber('id')->name('api.vaccine-inventory.movements.store');

            Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('api.audit-logs.index');
            Route::get('/login-attempts', [LoginAttemptController::class, 'index'])->name('api.login-attempts.index');

            Route::get('/users', [UserController::class, 'index'])->name('api.users.index');
            Route::post('/users', [UserController::class, 'store'])->name('api.users.store');
            Route::get('/users/{id}', [UserController::class, 'show'])
                ->whereNumber('id')
                ->name('api.users.show');
            Route::put('/users/{id}', [UserController::class, 'update'])
                ->whereNumber('id')
                ->name('api.users.update');
            Route::delete('/users/{id}', [UserController::class, 'destroy'])
                ->whereNumber('id')
                ->name('api.users.destroy');
            Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword'])
                ->whereNumber('id')
                ->name('api.users.password.reset');
            Route::put('/users/{id}/status', [UserController::class, 'setStatus'])
                ->whereNumber('id')
                ->name('api.users.status');

            Route::post('/puroks', [PurokController::class, 'store'])->name('api.puroks.store');
            Route::put('/puroks/{id}', [PurokController::class, 'update'])
                ->whereNumber('id')
                ->name('api.puroks.update');
            Route::delete('/puroks/{id}', [PurokController::class, 'destroy'])
                ->whereNumber('id')
                ->name('api.puroks.destroy');
        });
    });
});
