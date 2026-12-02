<?php

use App\Http\Controllers\Api\AnnotationController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DirectoryPublicController;
use App\Http\Controllers\Api\NewsletterCampaignController;
use App\Http\Controllers\Api\TempFileController;
use App\Http\Controllers\Api\TicketFileController;
use App\Http\Controllers\Api\TicketImageController;
use App\Http\Controllers\ImageUploadController;
use App\Http\Controllers\Newsletter\LogoController;
use App\Http\Controllers\Newsletter\MediaFolderController;
use App\Http\Controllers\Newsletter\MediaLibraryController;
use App\Http\Controllers\Newsletter\PublicController as NewsletterPublicController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware(['web', 'auth'])->group(function () {
    // Temporary file upload endpoints (before ticket exists)
    Route::prefix('temp-files')->group(function () {
        Route::post('/', [TempFileController::class, 'store']);
        Route::delete('/{file}', [TempFileController::class, 'destroy']);
    });

    // Temporary proof image endpoints (before ticket exists)
    Route::prefix('temp-images')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\TempTicketImageController::class, 'index'])->name('temp-images.index');
        Route::post('/from-url', [\App\Http\Controllers\Api\TempTicketImageController::class, 'storeFromUrl']);
        Route::post('/from-file', [\App\Http\Controllers\Api\TempTicketImageController::class, 'storeFromFile']);
        Route::post('/from-newsletter', [\App\Http\Controllers\Api\TempTicketImageController::class, 'storeFromNewsletter']);
        Route::get('/{tempImage}', [\App\Http\Controllers\Api\TempTicketImageController::class, 'show']);
        Route::delete('/{tempImage}', [\App\Http\Controllers\Api\TempTicketImageController::class, 'destroy']);
        Route::get('/{tempImage}/status', [\App\Http\Controllers\Api\TempTicketImageController::class, 'status']);
    });

    // Newsletter campaign utilities for authenticated users
    Route::get('/newsletter/campaigns/drafts', [NewsletterCampaignController::class, 'drafts'])->name('newsletter.campaigns.drafts');

    // File upload endpoints
    Route::prefix('tickets/{ticket}')->group(function () {
        // Upload files to a ticket
        Route::post('/files', [TicketFileController::class, 'store']);

        // Delete a file from a ticket
        Route::delete('/files/{file}', [TicketFileController::class, 'destroy']);

        // Get mentionable users for a ticket
        Route::get('/mentionable-users', [\App\Http\Controllers\TicketCommentController::class, 'mentionableUsers']);

        // Annotation system routes
        Route::prefix('images')->group(function () {
            // Image management
            Route::get('/', [TicketImageController::class, 'index']);
            Route::post('/from-url', [TicketImageController::class, 'storeFromUrl']);
            Route::post('/from-file', [TicketImageController::class, 'storeFromFile']);
            Route::post('/from-newsletter', [TicketImageController::class, 'storeFromNewsletter']);
            Route::get('/{ticketImage}', [TicketImageController::class, 'show']);
            Route::delete('/{ticketImage}', [TicketImageController::class, 'destroy']);
            Route::get('/{ticketImage}/status', [TicketImageController::class, 'status']);
            Route::put('/{ticketImage}/public-access', [TicketImageController::class, 'updatePublicAccess']);

            // Annotation management for specific images
            Route::prefix('{ticketImage}/annotations')->group(function () {
                // Image-level comments (no specific annotation) - MUST BE FIRST to avoid route conflicts
                Route::get('/image-comments', [AnnotationController::class, 'listImageComments']);
                Route::post('/image-comments', [AnnotationController::class, 'storeImageComment']);
                Route::put('/image-comments/{comment}', [AnnotationController::class, 'updateImageComment']);
                Route::delete('/image-comments/{comment}', [AnnotationController::class, 'destroyImageComment']);

                // Annotation CRUD
                Route::get('/', [AnnotationController::class, 'index']);
                Route::post('/', [AnnotationController::class, 'store']);
                Route::get('/{annotation}', [AnnotationController::class, 'show']);
                Route::put('/{annotation}', [AnnotationController::class, 'update']);
                Route::delete('/{annotation}', [AnnotationController::class, 'destroy']);
                Route::put('/{annotation}/status', [AnnotationController::class, 'updateStatus']);

                // Annotation comments
                Route::get('/{annotation}/comments', [AnnotationController::class, 'getComments']);
                Route::post('/{annotation}/comments', [AnnotationController::class, 'storeComment']);
                Route::put('/{annotation}/comments/{comment}', [AnnotationController::class, 'updateComment']);
                Route::delete('/{annotation}/comments/{comment}', [AnnotationController::class, 'destroyComment']);
            });
        });
    });

    // Dashboard stats
    Route::get('/dashboard-stats', [DashboardController::class, 'stats']);

    // Ticket analytics data
    Route::get('/tickets/analytics/data', [\App\Http\Controllers\TicketAnalyticsController::class, 'data']);

    // Newsletter logos management
    Route::get('/newsletter/logos', [LogoController::class, 'index'])->name('newsletter.logos.index');
    Route::post('/newsletter/logos', [LogoController::class, 'store'])->name('newsletter.logos.store');
    Route::delete('/newsletter/logos/{filename}', [LogoController::class, 'destroy']);
    Route::put('/newsletter/logos/{filename}/rename', [LogoController::class, 'rename']);

    // Newsletter image library (newsletter.manage in the newsletter team; super admins pass)
    Route::prefix('newsletter/media')->name('newsletter.media.')
        ->middleware('perm:newsletter.manage')
        ->group(function () {
            // literal routes first
            Route::get('/folders', [MediaFolderController::class, 'index'])->name('folders.index');
            Route::post('/folders', [MediaFolderController::class, 'store'])->name('folders.store');
            Route::put('/folders/{folder}', [MediaFolderController::class, 'update'])->whereNumber('folder')->name('folders.update');
            Route::delete('/folders/{folder}', [MediaFolderController::class, 'destroy'])->whereNumber('folder')->name('folders.destroy');
            Route::post('/resolve', [MediaLibraryController::class, 'resolve'])->name('resolve');
            Route::get('/', [MediaLibraryController::class, 'index'])->name('index');
            Route::post('/', [MediaLibraryController::class, 'store'])->name('store');
            Route::get('/{media}', [MediaLibraryController::class, 'show'])->whereNumber('media')->name('show');
            Route::patch('/{media}', [MediaLibraryController::class, 'update'])->whereNumber('media')->name('update');
            Route::delete('/{media}', [MediaLibraryController::class, 'destroy'])->whereNumber('media')->name('destroy');
            Route::post('/{media}/derive', [MediaLibraryController::class, 'derive'])->whereNumber('media')
                ->middleware('throttle:30,1')->name('derive');
        });

    // Legacy campaign-folder image upload/delete. The editors now use the image
    // library API; these write to and delete from the public disk, so they need
    // newsletter.manage. Under /api/newsletter/ so SetAppContext resolves the
    // newsletter team for the permission check.
    Route::prefix('newsletter')->middleware('perm:newsletter.manage')->group(function () {
        Route::post('/image-upload', [ImageUploadController::class, 'store'])->name('image.upload');
        Route::delete('/image-delete', [ImageUploadController::class, 'destroy'])->name('image.delete');
    });
});

