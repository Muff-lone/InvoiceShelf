<?php

use App\Domains\Receivables\Http\Controllers\Company\BankTransactionsController;
use App\Domains\Receivables\Http\Controllers\Company\CreditAllocationsController;
use App\Domains\Receivables\Http\Controllers\Company\PaymentMethodsController;
use App\Domains\Receivables\Http\Controllers\Company\PaymentsController;
use Illuminate\Support\Facades\Route;

Route::post('customers/{customer}/credit-allocations', [CreditAllocationsController::class, 'store']);
Route::get('/payments/{payment}/send/preview', [PaymentsController::class, 'sendPreview']);
Route::post('/payments/{payment}/send', [PaymentsController::class, 'send']);
Route::put('/payments/{payment}/allocations', [PaymentsController::class, 'replaceAllocations']);
Route::post('payments/delete', [PaymentsController::class, 'delete']);

Route::apiResources([
    'payments' => PaymentsController::class,
    'payment-methods' => PaymentMethodsController::class,
]);

Route::get('bank-transactions', [BankTransactionsController::class, 'index']);
Route::post('bank-transactions/import', [BankTransactionsController::class, 'import']);
Route::post('bank-transactions/auto-match', [BankTransactionsController::class, 'autoMatch']);
Route::post('bank-transactions/sync-fio', [BankTransactionsController::class, 'syncFio']);
Route::post('bank-transactions/{bank_transaction}/match', [BankTransactionsController::class, 'match']);
Route::post('bank-transactions/{bank_transaction}/ignore', [BankTransactionsController::class, 'ignore']);
