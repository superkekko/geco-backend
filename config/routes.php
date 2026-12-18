<?php

declare(strict_types=1);

use Geco\Controllers\AuthController;
use Geco\Controllers\ProjectController;
use Geco\Controllers\SiteController;
use Geco\Controllers\StatusController;
use Geco\Controllers\TaskController;
use Geco\Controllers\IssueController;
use Geco\Controllers\TimesheetController;
use Geco\Controllers\ClientController;
use Geco\Controllers\InvoiceController;
use Geco\Controllers\UserController;
use Geco\Controllers\DashboardController;
use Geco\Controllers\CompanyController;
use Geco\Controllers\EmployeeController;
use Geco\Controllers\ScheduleController;
use Geco\Controllers\QuotationController;
use Geco\Controllers\ExportImportController;
use Geco\Controllers\FileController;
use Geco\Controllers\CronController;
use Geco\Controllers\NotificationController;
use Geco\Middleware\AuditMiddleware;
use Geco\Middleware\JwtMiddleware;
use Geco\Services\AuditService;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {

    // ---------------------------------------------------------------
    // Route pubbliche (nessun JWT richiesto)
    // ---------------------------------------------------------------
    $app->group('/api/auth', function (RouteCollectorProxy $group): void {
        $group->post('/login',           [AuthController::class, 'login']);
        $group->post('/refresh',         [AuthController::class, 'refresh']);
        $group->post('/forgot-password', [AuthController::class, 'forgotPassword']);
        $group->post('/reset-password',  [AuthController::class, 'resetPassword']);
    });

    // ---------------------------------------------------------------
    // Route protette — richiedono JWT valido
    // ---------------------------------------------------------------
    $app->group('/api', function (RouteCollectorProxy $group): void {

        // Auth
        $group->post('/auth/logout', [AuthController::class, 'logout']);

        // Dashboard
        $group->get('/dashboard',                  [DashboardController::class, 'index']);
        $group->get('/dashboard/{type}',           [DashboardController::class, 'byType']);

        // Progetti
        $group->get('/projects',                   [ProjectController::class, 'index']);
        $group->post('/projects',                  [ProjectController::class, 'store']);
        $group->get('/projects/{id:[0-9]+}',       [ProjectController::class, 'show']);
        $group->put('/projects/{id:[0-9]+}',       [ProjectController::class, 'update']);
        $group->delete('/projects/{id:[0-9]+}',    [ProjectController::class, 'destroy']);
        $group->get('/projects/{id:[0-9]+}/economics', [ProjectController::class, 'economics']);
        $group->get('/projects/{id:[0-9]+}/forecast', [ProjectController::class, 'forecastIndex']);
        $group->post('/projects/{id:[0-9]+}/forecast', [ProjectController::class, 'forecastStore']);
        $group->delete('/projects/{id:[0-9]+}/forecast/{forecastId:[0-9]+}', [ProjectController::class, 'forecastDestroy']);

        // Task
        $group->get('/tasks',                      [TaskController::class, 'index']);
        $group->post('/tasks',                     [TaskController::class, 'store']);
        $group->get('/tasks/{id:[0-9]+}',          [TaskController::class, 'show']);
        $group->put('/tasks/{id:[0-9]+}',          [TaskController::class, 'update']);
        $group->delete('/tasks/{id:[0-9]+}',       [TaskController::class, 'destroy']);
        $group->get('/projects/{id:[0-9]+}/tasks', [TaskController::class, 'byProject']);

        // Issue
        $group->get('/issues',                     [IssueController::class, 'index']);
        $group->post('/issues',                    [IssueController::class, 'store']);
        $group->get('/issues/{id:[0-9]+}',         [IssueController::class, 'show']);
        $group->put('/issues/{id:[0-9]+}',         [IssueController::class, 'update']);
        $group->delete('/issues/{id:[0-9]+}',      [IssueController::class, 'destroy']);

        // Timesheet
        $group->get('/timesheets/counters',        [TimesheetController::class, 'counters']);
        $group->get('/sites',                      [SiteController::class, 'index']);
        $group->post('/sites',                     [SiteController::class, 'create']);
        $group->put('/sites/{id:[0-9]+}',          [SiteController::class, 'update']);
        $group->delete('/sites/{id:[0-9]+}',       [SiteController::class, 'delete']);
        $group->get('/statuses/{entity}',          [StatusController::class, 'index']);
        $group->put('/statuses/{entity}',          [StatusController::class, 'update']);
        $group->get('/timesheets/export',          [TimesheetController::class, 'exportSummary']);
        $group->get('/timesheets',                 [TimesheetController::class, 'index']);
        $group->post('/timesheets',                [TimesheetController::class, 'store']);
        $group->get('/timesheets/{id:[0-9]+}',     [TimesheetController::class, 'show']);
        $group->put('/timesheets/{id:[0-9]+}',     [TimesheetController::class, 'update']);
        $group->get('/timesheets/{id:[0-9]+}/xlsx', [TimesheetController::class, 'exportDetail']);

        // Clienti
        $group->get('/clients',                    [ClientController::class, 'index']);
        $group->post('/clients',                   [ClientController::class, 'store']);
        $group->get('/clients/{id:[0-9]+}',        [ClientController::class, 'show']);
        $group->put('/clients/{id:[0-9]+}',        [ClientController::class, 'update']);
        $group->delete('/clients/{id:[0-9]+}',     [ClientController::class, 'destroy']);

        // Fatture
        $group->get('/invoices',                   [InvoiceController::class, 'index']);
        $group->post('/invoices',                  [InvoiceController::class, 'store']);
        $group->get('/invoices/{id:[0-9]+}',       [InvoiceController::class, 'show']);
        $group->put('/invoices/{id:[0-9]+}',       [InvoiceController::class, 'update']);
        $group->delete('/invoices/{id:[0-9]+}',    [InvoiceController::class, 'destroy']);
        $group->get('/invoices/{id:[0-9]+}/pdf',   [InvoiceController::class, 'pdf']);
        $group->get('/invoices/{id:[0-9]+}/xml',   [InvoiceController::class, 'xml']);

        // Utenti (elenco/gestione: permessi user-*; /users/me/*: ogni utente su se stesso)
        $group->get('/users',                      [UserController::class, 'index']);
        $group->post('/users',                     [UserController::class, 'store']);
        $group->get('/users/me',                   [UserController::class, 'me']);
        $group->get('/users/me/skills',             [UserController::class, 'skills']);
        $group->post('/users/me/skills',            [UserController::class, 'storeSkill']);
        $group->put('/users/me/skills/{id:[0-9]+}', [UserController::class, 'updateSkill']);
        $group->delete('/users/me/skills/{id:[0-9]+}', [UserController::class, 'destroySkill']);
        $group->post('/users/me/avatar',            [UserController::class, 'uploadAvatar']);
        $group->put('/users/{id:[0-9]+}',          [UserController::class, 'update']);
        $group->delete('/users/{id:[0-9]+}',       [UserController::class, 'destroy']);

        // Company (multi-tenant — SuperAdmin/Admin)
        $group->get('/companies',                  [CompanyController::class, 'index']);
        $group->post('/companies',                 [CompanyController::class, 'store']);
        $group->get('/companies/{id:[0-9]+}',      [CompanyController::class, 'show']);
        $group->put('/companies/{id:[0-9]+}',      [CompanyController::class, 'update']);
        $group->get('/companies/{id:[0-9]+}/invoices', [CompanyController::class, 'invoices']);

        // Dipendenti (HR)
        $group->get('/employees',                  [EmployeeController::class, 'index']);
        $group->post('/employees',                 [EmployeeController::class, 'store']);
        $group->get('/employees/{id:[0-9]+}',      [EmployeeController::class, 'show']);
        $group->put('/employees/{id:[0-9]+}',      [EmployeeController::class, 'update']);
        $group->delete('/employees/{id:[0-9]+}',   [EmployeeController::class, 'destroy']);

        // Pianificazione risorse (schedule)
        $group->get('/schedule',                   [ScheduleController::class, 'index']);
        $group->post('/schedule',                  [ScheduleController::class, 'store']);
        $group->put('/schedule/{id:[0-9]+}',       [ScheduleController::class, 'update']);
        $group->delete('/schedule/{id:[0-9]+}',    [ScheduleController::class, 'destroy']);

        // Preventivi (quotation)
        $group->get('/quotations',                 [QuotationController::class, 'index']);
        $group->post('/quotations',                [QuotationController::class, 'store']);
        $group->get('/quotations/{id:[0-9]+}',     [QuotationController::class, 'show']);
        $group->put('/quotations/{id:[0-9]+}',     [QuotationController::class, 'update']);
        $group->delete('/quotations/{id:[0-9]+}',  [QuotationController::class, 'destroy']);

        // Operazioni massive (export/import) — solo Admin/SuperAdmin
        $group->get('/export/{type}',              [ExportImportController::class, 'export']);
        $group->post('/import/{type}',             [ExportImportController::class, 'import']);

        // Allegati (generico, riusato da tutti i moduli)
        $group->get('/files',                      [FileController::class, 'index']);
        $group->post('/files',                     [FileController::class, 'store']);
        $group->get('/files/{id:[0-9]+}/download', [FileController::class, 'download']);
        $group->delete('/files/{id:[0-9]+}',       [FileController::class, 'destroy']);

        // Registro azioni sensibili (Admin/SuperAdmin)
        $group->get('/audit-log',                   [\Geco\Controllers\AuditController::class, 'index']);

        // Notifiche in-app
        $group->get('/notifications',               [NotificationController::class, 'index']);
        $group->get('/notifications/unread-count',  [NotificationController::class, 'unreadCount']);
        $group->post('/notifications/read-all',     [NotificationController::class, 'markAllRead']);
        $group->post('/notifications/{id:[0-9]+}/read', [NotificationController::class, 'markRead']);

        // Cron (solo SuperAdmin)
        $group->get('/cron',                [CronController::class, 'index']);
        $group->put('/cron/{key}',          [CronController::class, 'update']);
        $group->post('/cron/{key}/run',     [CronController::class, 'run']);

    })->addMiddleware(new AuditMiddleware($app->getContainer()->get(AuditService::class)))
      ->addMiddleware(new JwtMiddleware($app->getContainer()));
};
