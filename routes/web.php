<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminSlaPolicyWebController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\BlockedTicketController;
use App\Http\Controllers\Admin\LogMonitorController;
use App\Http\Controllers\Admin\OutboundOperationController;
use App\Http\Controllers\Admin\PipelineController;
use App\Http\Controllers\Admin\SystemLogCleanupController;
use App\Http\Controllers\Admin\SystemSettingsController;
use App\Http\Controllers\Admin\TicketSyncSuspensionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| Admin Log Monitor & Audit Routes
|--------------------------------------------------------------------------
*/
Route::prefix('admin')->group(function () {
    // Auth Routes
    Route::get('/login', [AdminAuthController::class, 'showLoginForm'])->name('admin.login');
    Route::post('/login', [AdminAuthController::class, 'login'])->name('admin.login.submit');
    Route::post('/logout', [AdminAuthController::class, 'logout'])->name('admin.logout');

    // Protected Admin Routes
    Route::middleware('admin.auth')->group(function () {
        Route::get('/dashboard', [LogMonitorController::class, 'dashboard'])->name('admin.dashboard');
        Route::get('/rocketchat-audit', [LogMonitorController::class, 'rocketchatAudit'])->name('admin.rocketchat_audit');
        Route::get('/rocketchat-audit/export', [LogMonitorController::class, 'exportRocketChatAudit'])->name('admin.rocketchat_audit.export');
        Route::post('/rocketchat-audit/{delivery_id}/retry', [LogMonitorController::class, 'retryRocketChatAudit'])->name('admin.rocketchat_audit.retry')->whereUuid('delivery_id');
        Route::get('/spool-files', [LogMonitorController::class, 'getSpoolFiles'])->name('admin.spool_files');

        Route::get('/sla-policies', [AdminSlaPolicyWebController::class, 'index'])->name('admin.sla-policies.index');
        Route::get('/sla-policies/{policy}/history', [AdminSlaPolicyWebController::class, 'history'])->name('admin.sla-policies.history')->whereNumber('policy');

        // Watching is open to every signed-in admin; the action buttons inside it are not (see PipelineController).
        Route::get('/pipeline/{step}/{tab}', [PipelineController::class, 'rows'])
            ->name('admin.pipeline.rows')
            ->where(['step' => 'logic|outbound', 'tab' => 'pending|queued|processing|blocked|waiting|retrying|running|failed|suspended|completed']);

        Route::middleware('admin.role:super_admin,sla_manager')->group(function () {
            // Logs and raw spool payloads contain ticket/customer data: not for viewers.
            Route::get('/system-logs', [LogMonitorController::class, 'systemLogs'])->name('admin.system_logs');
            Route::get('/system-logs/download', [LogMonitorController::class, 'downloadSystemLog'])->name('admin.system_logs.download');
            Route::get('/spool-files/view', [LogMonitorController::class, 'readSpoolFileContent'])->name('admin.spool_files.view');

            Route::post('/sla-policies', [AdminSlaPolicyWebController::class, 'store'])->name('admin.sla-policies.store');
            Route::put('/sla-policies/{policy}', [AdminSlaPolicyWebController::class, 'update'])->name('admin.sla-policies.update')->whereNumber('policy');

            Route::get('/outbound-operations', [OutboundOperationController::class, 'index'])->name('admin.outbound.index');
            Route::post('/outbound-operations/retry-all-failed', [OutboundOperationController::class, 'retryAllFailed'])->name('admin.outbound.retry_all');
            Route::get('/outbound-operations/error-groups', [OutboundOperationController::class, 'errorGroups'])->name('admin.outbound.groups');
            Route::post('/outbound-operations/error-groups/{groupId}/retry', [OutboundOperationController::class, 'retryErrorGroup'])->name('admin.outbound.groups.retry')->where('groupId', '[0-9a-f]{16}');
            Route::post('/outbound-operations/tickets/{ticketId}/resync', [OutboundOperationController::class, 'resyncTicket'])->name('admin.outbound.resync')->whereNumber('ticketId');
            Route::post('/outbound-operations/{operationId}/retry', [OutboundOperationController::class, 'retryOperation'])->name('admin.outbound.retry')->whereUuid('operationId');
            Route::post('/outbound-operations/bulk', [OutboundOperationController::class, 'bulkAction'])->name('admin.outbound.bulk');
            Route::post('/outbound-operations/hide-superseded', [OutboundOperationController::class, 'hideSuperseded'])->name('admin.outbound.hide_old');
            Route::post('/outbound-operations/{operationId}/acknowledge', [OutboundOperationController::class, 'acknowledge'])->name('admin.outbound.ack')->whereUuid('operationId');
            Route::post('/outbound-operations/{operationId}/unacknowledge', [OutboundOperationController::class, 'unacknowledge'])->name('admin.outbound.unack')->whereUuid('operationId');
            Route::post('/outbound-operations/{operationId}/stop', [OutboundOperationController::class, 'stopOperation'])->name('admin.outbound.stop')->whereUuid('operationId');
            Route::post('/outbound-operations/{operationId}/followup-note', [OutboundOperationController::class, 'retryFollowupNote'])->name('admin.outbound.followup_note')->whereUuid('operationId');

            Route::get('/ticket-sync-suspensions', [TicketSyncSuspensionController::class, 'index'])->name('admin.suspended.index');
            Route::post('/ticket-sync-suspensions', [TicketSyncSuspensionController::class, 'store'])->name('admin.suspended.store');
            Route::post('/ticket-sync-suspensions/{ticketId}/resume', [TicketSyncSuspensionController::class, 'resume'])->name('admin.suspended.resume')->whereNumber('ticketId');

            Route::get('/blocked-tickets', [BlockedTicketController::class, 'index'])->name('admin.blocked.index');
            Route::post('/blocked-tickets/{ticketId}/unblock', [BlockedTicketController::class, 'unblock'])->name('admin.blocked.unblock')->whereNumber('ticketId');
        });

        Route::middleware('admin.role:super_admin')->group(function () {
            Route::get('/users', [AdminUserController::class, 'index'])->name('admin.users.index');
            Route::post('/users', [AdminUserController::class, 'store'])->name('admin.users.store');
            Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('admin.users.update')->whereNumber('user');
            Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('admin.users.destroy')->whereNumber('user');

            // Changes behaviour of the whole system (feature flags, retry limits): super_admin only.
            Route::post('/system-logs/delete', [SystemLogCleanupController::class, 'deleteFile'])->name('admin.system_logs.delete');
            Route::post('/system-logs/purge', [SystemLogCleanupController::class, 'purgeOlderThan'])->name('admin.system_logs.purge');

            Route::get('/settings', [SystemSettingsController::class, 'index'])->name('admin.settings.index');
            Route::put('/settings', [SystemSettingsController::class, 'update'])->name('admin.settings.update');
            Route::post('/settings/reset', [SystemSettingsController::class, 'reset'])->name('admin.settings.reset');
        });
    });
});
