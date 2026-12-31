<?php

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::middleware('web', 'SetSessionData', 'auth', 'language', 'timezone', 'AdminSidebarMenu')->prefix('accounting')->group(function () {
    Route::get('ledger-maintenance', [\Modules\Accounting\Http\Controllers\LedgerMaintenanceController::class, 'index'])->name('accounting.ledger-maintenance');
    Route::post('ledger-maintenance/preview', [\Modules\Accounting\Http\Controllers\LedgerMaintenanceController::class, 'previewLedgers'])->name('accounting.ledger-maintenance.preview');
    Route::post('ledger-maintenance/create', [\Modules\Accounting\Http\Controllers\LedgerMaintenanceController::class, 'createLedgers'])->name('accounting.ledger-maintenance.create');
    Route::post('bulk-map/preview', [\Modules\Accounting\Http\Controllers\LedgerMaintenanceController::class, 'previewMappings'])->name('accounting.bulk-map.preview');
    Route::post('bulk-map/run', [\Modules\Accounting\Http\Controllers\LedgerMaintenanceController::class, 'runMappings'])->name('accounting.bulk-map.run');
    Route::post('ledger-maintenance/merge', [\Modules\Accounting\Http\Controllers\LedgerMaintenanceController::class, 'mergeLedgers'])->name('accounting.ledger-maintenance.merge');

    Route::get('dashboard', [\Modules\Accounting\Http\Controllers\AccountingController::class, 'dashboard']);

    Route::get('accounts-dropdown', [\Modules\Accounting\Http\Controllers\AccountingController::class, 'AccountsDropdown'])->name('accounts-dropdown');

    Route::get('get-account-sub-types', [\Modules\Accounting\Http\Controllers\CoaController::class, 'getAccountSubTypes']);
    Route::get('get-account-details-types', [\Modules\Accounting\Http\Controllers\CoaController::class, 'getAccountDetailsType']);
    Route::post('chart-of-accounts/import-accrual', [\Modules\Accounting\Http\Controllers\CoaController::class, 'importAccrualChart'])
        ->name('accounting.import-accrual-chart');
    Route::resource('chart-of-accounts', \Modules\Accounting\Http\Controllers\CoaController::class);
    Route::get('ledger/{id}', [\Modules\Accounting\Http\Controllers\CoaController::class, 'ledger'])->name('accounting.ledger');
    Route::get('activate-deactivate/{id}', [\Modules\Accounting\Http\Controllers\CoaController::class, 'activateDeactivate']);
    Route::get('create-default-accounts', [\Modules\Accounting\Http\Controllers\CoaController::class, 'createDefaultAccounts'])->name('accounting.create-default-accounts');

    Route::resource('journal-entry', \Modules\Accounting\Http\Controllers\JournalEntryController::class);

    Route::get('settings', [\Modules\Accounting\Http\Controllers\SettingsController::class, 'index']);
    Route::get('reset-data', [\Modules\Accounting\Http\Controllers\SettingsController::class, 'resetData']);

    Route::resource('account-type', \Modules\Accounting\Http\Controllers\AccountTypeController::class);

    Route::resource('transfer', \Modules\Accounting\Http\Controllers\TransferController::class)->except(['show']);

    Route::resource('budget', \Modules\Accounting\Http\Controllers\BudgetController::class)->except(['show', 'edit', 'update', 'destroy']);

    Route::get('reports', [\Modules\Accounting\Http\Controllers\ReportController::class, 'index']);
    Route::get('reports/transaction-mapping-export', [\Modules\Accounting\Http\Controllers\ReportController::class, 'transactionMappingExport'])->name('accounting.transaction_mapping_export');
    Route::get('reports/trial-balance', [\Modules\Accounting\Http\Controllers\ReportController::class, 'trialBalance'])->name('accounting.trialBalance');
    Route::get('reports/trial-balance/accounts/{account}/transactions', [\Modules\Accounting\Http\Controllers\ReportController::class, 'trialBalanceTransactions'])->name('accounting.trialBalance.transactions');
    Route::get('reports/trial-balance/preview/{kind}/{id}', [\Modules\Accounting\Http\Controllers\ReportController::class, 'trialBalancePreview'])->name('accounting.trialBalance.preview');
    Route::get('reports/balance-sheet', [\Modules\Accounting\Http\Controllers\ReportController::class, 'balanceSheet'])->name('accounting.balanceSheet');
    Route::get('reports/account-receivable-ageing-report',
    [\Modules\Accounting\Http\Controllers\ReportController::class, 'accountReceivableAgeingReport'])->name('accounting.account_receivable_ageing_report');
    Route::get('reports/account-receivable-ageing-details',
    [\Modules\Accounting\Http\Controllers\ReportController::class, 'accountReceivableAgeingDetails'])->name('accounting.account_receivable_ageing_details');

    Route::get('reports/account-payable-ageing-report',
    [\Modules\Accounting\Http\Controllers\ReportController::class, 'accountPayableAgeingReport'])->name('accounting.account_payable_ageing_report');
    Route::get('reports/account-payable-ageing-details',
    [\Modules\Accounting\Http\Controllers\ReportController::class, 'accountPayableAgeingDetails'])->name('accounting.account_payable_ageing_details');

    Route::get('transactions', [\Modules\Accounting\Http\Controllers\TransactionController::class, 'index']);
    Route::get('transactions/map', [\Modules\Accounting\Http\Controllers\TransactionController::class, 'map']);
    Route::post('transactions/save-map', [\Modules\Accounting\Http\Controllers\TransactionController::class, 'saveMap']);
    Route::post('save-settings', [\Modules\Accounting\Http\Controllers\SettingsController::class, 'saveSettings']);

    Route::get('install', [\Modules\Accounting\Http\Controllers\InstallController::class, 'index']);
    Route::post('install', [\Modules\Accounting\Http\Controllers\InstallController::class, 'install']);
    Route::get('install/uninstall', [\Modules\Accounting\Http\Controllers\InstallController::class, 'uninstall']);
    Route::get('install/update', [\Modules\Accounting\Http\Controllers\InstallController::class, 'update']);
});
