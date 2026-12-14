<?php

use App\Http\Controllers\Mock\MockLmsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Local simulators
|--------------------------------------------------------------------------
|
| Loaded under /mock/lms by bootstrap/app.php only when FYNNHUB_MOCKS_ENABLED
| is true and the app is not in production. Point an organization's LMS
| connection (provider FYNN-ON) at http://localhost:8000/mock/lms with the
| FYNNHUB_MOCK_LMS_API_KEY and FYNNHUB_MOCK_LMS_SIGNING_SECRET values.
|
*/

Route::prefix('api/fynnhub/v1')->group(function (): void {
    Route::get('health', [MockLmsController::class, 'health'])->name('health');
    Route::get('leads', [MockLmsController::class, 'index'])->name('leads.index');
    Route::post('leads', [MockLmsController::class, 'store'])->name('leads.store');
    Route::get('leads/{centralLeadId}', [MockLmsController::class, 'show'])->name('leads.show');
    Route::get('leads/{centralLeadId}/events', [MockLmsController::class, 'events'])->name('leads.events');
});