// Public Newsletter Subscription API (no auth)
Route::post('/subscribe', [NewsletterPublicController::class, 'subscribe']);
Route::get('/unsubscribe/{token}', [NewsletterPublicController::class, 'unsubscribeApi']);
Route::put('/subscriber/{token}', [NewsletterPublicController::class, 'updatePreferences']);

// Public Directory API (no auth) with CORS support
Route::options('/directory/team', [DirectoryPublicController::class, 'options']);
Route::get('/directory/team', [DirectoryPublicController::class, 'index']);

// Public annotation routes (with external user authentication)
Route::prefix('public/annotations/{image}')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'store']);
    Route::put('/{annotation}', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'update']);
    Route::delete('/{annotation}', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'destroy']);

    // Get mentionable users for external users
    Route::get('/mentionable-users', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'mentionableUsers']);

    // Image-level comments (not linked to annotation)
    Route::get('/image-comments', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'listImageComments']);
    Route::post('/image-comments', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'storeImageComment']);
    Route::put('/image-comments/{comment}', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'updateImageComment']);
    Route::delete('/image-comments/{comment}', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'destroyImageComment']);

    Route::prefix('annotations/{annotation}')->group(function () {
        Route::get('/comments', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'getComments']);
        Route::post('/comments', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'storeComment']);
        Route::put('/comments/{comment}', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'updateComment']);
        Route::delete('/comments/{comment}', [\App\Http\Controllers\Api\PublicAnnotationController::class, 'destroyComment']);
    });
});
