<?php

use App\Http\Controllers\Api\Reader\ReaderAuthController;
use App\Http\Controllers\Api\Reader\ReaderDocumentController;
use App\Http\Controllers\Api\Reader\ReaderEngagementController;
use App\Http\Controllers\Api\Reader\ReaderWorkingPaperController;
use Illuminate\Support\Facades\Route;

/*
| Audira Reader — the Excel add-in API (Phase 14, ADR-052..054). Mounted under /api by bootstrap/app.php.
| Stateless: no session or cookies. Every route except pairings/token requires a reader bearer token
| (AuthenticateReader), which also binds the tenant before route-model binding.
*/
Route::prefix('/reader')->name('api.reader.')->group(function () {
    Route::post('/pairings', [ReaderAuthController::class, 'pairing'])->middleware('throttle:reader-pairing')->name('pairings.store');
    Route::post('/token', [ReaderAuthController::class, 'token'])->middleware('throttle:reader-token')->name('token');

    Route::middleware(['reader.auth', 'throttle:reader'])->group(function () {
        Route::get('/me', [ReaderAuthController::class, 'me'])->name('me');
        Route::delete('/token', [ReaderAuthController::class, 'logout'])->name('logout');

        Route::get('/engagements', [ReaderEngagementController::class, 'index'])->name('engagements.index');

        Route::prefix('/engagements/{engagement}')->scopeBindings()->group(function () {
            Route::get('/', [ReaderEngagementController::class, 'show'])->name('engagements.show');
            Route::post('/workbooks', [ReaderDocumentController::class, 'store'])->middleware('throttle:uploads')->name('workbooks.store');

            Route::get('/documents/{document}', [ReaderDocumentController::class, 'show'])->name('documents.show');
            Route::get('/documents/{document}/workbook', [ReaderDocumentController::class, 'workbook'])->name('documents.workbook');
            Route::post('/documents/{document}/checkout', [ReaderDocumentController::class, 'checkout'])->name('documents.checkout');
            Route::delete('/documents/{document}/checkout', [ReaderDocumentController::class, 'release'])->name('documents.release');
            Route::post('/documents/{document}/versions', [ReaderDocumentController::class, 'save'])->middleware('throttle:uploads')->name('documents.save');

            Route::get('/working-papers/{workingPaper}', [ReaderWorkingPaperController::class, 'show'])->name('working-papers.show');
            Route::post('/working-papers/{workingPaper}/signoff', [ReaderWorkingPaperController::class, 'signoff'])->name('working-papers.signoff');
            Route::post('/working-papers/{workingPaper}/notes', [ReaderWorkingPaperController::class, 'raiseNote'])->name('working-papers.notes.store');
            Route::post('/working-papers/{workingPaper}/return', [ReaderWorkingPaperController::class, 'returnToPreparer'])->name('working-papers.return');
            Route::post('/working-papers/{workingPaper}/coaching-notes', [ReaderWorkingPaperController::class, 'coach'])->name('working-papers.coaching.store');
            Route::post('/working-papers/{workingPaper}/coaching-notes/{coachingNote}/read', [ReaderWorkingPaperController::class, 'readCoaching'])->name('working-papers.coaching.read');
            Route::post('/working-papers/{workingPaper}/notes/{reviewNote}/respond', [ReaderWorkingPaperController::class, 'respond'])->name('working-papers.notes.respond');
            Route::post('/working-papers/{workingPaper}/notes/{reviewNote}/clear', [ReaderWorkingPaperController::class, 'clear'])->name('working-papers.notes.clear');
        });
    });
});
