<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;

/**
 * Gestisce i controlli di accesso.
 * Nessuna ereditarietà — è un servizio iniettato nei controller.
 * I risultati per richiesta vengono memoizzati per evitare query N+1.
 */
class AccessService
{
    // Cache in-memory per la durata della richiesta
    private array $cache = [];

    // Mappa gruppo → permessi di scrittura/azione. La LETTURA dei dati non passa
    // da qui: è limitata dal perimetro di AccessService::getAccessibleIds().
    // 'company-read' è l'unico permesso di lettura, richiesto da CompanyController.
    private array $rolePermissions = [
        'SuperAdmin'         => ['*'],
        'Admin'              => ['*'],
        'Project Manager'    => ['prj-add','prj-edit','task-add','task-edit','issue-add','issue-edit','timesheet-add','schedule-add','schedule-edit','schedule-delete','user-view'],
        'Tech Leader'        => ['task-add','task-edit','issue-add','issue-edit','timesheet-add','user-view'],
        'Project Supervisor' => ['prj-add','task-add','timesheet-add','user-view'],
        'Seller'             => ['client-add','client-edit','invoice-add','quotation-add','quotation-edit','timesheet-add','user-view'],
        'Seller Supervisor'  => ['client-edit','quotation-edit','quotation-delete','timesheet-add','user-view'],
        'Accounting'         => ['invoice-add','invoice-edit','timesheet-add','timesheet-add-others','timesh-approve','company-read','user-view'],
        'Human Resource'     => ['employee-add','employee-edit','employee-delete','timesheet-add','timesheet-add-others','timesh-approve','user-view'],
        'User'               => ['timesheet-add', 'user-view'],
    ];

    /** Tabelle a cui un record può fare riferimento (tutte con colonna company_id). */
    private const REFERENCE_TABLES = ['client', 'project', 'task', 'issue'];

    /**
     * I riferimenti a altri record (cliente, progetto, task padre...) arrivano
     * dal client e devono puntare a record della stessa company dell'utente:
     * altrimenti si potrebbero collegare o copiare dati di un'altra company.
     *
     * @param array<string,string> $map  campo del body => tabella referenziata
     */
    /** L'utente (usr_id) esiste nella company e non è un SuperAdmin: può essere collegato a un dipendente. */
    public function userLinkableInCompany(array $user, mixed $usrId): bool
    {
        if ($usrId === null || $usrId === '') {
            return true;
        }
        $row = $this->db->queryFirstRow(
            'SELECT gruppo FROM user WHERE usr_id = %s AND company_id = %i', (string) $usrId, (int) $user['company_id']
        );
        return $row !== null && !str_contains((string) $row['gruppo'], 'SuperAdmin');
    }

    public function referencesInCompany(array $user, array $data, array $map): bool
    {
        $companyId = (int) $user['company_id'];
        foreach ($map as $field => $table) {
            if (!in_array($table, self::REFERENCE_TABLES, true)) {
                return false;
            }
            $value = $data[$field] ?? null;
            if ($value === null || $value === '' || (int) $value === 0) {
                continue;
            }
            $found = (int) $this->db->queryFirstField(
                "SELECT COUNT(1) FROM `{$table}` WHERE id = %i AND company_id = %i",
                (int) $value, $companyId
            );
            if ($found === 0) {
                return false;
            }
        }
        return true;
    }

    public function __construct(
        private readonly MeekroDB $db,
    ) {}

