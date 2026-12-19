<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Geco\Services\{AccessService,AuthService,ClientService,CompanyService,CronService,DashboardService,EmployeeService,AuditService,EventService,ExportService,FileService,HolidayService,ImportService,InvoiceService,InvoicePdfService,InvoiceXmlService,IssueService,MailService,ProjectForecastService,ProjectService,QuotationService,ScheduleService,SiteService,StatusService,TaskService,TimesheetService,TimesheetExportService,UserService};
use Geco\Controllers\{AuditController,AuthController,ClientController,CompanyController,CronController,DashboardController,EmployeeController,ExportImportController,FileController,InvoiceController,IssueController,NotificationController,ProjectController,QuotationController,ScheduleController,SiteController,StatusController,TaskController,TimesheetController,UserController};
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

return function (ContainerBuilder $containerBuilder): void {
    $containerBuilder->addDefinitions([

        'settings' => [
            'jwt' => [
                'secret'         => $_ENV['JWT_SECRET']       ?? 'change-me',
                'expiry'         => (int)($_ENV['JWT_EXPIRY_HOURS'] ?? 8),
                'refresh_expiry' => (int)($_ENV['JWT_REFRESH_DAYS'] ?? 7),
            ],
            'app' => [
                'env'                 => $_ENV['APP_ENV']              ?? 'development',
                'url'                 => $_ENV['APP_URL']              ?? 'http://localhost:8080',
                'max_failed_attempts' => (int)($_ENV['MAX_FAILED_ATTEMPTS'] ?? 5),
                'lockout_minutes'     => max(1, (int)($_ENV['LOCKOUT_MINUTES'] ?? 15)),
                'rate_limit_window_minutes' => max(1, (int)($_ENV['RATE_LIMIT_WINDOW_MINUTES'] ?? 15)),
                'rate_limit_login_per_ip'   => max(1, (int)($_ENV['RATE_LIMIT_LOGIN_PER_IP'] ?? 20)),
            ],
            'mail' => [
                'host'         => $_ENV['MAIL_HOST']         ?? '',
                'port'         => (int)($_ENV['MAIL_PORT']   ?? 587),
                'encryption'   => $_ENV['MAIL_ENCRYPTION']   ?? 'tls', // tls | ssl | none
                'username'     => $_ENV['MAIL_USERNAME']     ?? '',
                'password'     => $_ENV['MAIL_PASSWORD']     ?? '',
                'from_address' => $_ENV['MAIL_FROM_ADDRESS'] ?? 'no-reply@localhost',
                'from_name'    => $_ENV['MAIL_FROM_NAME']    ?? 'GECO',
            ],
            'storage' => [
                'upload_path'   => $_ENV['UPLOAD_PATH'] ?? (__DIR__ . '/../data/upload'),
                'max_upload_mb' => (int) ($_ENV['MAX_UPLOAD_MB'] ?? 25),
            ],
            // Identità fiscale del gestore della piattaforma SaaS — usata come
            // "emittente" sulle fatture di abbonamento generate automaticamente
            // per i tenant (company_id=0, vedi CompanyService::createSubscriptionInvoice).
            'saas' => [
                'provider_name'      => $_ENV['SAAS_PROVIDER_NAME']      ?? '',
                'provider_piva'      => $_ENV['SAAS_PROVIDER_PIVA']      ?? '',
                'provider_cf'        => $_ENV['SAAS_PROVIDER_CF']        ?? null,
                'provider_sede'      => $_ENV['SAAS_PROVIDER_SEDE']      ?? '',
                'provider_telefono'  => $_ENV['SAAS_PROVIDER_TELEFONO']  ?? null,
                'provider_mail'      => $_ENV['SAAS_PROVIDER_MAIL']      ?? '',
                'provider_pec'       => $_ENV['SAAS_PROVIDER_PEC']       ?? '',
            ],
        ],

        // Slim ha bisogno di una ResponseFactory registrata esplicitamente
        // (usata dai middleware e dall'error handler).
        Psr\Http\Message\ResponseFactoryInterface::class => function (): Psr\Http\Message\ResponseFactoryInterface {
            return new Slim\Psr7\Factory\ResponseFactory();
        },

        LoggerInterface::class => function (): LoggerInterface {
            $logger = new Logger('geco');
            $level  = ($_ENV['APP_ENV'] ?? 'development') === 'production' ? Level::Warning : Level::Debug;
            $logDir = __DIR__ . '/../var/log';
            if (!is_dir($logDir)) { mkdir($logDir, 0755, true); }
            // Un file al giorno (var/log/app-AAAA-MM-GG.log), ultimi 14 giorni; permessi 0640
            // perché i log contengono identificativi utente e percorsi.
            $logger->pushHandler(new RotatingFileHandler($logDir . '/app.log', 14, $level, true, 0640));
            return $logger;
        },

        MeekroDB::class => function (): MeekroDB {
            try {
                $host     = $_ENV['DB_HOST']     ?? '127.0.0.1';
                $user     = $_ENV['DB_USER']     ?? 'geco';
                $password = $_ENV['DB_PASSWORD'] ?? '';
                $dbName   = $_ENV['DB_NAME']     ?? 'geco';
                $port     = (int)($_ENV['DB_PORT'] ?? 3306);

                // Connessione PDO di prova: MeekroDB si collega solo alla prima
                // query, mentre così un DB irraggiungibile o con credenziali
                // errate fallisce subito con un messaggio chiaro.
                new PDO(
                    "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
                    $user, $password,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                );

                // MeekroDB 3.x si istanzia con DSN + credenziali posizionali.
                $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $dbName;
                return new MeekroDB($dsn, $user, $password);

            } catch (\PDOException $e) {
                throw new \RuntimeException('DB CONNECTION ERROR: ' . $e->getMessage());
            } catch (\Exception $e) {
                throw new \RuntimeException('MEEKRODB ERROR: ' . $e->getMessage());
            }
        },

        HolidayService::class  => fn(ContainerInterface $c) => new HolidayService(__DIR__ . '/../var/cache/holidays', $c->get(MeekroDB::class)),
        AccessService::class   => fn(ContainerInterface $c) => new AccessService($c->get(MeekroDB::class)),
        MailService::class     => fn(ContainerInterface $c) => new MailService($c->get(LoggerInterface::class), $c->get('settings'), $c->get(MeekroDB::class)),
        EventService::class    => fn(ContainerInterface $c) => new EventService($c->get(MeekroDB::class)),
        AuditService::class    => fn(ContainerInterface $c) => new AuditService($c->get(MeekroDB::class), $c->get(LoggerInterface::class), (int)($_ENV['AUDIT_RETENTION_DAYS'] ?? 365)),
        AuditController::class => fn(ContainerInterface $c) => new AuditController($c->get(AuditService::class), $c->get(AccessService::class)),
        AuthService::class     => fn(ContainerInterface $c) => new AuthService($c->get(MeekroDB::class), $c->get(LoggerInterface::class), $c->get('settings'), $c->get(MailService::class)),
        ProjectForecastService::class => fn(ContainerInterface $c) => new ProjectForecastService($c->get(MeekroDB::class)),
        ProjectService::class  => fn(ContainerInterface $c) => new ProjectService($c->get(MeekroDB::class), $c->get(AccessService::class), $c->get(ProjectForecastService::class)),
        SiteService::class     => fn(ContainerInterface $c) => new SiteService($c->get(MeekroDB::class)),
        StatusService::class   => fn(ContainerInterface $c) => new StatusService($c->get(MeekroDB::class)),
        TaskService::class     => fn(ContainerInterface $c) => new TaskService($c->get(MeekroDB::class), $c->get(AccessService::class), $c->get(StatusService::class)),
        IssueService::class    => fn(ContainerInterface $c) => new IssueService($c->get(MeekroDB::class), $c->get(AccessService::class), $c->get(StatusService::class)),
        ClientService::class   => fn(ContainerInterface $c) => new ClientService($c->get(MeekroDB::class), $c->get(AccessService::class)),
        InvoiceService::class  => fn(ContainerInterface $c) => new InvoiceService($c->get(MeekroDB::class), $c->get(AccessService::class)),
        InvoicePdfService::class => fn(ContainerInterface $c) => new InvoicePdfService($c->get(MeekroDB::class)),
        InvoiceXmlService::class => fn(ContainerInterface $c) => new InvoiceXmlService($c->get(MeekroDB::class)),
        UserService::class     => fn(ContainerInterface $c) => new UserService($c->get(MeekroDB::class), $c->get(LoggerInterface::class), $c->get(MailService::class)),
        DashboardService::class=> fn(ContainerInterface $c) => new DashboardService($c->get(MeekroDB::class), $c->get(AccessService::class), $c->get(StatusService::class)),
        TimesheetService::class=> fn(ContainerInterface $c) => new TimesheetService($c->get(MeekroDB::class), $c->get(AccessService::class), $c->get(HolidayService::class)),
        CompanyService::class  => fn(ContainerInterface $c) => new CompanyService($c->get(MeekroDB::class), $c->get(MailService::class), $c->get('settings'), $c->get(StatusService::class)),
        EmployeeService::class => fn(ContainerInterface $c) => new EmployeeService($c->get(MeekroDB::class), $c->get(AccessService::class)),
        ScheduleService::class => fn(ContainerInterface $c) => new ScheduleService($c->get(MeekroDB::class), $c->get(AccessService::class)),
        QuotationService::class=> fn(ContainerInterface $c) => new QuotationService($c->get(MeekroDB::class), $c->get(AccessService::class)),
        ExportService::class   => fn(ContainerInterface $c) => new ExportService($c->get(MeekroDB::class)),
        FileService::class     => fn(ContainerInterface $c) => new FileService($c->get(MeekroDB::class), $c->get(LoggerInterface::class), $c->get('settings')),
        CronService::class     => fn(ContainerInterface $c) => new CronService($c->get(MeekroDB::class), $c->get(FileService::class), $c->get(MailService::class), $c->get(EventService::class), $c->get(CompanyService::class), $c->get(ProjectForecastService::class), $c->get(LoggerInterface::class)),
        ImportService::class   => fn(ContainerInterface $c) => new ImportService($c->get(UserService::class)),

        AuthController::class      => fn(ContainerInterface $c) => new AuthController($c->get(AuthService::class), $c->get(AuditService::class)),
        ProjectController::class   => fn(ContainerInterface $c) => new ProjectController($c->get(ProjectService::class), $c->get(ProjectForecastService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        SiteController::class      => fn(ContainerInterface $c) => new SiteController($c->get(SiteService::class), $c->get(AccessService::class)),
        StatusController::class    => fn(ContainerInterface $c) => new StatusController($c->get(StatusService::class), $c->get(AccessService::class)),
        TaskController::class      => fn(ContainerInterface $c) => new TaskController($c->get(TaskService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        IssueController::class     => fn(ContainerInterface $c) => new IssueController($c->get(IssueService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        TimesheetExportService::class => fn(ContainerInterface $c) => new TimesheetExportService($c->get(MeekroDB::class), $c->get(TimesheetService::class)),
        TimesheetController::class => fn(ContainerInterface $c) => new TimesheetController($c->get(TimesheetService::class), $c->get(AccessService::class), $c->get(EventService::class), $c->get(TimesheetExportService::class)),
        ClientController::class    => fn(ContainerInterface $c) => new ClientController($c->get(ClientService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        InvoiceController::class   => fn(ContainerInterface $c) => new InvoiceController($c->get(InvoiceService::class), $c->get(AccessService::class), $c->get(InvoicePdfService::class), $c->get(InvoiceXmlService::class), $c->get(EventService::class)),
        UserController::class      => fn(ContainerInterface $c) => new UserController($c->get(UserService::class), $c->get(AccessService::class)),
        DashboardController::class => fn(ContainerInterface $c) => new DashboardController($c->get(DashboardService::class)),
        CompanyController::class   => fn(ContainerInterface $c) => new CompanyController($c->get(CompanyService::class), $c->get(AccessService::class), $c->get(InvoiceService::class)),
        EmployeeController::class  => fn(ContainerInterface $c) => new EmployeeController($c->get(EmployeeService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        ScheduleController::class  => fn(ContainerInterface $c) => new ScheduleController($c->get(ScheduleService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        QuotationController::class => fn(ContainerInterface $c) => new QuotationController($c->get(QuotationService::class), $c->get(AccessService::class), $c->get(EventService::class)),
        ExportImportController::class => fn(ContainerInterface $c) => new ExportImportController($c->get(ExportService::class), $c->get(ImportService::class), $c->get(AccessService::class)),
        FileController::class      => fn(ContainerInterface $c) => new FileController($c->get(FileService::class), $c->get(AccessService::class)),
        CronController::class      => fn(ContainerInterface $c) => new CronController($c->get(CronService::class), $c->get(AccessService::class)),
        NotificationController::class => fn(ContainerInterface $c) => new NotificationController($c->get(EventService::class)),
    ]);
};