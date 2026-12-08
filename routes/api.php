<?php

use App\Http\Controllers\AccountingController;
use App\Http\Controllers\AiController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\AttendanceRequestController;
use App\Http\Controllers\LateLeaveController;
use App\Http\Controllers\LeaveEntitlementController;
use App\Http\Controllers\OvertimeController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DecisionController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\LiftController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\ProductOrderController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\TradeController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::middleware('token')->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('password', [AuthController::class, 'password'])->middleware('throttle:10,1');
    Route::get('dashboard', [DashboardController::class, 'index']);

    Route::get('employees', [EmployeeController::class, 'index']);
    Route::get('employees/{employee}', [EmployeeController::class, 'show']);

    Route::get('attendance', [AttendanceController::class, 'index']);
    Route::get('attendance/today', [AttendanceController::class, 'today']);
    Route::post('attendance/check-in', [AttendanceController::class, 'checkIn']);
    Route::post('attendance/check-out', [AttendanceController::class, 'checkOut']);

    Route::get('leaves', [LeaveController::class, 'index']);
    Route::get('leaves/balances', [LeaveController::class, 'balances']);
    Route::post('leaves', [LeaveController::class, 'store']);
    Route::post('leaves/{leave}/decide', [LeaveController::class, 'decide']);
    Route::post('leaves/{leave}/cancel', [LeaveController::class, 'cancel']);

    Route::get('attendance-requests', [AttendanceRequestController::class, 'index']);
    Route::post('attendance-requests', [AttendanceRequestController::class, 'store']);
    Route::post('attendance-requests/{attendanceRequest}/decide', [AttendanceRequestController::class, 'decide'])->middleware('role:admin,hr,manager');
    Route::delete('attendance-requests/{attendanceRequest}', [AttendanceRequestController::class, 'destroy']);

    Route::post('expenses/{expense}/decide', [DecisionController::class, 'expense']);
    Route::post('loans/{loan}/decide', [DecisionController::class, 'loan']);

    Route::get('payslips', [PayrollController::class, 'payslips']);
    Route::get('payslips/{payslip}', [PayrollController::class, 'payslip']);

    Route::get('documents', [DocumentController::class, 'index']);
    Route::get('documents/{id}/download', [DocumentController::class, 'download'])->whereNumber('id');

    Route::get('reports/attendance', [DashboardController::class, 'attendanceReport']);
    Route::get('reports/daily', [DashboardController::class, 'dailyReport']);
    Route::get('reports/time-card', [DashboardController::class, 'timeCardReport']);
    Route::get('reports/leave', [DashboardController::class, 'leaveReport']);

    Route::get('ai/status', [AiController::class, 'status']);
    Route::middleware('throttle:20,1')->group(function () {
        Route::post('ai/chat', [AiController::class, 'chat']);
        Route::post('ai/actions/{id}/confirm', [AiController::class, 'confirm']);
        Route::post('ai/reviews/{review}/draft', [AiController::class, 'draftReview'])->middleware('role:admin,hr,manager');
        Route::post('ai/candidates/{candidate}/screen', [AiController::class, 'screenCandidate'])->middleware('role:admin,hr');
    });

    Route::middleware('role:admin,hr')->group(function () {
        Route::post('employees', [EmployeeController::class, 'store']);
        Route::put('employees/{employee}', [EmployeeController::class, 'update']);

        Route::post('attendance', [AttendanceController::class, 'save']);
        Route::post('attendance/mark-absent', [AttendanceController::class, 'markAbsent']);
        Route::post('attendance/import', [AttendanceController::class, 'import']);
        Route::delete('attendance/{attendance}', [AttendanceController::class, 'destroy']);

        Route::get('payroll', [PayrollController::class, 'index']);
        Route::post('payroll/generate', [PayrollController::class, 'generate']);
        Route::get('payroll/{run}', [PayrollController::class, 'show']);
        Route::get('payroll/{run}/export', [PayrollController::class, 'export']);
        Route::post('payroll/{run}/approve', [PayrollController::class, 'approve']);
        Route::post('payroll/{run}/pay', [PayrollController::class, 'pay']);
        Route::delete('payroll/{run}', [PayrollController::class, 'destroy']);

        Route::get('overtime', [OvertimeController::class, 'index']);
        Route::post('overtime/generate', [OvertimeController::class, 'generate']);
        Route::post('overtime/status', [OvertimeController::class, 'status']);
        Route::post('overtime', [OvertimeController::class, 'store']);
        Route::delete('overtime/{entry}', [OvertimeController::class, 'destroy']);

        Route::get('late-leave', [LateLeaveController::class, 'index']);
        Route::post('late-leave/apply', [LateLeaveController::class, 'apply']);
        Route::post('late-leave/apply-all', [LateLeaveController::class, 'applyAll']);

        Route::post('leave-entitlements', [LeaveEntitlementController::class, 'set']);

        Route::post('documents', [DocumentController::class, 'store']);
        Route::delete('documents/{document}', [DocumentController::class, 'destroy']);

        Route::get('reports/headcount', [DashboardController::class, 'headcountReport']);
        Route::get('reports/payroll', [DashboardController::class, 'payrollReport']);
    });

    Route::middleware('role:admin,accountant')->prefix('accounting')->group(function () {
        Route::get('groups', [AccountingController::class, 'groups']);
        Route::post('groups', [AccountingController::class, 'saveGroup']);
        Route::put('groups/{group}', [AccountingController::class, 'saveGroup']);
        Route::delete('groups/{group}', [AccountingController::class, 'deleteGroup']);
        Route::get('accounts', [AccountingController::class, 'accounts']);
        Route::post('accounts', [AccountingController::class, 'saveAccount']);
        Route::put('accounts/{account}', [AccountingController::class, 'saveAccount']);
        Route::delete('accounts/{account}', [AccountingController::class, 'deleteAccount']);
        Route::get('vouchers', [AccountingController::class, 'vouchers']);
        Route::get('vouchers/{voucher}', [AccountingController::class, 'voucher']);
        Route::post('vouchers', [AccountingController::class, 'storeVoucher']);
        Route::post('vouchers/{voucher}/void', [AccountingController::class, 'voidVoucher']);
        Route::get('reports/ledger', [AccountingController::class, 'ledger']);
        Route::get('reports/trial-balance', [AccountingController::class, 'trialBalance']);
        Route::get('reports/balance-sheet', [AccountingController::class, 'balanceSheet']);
        Route::get('reports/profit-loss', [AccountingController::class, 'profitLoss']);
        Route::get('reports/outstanding/{kind}', [AccountingController::class, 'outstanding'])->whereIn('kind', ['customer', 'supplier']);
        Route::get('parties', [AccountingController::class, 'parties']);
        Route::post('parties', [AccountingController::class, 'saveParty']);
        Route::put('parties/{party}', [AccountingController::class, 'saveParty']);
        Route::delete('parties/{party}', [AccountingController::class, 'deleteParty']);
    });

    Route::middleware('role:admin,accountant')->prefix('trade')->group(function () {
        Route::get('attributes', [ProductController::class, 'attributes']);
        Route::post('attributes', [ProductController::class, 'saveAttribute']);
        Route::put('attributes/{attribute}', [ProductController::class, 'saveAttribute']);
        Route::delete('attributes/{attribute}', [ProductController::class, 'deleteAttribute']);
        Route::get('products', [ProductController::class, 'index']);
        Route::post('products', [ProductController::class, 'save']);
        Route::put('products/{product}', [ProductController::class, 'save']);
        Route::delete('products/{product}', [ProductController::class, 'destroy']);
        Route::get('products/{product}/moves', [ProductController::class, 'moves']);
        Route::get('invoices/{kind}', [TradeController::class, 'index'])->whereIn('kind', ['sales', 'purchases']);
        Route::get('invoice/{invoice}', [TradeController::class, 'show']);
        Route::post('sales', [TradeController::class, 'sale']);
        Route::post('purchases', [TradeController::class, 'purchase']);
        Route::post('invoice/{invoice}/return', [TradeController::class, 'returnOf']);
        Route::post('invoice/{invoice}/void', [TradeController::class, 'void']);
        Route::get('stock-docs', [TradeController::class, 'stockDocs']);
        Route::post('stock-docs', [TradeController::class, 'stockDoc']);
        Route::get('reports/stock', [TradeController::class, 'stockReport']);
        Route::get('reports/summary/{kind}', [TradeController::class, 'summary'])->whereIn('kind', ['sales', 'purchases']);
    });

    Route::middleware('role:admin,accountant')->prefix('sales-orders')->group(function () {
        Route::get('/', [OrderController::class, 'index']);
        Route::get('summary', [OrderController::class, 'summary']);
        Route::post('/', [OrderController::class, 'store']);
        Route::get('{order}', [OrderController::class, 'show'])->whereNumber('order');
        Route::put('{order}', [OrderController::class, 'update'])->whereNumber('order');
        Route::post('{order}/approve', [OrderController::class, 'approve']);
        Route::post('{order}/cancel', [OrderController::class, 'cancel']);
        Route::post('{order}/invoice', [OrderController::class, 'invoice']);
    });
    Route::middleware('role:admin,accountant')->prefix('services')->group(function () {
        Route::get('contracts', [ServiceController::class, 'contracts']);
        Route::post('contracts', [ServiceController::class, 'storeContract']);
        Route::get('contracts/{contract}', [ServiceController::class, 'contract']);
        Route::delete('contracts/{contract}', [ServiceController::class, 'destroyContract']);
        Route::get('visits', [ServiceController::class, 'visits']);
        Route::post('visits/{visit}/complete', [ServiceController::class, 'complete']);
        Route::post('visits/{visit}/reopen', [ServiceController::class, 'reopen']);
    });
    Route::middleware('role:admin,accountant')->prefix('product-orders')->group(function () {
        Route::get('/', [ProductOrderController::class, 'index']);
        Route::post('/', [ProductOrderController::class, 'store']);
        Route::get('items/{item}/image', [ProductOrderController::class, 'image']);
        Route::post('items/{item}/image', [ProductOrderController::class, 'uploadImage']);
        Route::get('{order}', [ProductOrderController::class, 'show'])->whereNumber('order');
        Route::put('{order}', [ProductOrderController::class, 'update'])->whereNumber('order');
        Route::post('{order}/status', [ProductOrderController::class, 'status']);
        Route::delete('{order}', [ProductOrderController::class, 'destroy'])->whereNumber('order');
    });

    Route::middleware('role:admin,accountant')->prefix('production')->group(function () {
        Route::get('boms', [ProductionController::class, 'boms']);
        Route::post('boms', [ProductionController::class, 'saveBom']);
        Route::get('boms/{bom}', [ProductionController::class, 'bom']);
        Route::delete('boms/{bom}', [ProductionController::class, 'deleteBom']);
        Route::get('batches', [ProductionController::class, 'batches']);
        Route::post('batches', [ProductionController::class, 'requestBatch']);
        Route::get('batches/{batch}', [ProductionController::class, 'batch']);
        Route::post('batches/{batch}/materials', [ProductionController::class, 'addMaterial']);
        Route::post('batches/{batch}/approve', [ProductionController::class, 'approve']);
        Route::post('batches/{batch}/cancel', [ProductionController::class, 'cancel']);
        Route::post('batches/{batch}/complete', [ProductionController::class, 'complete']);
        Route::post('batches/{batch}/reverse', [ProductionController::class, 'reverse']);
        Route::get('batches/{batch}/cost-sheet', [ProductionController::class, 'costSheet']);
        Route::get('reports/summary', [ProductionController::class, 'summary']);
        Route::get('daily', [ProductionController::class, 'daily']);
        Route::post('daily', [ProductionController::class, 'storeDaily']);
        Route::delete('daily/{daily}', [ProductionController::class, 'deleteDaily']);
    });

    Route::middleware('role:admin,accountant')->prefix('lift')->group(function () {
        Route::get('dashboard', [LiftController::class, 'dashboard']);
        Route::get('units', [LiftController::class, 'units']);
        Route::post('units', [LiftController::class, 'saveUnit']);
        Route::put('units/{unit}', [LiftController::class, 'saveUnit']);
        Route::get('contracts', [LiftController::class, 'contracts']);
        Route::post('contracts', [LiftController::class, 'storeContract']);
        Route::get('contracts/{contract}', [LiftController::class, 'contract']);
        Route::post('contracts/{contract}/bill', [LiftController::class, 'billContract']);
        Route::post('contracts/{contract}/cancel', [LiftController::class, 'cancelContract']);
        Route::get('jobs', [LiftController::class, 'jobs']);
        Route::post('jobs', [LiftController::class, 'storeJob']);
        Route::get('jobs/{job}', [LiftController::class, 'job']);
        Route::post('jobs/{job}/complete', [LiftController::class, 'completeJob']);
        Route::post('jobs/{job}/cancel', [LiftController::class, 'cancelJob']);
        Route::post('jobs/{job}/bill', [LiftController::class, 'billJob']);
        Route::get('bills', [LiftController::class, 'bills']);
        Route::get('bills/{bill}', [LiftController::class, 'bill']);
        Route::post('bills/{bill}/pay', [LiftController::class, 'payBill']);
        Route::post('bills/{bill}/cancel', [LiftController::class, 'cancelBill']);
    });

    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('company', [DashboardController::class, 'company'])->middleware('role:admin,accountant,hr,manager');

    Route::middleware('role:admin')->prefix('backups')->group(function () {
        Route::get('/', [BackupController::class, 'index']);
        Route::post('/', [BackupController::class, 'store']);
        Route::get('{name}', [BackupController::class, 'download']);
        Route::delete('{name}', [BackupController::class, 'destroy']);
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store']);
        Route::put('users/{user}', [UserController::class, 'update']);
        Route::get('settings', [DashboardController::class, 'settings']);
        Route::put('settings', [DashboardController::class, 'saveSettings']);
        Route::get('audit-logs', [DashboardController::class, 'auditLogs']);
    });

    // Generic CRUD; must stay last so it does not shadow the routes above.
    Route::get('{resource}', [ResourceController::class, 'index']);
    Route::post('{resource}', [ResourceController::class, 'store']);
    Route::put('{resource}/{id}', [ResourceController::class, 'update'])->whereNumber('id');
    Route::delete('{resource}/{id}', [ResourceController::class, 'destroy'])->whereNumber('id');
});
