<?php

use App\Http\Controllers\Api\Driver\AuthController;
use App\Http\Controllers\Api\Driver\BreakBulkController;
use App\Http\Controllers\Api\Driver\CsnController;
use App\Http\Controllers\Api\Driver\DeliveryController;
use App\Http\Controllers\Api\Driver\JobSheetController;
use App\Http\Controllers\Api\Driver\MetaController;
use App\Http\Controllers\Api\Driver\ScanValidationController;
use App\Http\Controllers\Api\Driver\UploadController;
use App\Http\Controllers\Api\Sync\AutoCountSyncController;
use Illuminate\Support\Facades\Route;

// AutoCount plugin (autocount_plugin/) master-data push: debtors -> customers, creditors -> suppliers.
// Guarded by the shared X-Sync-Secret header (sync.secret middleware), not user auth.
Route::prefix('sync')->middleware('sync.secret')->group(function () {
    Route::get('companies', [AutoCountSyncController::class, 'companies']);
    Route::post('syncDebtor', [AutoCountSyncController::class, 'syncDebtor']);
    Route::post('syncCreditor', [AutoCountSyncController::class, 'syncCreditor']);
    Route::post('log', [AutoCountSyncController::class, 'log']);

    // Outbound documents the plugin pulls and creates in AutoCount (Cash Bill -> Cash Sale, others -> Invoice).
    Route::get('invoices/unsynced', [AutoCountSyncController::class, 'invoicesUnsynced']);
    Route::post('invoices/markSynced', [AutoCountSyncController::class, 'markInvoicesSynced']);

    // Receipts the plugin pulls and creates in AutoCount as A/R Payments (knocking off the invoice).
    Route::get('payments/unsynced', [AutoCountSyncController::class, 'paymentsUnsynced']);
    Route::post('payments/markSynced', [AutoCountSyncController::class, 'markPaymentsSynced']);

    // Credit notes the plugin pulls and creates in AutoCount as Credit Notes. (Debit notes are invoice rows and
    // flow through invoices/unsynced with doc_type=debit_note.)
    Route::get('credit-notes/unsynced', [AutoCountSyncController::class, 'creditNotesUnsynced']);
    Route::post('credit-notes/markSynced', [AutoCountSyncController::class, 'markCreditNotesSynced']);
});

Route::prefix('v1/driver')->group(function () {
    Route::post('login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('meta', MetaController::class);

        // Trips (section I): current trip for the day + every trip of the day
        Route::get('job-sheet', [JobSheetController::class, 'show']);
        Route::get('job-sheets', [JobSheetController::class, 'index']);
        Route::get('job-sheets/{jobSheet}', [JobSheetController::class, 'detail']);
        Route::post('check-in', [JobSheetController::class, 'checkIn']);

        // Consignment barcode validation before delivery (section O)
        Route::post('job-sheets/{jobSheet}/scan-check', [ScanValidationController::class, 'check']);
        Route::post('job-sheets/{jobSheet}/scan-validation', [ScanValidationController::class, 'store']);

        // Scan-to-claim (section H / J)
        Route::get('csn/{qrToken}', [CsnController::class, 'show']);
        Route::post('csn/claim', [CsnController::class, 'claim']);

        Route::post('uploads', [UploadController::class, 'store']);

        Route::post('deliveries/{deliveryOrder}/pickup', [DeliveryController::class, 'pickup']);
        Route::post('deliveries/{deliveryOrder}/handover', [DeliveryController::class, 'handover']);
        Route::post('deliveries/{deliveryOrder}/complete', [DeliveryController::class, 'complete']);
        Route::post('deliveries/{deliveryOrder}/fail', [DeliveryController::class, 'fail']);
        Route::post('deliveries/{deliveryOrder}/break-bulk', [BreakBulkController::class, 'store']);

        Route::get('failed-deliveries', [DeliveryController::class, 'failures']);
        Route::get('break-bulks', [BreakBulkController::class, 'index']);
    });
});