    /**
     * Controlla se l'utente può eseguire una funzione specifica.
     */
    public function canDo(array $user, string $permission): bool
    {
        $groups = array_map('trim', explode(',', $user['group'] ?? ''));

        foreach ($groups as $group) {
            $permissions = $this->rolePermissions[$group] ?? [];
            if (in_array('*', $permissions, true) || in_array($permission, $permissions, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True solo per gli utenti SuperAdmin (gestione multi-company).
     * A differenza di canDo(), non viene mai soddisfatta dal permesso jolly '*'
     * assegnato ad Admin, perché la gestione cross-tenant è un caso a parte.
     */
    public function isSuperAdmin(array $user): bool
    {
        $groups = array_map('trim', explode(',', $user['group'] ?? ''));
        return in_array('SuperAdmin', $groups, true);
    }

    /**
     * Gestione della piattaforma (anagrafica company, lingua/valuta, pannello Cron):
     * SuperAdmin nel SaaS; in modalità standalone (una sola company, nessun SuperAdmin) l'Admin.
     * Non estende la visibilità dei dati: per quella resta valido isSuperAdmin().
     */
    public function canManagePlatform(array $user): bool
    {
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        $groups = array_map('trim', explode(',', $user['group'] ?? ''));
        return \Geco\Support\Standalone::enabled() && in_array('Admin', $groups, true);
    }

    /**
     * Controlla se l'utente può accedere a una risorsa generica per tipo.
     * Usato da TaskController, IssueController, ClientController, ecc.
     */
    public function canAccessResource(array $user, int $resourceId, string $type): bool
    {
        // SuperAdmin gestisce SOLO le fatture di abbonamento SaaS (company_id=0)
        // — MAI le fatture emesse da una company verso i propri clienti, che
        // sono dati interni alla company esattamente come task/client/
        // dipendenti. Da qui il controllo esplicito sul company_id reale
        // della fattura, non un bypass incondizionato per tipo.
        if ($type === 'invoice' && $this->isSuperAdmin($user)) {
            $companyId = $this->db->queryFirstField('SELECT company_id FROM invoice WHERE id = %i', $resourceId);
            return $companyId !== null && (int) $companyId === 0;
        }

        $ids = $this->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], $type);
        $integerIds = array_map('intval', $ids);
        return in_array($resourceId, $integerIds, true);
    }

    /**
     * Controlla se l'utente può accedere a un progetto specifico.
     */
    public function canAccessProject(array $user, int $projectId): bool
    {
        $ids = $this->getAccessibleIds($user['usr_id'], $user['group'], $user['company_id'], 'prj');
        $integerIds = array_map('intval', $ids);
        return in_array($projectId, $integerIds, true);
    }

    /**
     * Restituisce gli ID delle risorse accessibili all'utente per tipo.
     * Memoizzato per la durata della richiesta.
     */
    public function getAccessibleIds(string $userId, string $group, int $companyId, string $type): array
    {
        $cacheKey = "{$userId}_{$group}_{$companyId}_{$type}";

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $ids = $this->queryAccessibleIds($userId, $group, $companyId, $type);
        $this->cache[$cacheKey] = $ids;

        return $ids;
    }

    private function queryAccessibleIds(string $userId, string $group, int $companyId, string $type): array
    {
        $groups = array_map('trim', explode(',', $group));

        // La company è un caso a parte: la riga stessa rappresenta l'azienda,
        // non ha una colonna company_id che la leghi a sé stessa.
        if ($type === 'company') {
            return $this->getCompanyIds($groups, $companyId);
        }

        // SuperAdmin non deve MAI vedere dati interni alle company (task,
        // client, progetti, dipendenti, timesheet, ...) — punto, nessuna
        // eccezione qui. L'accesso cross-company alle fatture (intenzionale,
        // per la fatturazione SaaS) passa da percorsi espliciti e dedicati
        // (InvoiceService::listForUser, AccessService::canAccessResource),
        // mai da questo metodo generico.
        if (in_array('SuperAdmin', $groups, true)) {
            return [];
        }

        $isAdmin = array_intersect(['Admin'], $groups);

        // HR e Accounting vedono tutti i progetti della company: serve per
        // la select progetto quando generano/compilano un timesheet "conto
        // terzi" (altrimenti vedrebbero solo i progetti di cui sono
        // manager/supervisor/tecnico/venditore/pmo, praticamente mai per
        // questi due ruoli). Ambito volutamente limitato ai soli progetti:
        // task/issue restano sul giro normale (getTaskIds/getIssueIds
        // chiamano getProjectIds() direttamente, non passano di qui).
        if ($type === 'prj' && array_intersect(['Human Resource', 'Accounting'], $groups)) {
            return $this->db->queryFirstColumn('SELECT id FROM project WHERE company_id=%i', $companyId);
        }

        // Admin vede tutto nella propria company
        if (!empty($isAdmin)) {
            return match($type) {
                'prj'      => $this->db->queryFirstColumn('SELECT id FROM project WHERE company_id=%i', $companyId),
                'task'     => $this->db->queryFirstColumn('SELECT id FROM task WHERE company_id=%i', $companyId),
                'issue'    => $this->db->queryFirstColumn('SELECT id FROM issue WHERE company_id=%i', $companyId),
                'client'   => $this->db->queryFirstColumn('SELECT id FROM client WHERE company_id=%i', $companyId),
                'invoice'  => $this->db->queryFirstColumn('SELECT id FROM invoice WHERE company_id=%i', $companyId),
                'timesheet' => $this->db->queryFirstColumn('SELECT id FROM timesheet WHERE company_id=%i', $companyId),
                'employee' => $this->db->queryFirstColumn('SELECT id FROM employee WHERE company_id=%i', $companyId),
                'schedule' => $this->db->queryFirstColumn('SELECT id FROM schedule WHERE company_id=%i', $companyId),
                'quotation'=> $this->db->queryFirstColumn('SELECT id FROM quotation WHERE company_id=%i', $companyId),
                'schedule-resource' => $this->db->queryFirstColumn('SELECT id FROM user WHERE company_id=%i', $companyId),
                default    => [],
            };
        }

        return match($type) {
            'prj'               => $this->getProjectIds($userId, $groups, $companyId),
            'task'              => $this->getTaskIds($userId, $groups, $companyId),
            'issue'             => $this->getIssueIds($userId, $groups, $companyId),
            'client'            => $this->getClientIds($userId, $groups, $companyId),
            'invoice'           => $this->getInvoiceIds($userId, $groups, $companyId),
            'timesheet'         => $this->getTimesheetIds($userId, $groups, $companyId),
            'employee'          => $this->getEmployeeIds($userId, $groups, $companyId),
            'schedule'          => $this->getScheduleIds($userId, $groups, $companyId),
            'schedule-resource' => $this->getScheduleResourceIds($userId, $groups, $companyId),
            'quotation'         => $this->getQuotationIds($userId, $groups, $companyId),
            default             => [],
        };
    }

    private function getProjectIds(string $userId, array $groups, int $companyId): array
    {
        // Progetti dove l'utente è assegnato come manager, supervisor, tecnico, venditore o pmo
        $directIds = $this->db->queryFirstColumn(
            "SELECT DISTINCT id FROM project
             WHERE company_id = %i
               AND (manager=%s OR supervisor=%s OR tecnico=%s OR venditore=%s OR pmo=%s)",
            $companyId, $userId, $userId, $userId, $userId, $userId
        );

        // Progetti dei task/issue assegnati direttamente all'utente. Serve per
        // gli utenti "User" (o comunque senza alcun ruolo diretto sul
        // progetto): lavorano su task/issue ma altrimenti non vedrebbero MAI
        // un progetto, né potrebbero selezionarlo compilando il timesheet.
        // Query dirette (non tramite getTaskIds/getIssueIds) per evitare la
        // ricorsione, dato che quei metodi chiamano a loro volta getProjectIds().
        $viaTaskIds = $this->db->queryFirstColumn(
            'SELECT DISTINCT id_progetto FROM task WHERE company_id=%i AND assegnatario=%s AND id_progetto IS NOT NULL',
            $companyId, $userId
        );
        $viaIssueIds = $this->db->queryFirstColumn(
            'SELECT DISTINCT id_progetto FROM issue WHERE company_id=%i AND assegnatario=%s AND id_progetto IS NOT NULL',
            $companyId, $userId
        );

        return array_values(array_unique(array_merge($directIds, $viaTaskIds, $viaIssueIds)));
    }

    private function getTaskIds(string $userId, array $groups, int $companyId): array
    {
        // Task assegnati all'utente + task nei progetti di cui è responsabile
        $projectIds = $this->getProjectIds($userId, $groups, $companyId);

        $byAssignment = $this->db->queryFirstColumn(
            'SELECT id FROM task WHERE company_id=%i AND assegnatario=%s',
            $companyId, $userId
        );

        $byProject = empty($projectIds) ? [] : $this->db->queryFirstColumn(
            'SELECT id FROM task WHERE id_progetto IN %li',
            $projectIds
        );

        return array_unique(array_merge($byAssignment, $byProject));
    }

    private function getIssueIds(string $userId, array $groups, int $companyId): array
    {
        $projectIds = $this->getProjectIds($userId, $groups, $companyId);

        $byAssignment = $this->db->queryFirstColumn(
            'SELECT id FROM issue WHERE company_id=%i AND assegnatario=%s',
            $companyId, $userId
        );

        $byProject = empty($projectIds) ? [] : $this->db->queryFirstColumn(
            'SELECT id FROM issue WHERE id_progetto IN %li',
            $projectIds
        );

        return array_unique(array_merge($byAssignment, $byProject));
    }

    private function getClientIds(string $userId, array $groups, int $companyId): array
    {
        return $this->db->queryFirstColumn(
            'SELECT id FROM client WHERE company_id=%i',
            $companyId
        );
    }

    private function getInvoiceIds(string $userId, array $groups, int $companyId): array
    {
        return $this->db->queryFirstColumn(
            'SELECT id FROM invoice WHERE company_id=%i',
            $companyId
        );
    }

    private function getTimesheetIds(string $userId, array $groups, int $companyId): array
    {
        $isApprover = !empty(array_intersect(
            ['Admin', 'SuperAdmin', 'Accounting', 'Human Resource'],
            $groups
        ));

        // Gli approvatori vedono tutti i timesheet della company
        if ($isApprover) {
            return $this->db->queryFirstColumn(
                'SELECT id FROM timesheet WHERE company_id = %i', $companyId
            );
        }

        // Gli altri vedono solo i propri
        return $this->db->queryFirstColumn(
            'SELECT id FROM timesheet WHERE company_id = %i AND user_id = %s',
            $companyId, $userId
        );
    }

    private function getEmployeeIds(string $userId, array $groups, int $companyId): array
    {
        // HR vedono tutti i dipendenti della company
        if (in_array('Human Resource', $groups, true)) {
            return $this->db->queryFirstColumn(
                'SELECT id FROM employee WHERE company_id = %i', $companyId
            );
        }

        // Gli altri ruoli non hanno accesso ai dati dei dipendenti
        // (senza questo return la funzione ritornava null → TypeError/500).
        return [];
    }

    private function getScheduleIds(string $userId, array $groups, int $companyId): array
    {
        // Project Manager e Tech Leader vedono tutta la pianificazione della company
        $isBroadPlanner = !empty(array_intersect(['Project Manager', 'Tech Leader'], $groups));
        if ($isBroadPlanner) {
            return $this->db->queryFirstColumn(
                'SELECT id FROM schedule WHERE company_id = %i', $companyId
            );
        }

        // Il Project Supervisor vede solo la pianificazione delle persone a lui
        // collegate (user.scheduler = questo supervisor), non tutta la company
        if (in_array('Project Supervisor', $groups, true)) {
            return $this->db->queryFirstColumn(
                'SELECT s.id
                 FROM schedule s
                 JOIN user u ON u.name = s.resource
                 WHERE s.company_id = %i AND u.scheduler = %s',
                $companyId, $userId
            );
        }

        // Gli altri vedono solo le proprie righe come risorsa pianificata
        $userName = $this->db->queryFirstField('SELECT name FROM user WHERE usr_id = %s', $userId);

        return $this->db->queryFirstColumn(
            'SELECT id FROM schedule WHERE company_id = %i AND resource = %s',
            $companyId, $userName ?? $userId
        );
    }

    private function getScheduleResourceIds(string $userId, array $groups, int $companyId): array
    {
        // Il Project Supervisor può pianificare solo le persone a lui collegate
        if (in_array('Project Supervisor', $groups, true) && empty(array_intersect(['Project Manager', 'Tech Leader'], $groups))) {
            return $this->db->queryFirstColumn(
                'SELECT id FROM user WHERE company_id = %i AND valid = 1 AND scheduler = %s',
                $companyId, $userId
            );
        }

        // Le altre risorse assegnabili alla pianificazione sono tutti gli utenti validi della company
        return $this->db->queryFirstColumn(
            'SELECT id FROM user WHERE company_id = %i AND valid = 1', $companyId
        );
    }

    private function getQuotationIds(string $userId, array $groups, int $companyId): array
    {
        $isSalesManager = !empty(array_intersect(['Seller Supervisor'], $groups));

        // Il responsabile commerciale vede tutti i preventivi della company
        if ($isSalesManager) {
            return $this->db->queryFirstColumn(
                'SELECT id FROM quotation WHERE company_id = %i', $companyId
            );
        }

        // I venditori vedono solo i preventivi a loro assegnati
        return $this->db->queryFirstColumn(
            'SELECT id FROM quotation WHERE company_id = %i AND assegnatario = %s',
            $companyId, $userId
        );
    }

    private function getCompanyIds(array $groups, int $companyId): array
    {
        // SuperAdmin gestisce tutte le company del sistema
        if (in_array('SuperAdmin', $groups, true)) {
            return $this->db->queryFirstColumn('SELECT id FROM company');
        }

        // Tutti gli altri vedono solo la propria company
        return [$companyId];
    }
}