<?php

use App\Http\Controllers\AdminCohortStudyController;
use App\Http\Controllers\CohortStudyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'user', 'auth.session'])->group(function (): void {
    Route::get('/cohorts', [CohortStudyController::class, 'index'])->name('cohort.index');
    Route::post('/cohorts/{cohort}/assessments', [CohortStudyController::class, 'storeAssessment'])
        ->middleware('throttle:12,1')->name('cohort.assessments.store');
});

Route::middleware(['auth', 'admin'])->prefix('admin/cohorts')->name('admin.cohorts.')->group(function (): void {
    Route::get('/', [AdminCohortStudyController::class, 'index'])->name('index');
    Route::post('/', [AdminCohortStudyController::class, 'store'])->name('store');
    Route::get('/{cohort}', [AdminCohortStudyController::class, 'show'])->name('show');
    Route::post('/{cohort}/enroll', [AdminCohortStudyController::class, 'enroll'])->name('enroll');
});
