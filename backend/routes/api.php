<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\EvidenceController;
use App\Http\Controllers\Api\GangguanController;
use App\Http\Controllers\Api\SummaryController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);
Route::get('/evidence/{evidence}/view', [EvidenceController::class, 'view']);
Route::get('/operational-templates/{operationalTemplate}/file', [\App\Http\Controllers\Api\OperationalTemplateController::class, 'file']);
Route::get('/cuti/final-schedules/{finalSchedule}/file', [\App\Http\Controllers\Api\CutiFinalScheduleController::class, 'file']);
Route::get('/cuti/requests/{cutiRequest}/evidence', [\App\Http\Controllers\Api\CutiController::class, 'viewRequestEvidence']);
Route::get('/users/import/batches/{batch}/file', [\App\Http\Controllers\Api\UserController::class, 'downloadImportBatchFile']);
Route::get('/bmkg-time', [AuthController::class, 'getBmkgTime']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/scrape-link-icon', [\App\Http\Controllers\Api\LinkScraperController::class, 'scrape']);

    // Link Eskalasi & Shortcut Operasional (tersimpan di database per akun user)
    Route::get('/agent-shortcuts', [\App\Http\Controllers\Api\AgentShortcutController::class, 'index']);
    Route::post('/agent-shortcuts/sync', [\App\Http\Controllers\Api\AgentShortcutController::class, 'sync']);
    Route::post('/agent-shortcuts', [\App\Http\Controllers\Api\AgentShortcutController::class, 'store']);
    Route::put('/agent-shortcuts/{agentShortcut}', [\App\Http\Controllers\Api\AgentShortcutController::class, 'update']);
    Route::delete('/agent-shortcuts/{agentShortcut}', [\App\Http\Controllers\Api\AgentShortcutController::class, 'destroy']);

    Route::middleware('role:Agent,sanctum')->group(function () {
        Route::get('/agent/laporan/{gangguan}', [GangguanController::class, 'showForAgent']);
    });

    Route::middleware('role:Agent|Management|Non-CSO,sanctum')->group(function () {
        Route::get('/agent/dashboard', [AuthController::class, 'agentDashboard']);

        // Operational Templates (Agent, Management & Non-CSO)
        Route::get('/operational-templates', [\App\Http\Controllers\Api\OperationalTemplateController::class, 'index']);
        Route::post('/operational-templates', [\App\Http\Controllers\Api\OperationalTemplateController::class, 'store']);
        Route::get('/operational-templates/{operationalTemplate}', [\App\Http\Controllers\Api\OperationalTemplateController::class, 'show']);
        Route::put('/operational-templates/{operationalTemplate}', [\App\Http\Controllers\Api\OperationalTemplateController::class, 'update']);
        Route::delete('/operational-templates/{operationalTemplate}', [\App\Http\Controllers\Api\OperationalTemplateController::class, 'destroy']);
    });

    Route::middleware('role:Agent|Management|Non-CSO|TS|Admin|SPV|DC,sanctum')->group(function () {
        // Monitoring Cuti: Rekap, List Requests, & Input Permohonan Cuti/Req OFF
        Route::get('/cuti/settings', [\App\Http\Controllers\Api\CutiController::class, 'getSettings']);
        Route::get('/cuti/daily-quota', [\App\Http\Controllers\Api\CutiController::class, 'dailyQuota']);
        Route::get('/cuti/rekap', [\App\Http\Controllers\Api\CutiController::class, 'rekap']);
        Route::get('/cuti/naker-history', [\App\Http\Controllers\Api\CutiController::class, 'nakerHistory']);
        Route::get('/cuti/requests', [\App\Http\Controllers\Api\CutiController::class, 'listRequests']);
        Route::get('/cuti/schedule-matrix', [\App\Http\Controllers\Api\CutiController::class, 'scheduleMatrix']);
        Route::get('/cuti/final-schedules', [\App\Http\Controllers\Api\CutiFinalScheduleController::class, 'index']);
        Route::get('/cuti/final-schedules/matrix', [\App\Http\Controllers\Api\CutiFinalScheduleController::class, 'matrix']);
        Route::post('/cuti/requests', [\App\Http\Controllers\Api\CutiController::class, 'storeRequest']);
        Route::post('/cuti/requests/{cutiRequest}/cancel', [\App\Http\Controllers\Api\CutiController::class, 'cancelRequest']);
        // Pengajuan CTD (Cuti Mendadak) hari-H bulan berjalan oleh Agent/Naker (atau pencatatan DC)
        Route::post('/cuti/ctd', [\App\Http\Controllers\Api\CutiController::class, 'storeCtd']);
        Route::get('/cubicles', [\App\Http\Controllers\Api\CubicleController::class, 'index']);

        // Profile PA per akun (semua role)
        Route::get('/report-pa/me', [\App\Http\Controllers\Api\ReportPaController::class, 'me']);
        Route::get('/report-pa/templates', [\App\Http\Controllers\Api\ReportPaController::class, 'templates']);
    });

    Route::middleware('role:Admin|SPV|DC|Management,sanctum')->group(function () {
        // Report All PA & Setting PA (khusus Admin, SPV, DC, Management)
        Route::get('/report-pa/all', [\App\Http\Controllers\Api\ReportPaController::class, 'all']);
        Route::get('/report-pa/settings', [\App\Http\Controllers\Api\ReportPaController::class, 'settings']);
        Route::put('/report-pa/targets', [\App\Http\Controllers\Api\ReportPaController::class, 'updateTargets']);
        Route::put('/report-pa/user-targets', [\App\Http\Controllers\Api\ReportPaController::class, 'updateUserTargets']);
        Route::delete('/report-pa/user-targets/{user}', [\App\Http\Controllers\Api\ReportPaController::class, 'deleteUserTargets']);
        Route::get('/report-pa/uploads', [\App\Http\Controllers\Api\ReportPaController::class, 'uploads']);
        Route::post('/report-pa/uploads/preview', [\App\Http\Controllers\Api\ReportPaController::class, 'previewUpload']);
        Route::post('/report-pa/uploads', [\App\Http\Controllers\Api\ReportPaController::class, 'upload']);
        Route::delete('/report-pa/uploads/{upload}', [\App\Http\Controllers\Api\ReportPaController::class, 'deleteUpload']);
        Route::get('/report-pa/team-values', [\App\Http\Controllers\Api\ReportPaController::class, 'teamValues']);
        Route::post('/report-pa/paste-save', [\App\Http\Controllers\Api\ReportPaController::class, 'savePasteValues']);
        Route::get('/report-pa/users/{user}', [\App\Http\Controllers\Api\ReportPaController::class, 'show']);
        Route::put('/report-pa/users/{user}', [\App\Http\Controllers\Api\ReportPaController::class, 'updateValues']);
    });

    Route::middleware('role:Agent|TS|Admin|SPV|DC,sanctum')->group(function () {
        // Active Incidents check, Me-Too & Tambah Gangguan (bukan untuk Management / Non-CSO)
        Route::get('/gangguan/active-incidents', [GangguanController::class, 'activeIncidents']);
        Route::post('/gangguan/{gangguan}/join-incident', [GangguanController::class, 'joinIncident']);
        Route::post('/gangguan', [GangguanController::class, 'store']);
    });

    Route::middleware('role:Admin|SPV|DC,sanctum')->group(function () {
        // Dashboard Statistik & Monitoring Perubahan Naker Digi DC (khusus DC / SPV / Admin)
        Route::get('/cuti/dc-dashboard', [\App\Http\Controllers\Api\CutiController::class, 'dcDashboard']);
        Route::get('/cuti/monitoring-changes', [\App\Http\Controllers\Api\CutiController::class, 'monitoringChanges']);
        Route::delete('/cuti/monitoring-changes/item', [\App\Http\Controllers\Api\CutiController::class, 'deleteMonitoringChangeItem']);
        Route::post('/cuti/monitoring-changes/clear', [\App\Http\Controllers\Api\CutiController::class, 'clearMonitoringChanges']);
        // Upload & Hapus Jadwal Final (khusus DC / SPV / Admin)
        Route::post('/cuti/final-schedules/preview', [\App\Http\Controllers\Api\CutiFinalScheduleController::class, 'preview']);
        Route::post('/cuti/final-schedules', [\App\Http\Controllers\Api\CutiFinalScheduleController::class, 'store']);
        Route::delete('/cuti/final-schedules/{finalSchedule}', [\App\Http\Controllers\Api\CutiFinalScheduleController::class, 'destroy']);
        // Upload & Kelola Labul Kehadiran & Ketepatan Hadir (khusus DC / SPV / Admin)
        Route::get('/cuti/labul', [\App\Http\Controllers\Api\CutiLabulController::class, 'index']);
        Route::get('/cuti/labul/template', [\App\Http\Controllers\Api\CutiLabulController::class, 'downloadTemplate']);
        Route::get('/cuti/labul/{labul}/file', [\App\Http\Controllers\Api\CutiLabulController::class, 'downloadFile']);
        Route::get('/cuti/labul/{labul}', [\App\Http\Controllers\Api\CutiLabulController::class, 'show']);
        Route::post('/cuti/labul/preview', [\App\Http\Controllers\Api\CutiLabulController::class, 'preview']);
        Route::post('/cuti/labul/manual', [\App\Http\Controllers\Api\CutiLabulController::class, 'storeManual']);
        Route::post('/cuti/labul', [\App\Http\Controllers\Api\CutiLabulController::class, 'store']);
        Route::delete('/cuti/labul/{labul}', [\App\Http\Controllers\Api\CutiLabulController::class, 'destroy']);
        // Setting Kuota & Rules Kelayakan Cuti + TMT Naker & Profil Operasional
        Route::post('/cuti/settings', [\App\Http\Controllers\Api\CutiController::class, 'updateSettings']);
        Route::post('/cuti/naker-tenure', [\App\Http\Controllers\Api\CutiController::class, 'updateNakerTenure']);
        Route::post('/cuti/naker-profile', [\App\Http\Controllers\Api\CutiController::class, 'updateNakerProfile']);
        Route::post('/cuti/naker-resign-status', [\App\Http\Controllers\Api\CutiController::class, 'updateNakerResignStatus']);
        // Approval & Switch Jadwal Cuti oleh DC
        Route::post('/cuti/requests/{cutiRequest}/approve', [\App\Http\Controllers\Api\CutiController::class, 'approveRequest']);
        // Edit / Custom Jadwal Per Kolom (Sel Matriks)
        Route::post('/cuti/update-schedule-cell', [\App\Http\Controllers\Api\CutiController::class, 'updateScheduleCell']);
        // ACC Perusahaan (Forecast -> Jadwal Actual)
        Route::post('/cuti/batch-approve-company', [\App\Http\Controllers\Api\CutiController::class, 'batchApproveCompany']);
    });

    Route::middleware('role:Admin|SPV|TS|DC,sanctum')->group(function () {
        // Desk Control Overview API
        Route::get('/dc/overview', [\App\Http\Controllers\Api\DeskControlController::class, 'overview']);

        // Spike alerts & Bulk merge (Must be above /gangguan/{gangguan})
        Route::get('/gangguan/spike-alerts', [GangguanController::class, 'spikeAlerts']);
        Route::post('/gangguan/bulk-merge', [GangguanController::class, 'bulkMerge']);
        Route::post('/gangguan/{gangguan}/unmerge', [GangguanController::class, 'unmerge']);

        Route::get('/gangguan', [GangguanController::class, 'index']);
        Route::get('/gangguan/{gangguan}', [GangguanController::class, 'show']);
        Route::delete('/gangguan/{gangguan}', [GangguanController::class, 'destroy']);
        Route::get('/ts/my-stats', [GangguanController::class, 'myTsStats']);

        Route::get('/users', [\App\Http\Controllers\Api\UserController::class, 'index']);
        Route::post('/users', [\App\Http\Controllers\Api\UserController::class, 'store']);
        Route::put('/users/{user}', [\App\Http\Controllers\Api\UserController::class, 'update']);
        Route::patch('/users/{user}', [\App\Http\Controllers\Api\UserController::class, 'update']);
        Route::post('/users/import/preview', [\App\Http\Controllers\Api\UserController::class, 'previewImport']);
        Route::get('/users/import/batches', [\App\Http\Controllers\Api\UserController::class, 'listImportBatches']);
        Route::post('/users/import/batches', [\App\Http\Controllers\Api\UserController::class, 'startImportBatch']);
        Route::post('/users/import/batches/rollback-period-preview', [\App\Http\Controllers\Api\UserController::class, 'previewRollbackPeriod']);
        Route::post('/users/import/batches/rollback-period', [\App\Http\Controllers\Api\UserController::class, 'rollbackPeriod']);
        Route::get('/users/import/batches/{batch}', [\App\Http\Controllers\Api\UserController::class, 'showImportBatch']);
        Route::get('/users/import/batches/{batch}/rollback-preview', [\App\Http\Controllers\Api\UserController::class, 'previewRollbackBatch']);
        Route::post('/users/import/batches/{batch}/rollback', [\App\Http\Controllers\Api\UserController::class, 'rollbackBatch']);
        Route::post('/users/import', [\App\Http\Controllers\Api\UserController::class, 'importAgents']);
        Route::delete('/users/{user}', [\App\Http\Controllers\Api\UserController::class, 'destroy']);
    });

    Route::middleware('role:TS|Agent|Admin|SPV|DC,sanctum')->group(function () {
        Route::put('/gangguan/{gangguan}', [GangguanController::class, 'update']);
        Route::patch('/gangguan/{gangguan}', [GangguanController::class, 'update']);
        Route::post('/gangguan/{gangguan}/upload', [EvidenceController::class, 'upload']);
        Route::delete('/evidence/{evidence}', [EvidenceController::class, 'destroy']);
    });

    Route::middleware('role:Admin|SPV|TS|DC,sanctum')->group(function () {
        Route::get('/summary', [SummaryController::class, 'index']);
        Route::get('/summary/daily', [SummaryController::class, 'daily']);
        Route::get('/summary/weekly', [SummaryController::class, 'weekly']);
        Route::get('/summary/monthly', [SummaryController::class, 'monthly']);

        // Settings (baca) & Tanda Tangan Sendiri — bisa diakses Admin dan TS
        Route::get('/settings', [\App\Http\Controllers\Api\SettingController::class, 'index']);
        Route::post('/users/upload-signature', [\App\Http\Controllers\Api\UserController::class, 'uploadSignature']);
        Route::delete('/users/signature', [\App\Http\Controllers\Api\UserController::class, 'deleteSignature']);
    });

    Route::middleware('role:Admin|SPV,sanctum')->group(function () {
        Route::get('/backups', [BackupController::class, 'index']);
        Route::post('/backups/download', [BackupController::class, 'download']);
        Route::post('/backups/restore', [BackupController::class, 'restore']);
        Route::post('/backups/trigger', [BackupController::class, 'trigger']);

        Route::post('/cubicles/import/preview', [\App\Http\Controllers\Api\CubicleController::class, 'previewImport']);
        Route::post('/cubicles/import', [\App\Http\Controllers\Api\CubicleController::class, 'importBatch']);

        Route::post('/settings', [\App\Http\Controllers\Api\SettingController::class, 'update']);
        Route::post('/settings/upload-logo', [\App\Http\Controllers\Api\SettingController::class, 'uploadLogo']);
        Route::delete('/settings/logo', [\App\Http\Controllers\Api\SettingController::class, 'deleteLogo']);
        Route::post('/settings/upload-koord-signature', [\App\Http\Controllers\Api\SettingController::class, 'uploadKoordSignature']);
        Route::delete('/settings/koord-signature', [\App\Http\Controllers\Api\SettingController::class, 'deleteKoordSignature']);
    });
});
