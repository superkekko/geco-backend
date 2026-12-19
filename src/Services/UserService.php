<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Support\Pagination;
use MeekroDB;
use Psr\Log\LoggerInterface;

class UserService
{
    public function __construct(
        private readonly MeekroDB        $db,
        private readonly LoggerInterface $logger,
        private readonly MailService     $mailService,
    ) {}

    // ---------------------------------------------------------------
    // Lista utenti visibili all'utente corrente
    // ---------------------------------------------------------------
    public function listForUser(array $user, array $filters = []): array
    {
        $ids = $this->getAccessibleUserIds($user);

        if (empty($ids)) {
            return Pagination::empty($filters);
        }

        $where  = 'WHERE id IN %li';
        $params = [$ids];

        if (!empty($filters['q'])) {
            $where   .= ' AND (name LIKE %ss OR email LIKE %ss OR usr_id LIKE %ss)';
            $params[] = $filters['q'];
            $params[] = $filters['q'];
            $params[] = $filters['q'];
        }

        [$page, $perPage, $offset] = Pagination::parse($filters);
        $limitSql    = Pagination::limitClause($perPage);
        $limitParams = Pagination::limitParams($offset, $perPage);

        $total = (int) $this->db->queryFirstField("SELECT COUNT(*) FROM user $where", ...$params);

        $rows = $this->db->query(
            "SELECT id, usr_id, name, email, gruppo, valid,
                    notification_mail, lang, company_id, 
                    costo, sede, site_id, ore_lav, ferie_annuali, permessi_annuali, dashboard_default, tms_upd
             FROM user $where
             ORDER BY name ASC
             $limitSql",
            ...[...$params, ...$limitParams]
        );

        return ['data' => $rows, 'meta' => Pagination::meta($page, $perPage, $total)];
    }

    // ---------------------------------------------------------------
    // Profilo utente singolo
    // ---------------------------------------------------------------
    public function findById(int $id, int $companyId): ?array
    {
        $user = $this->db->queryFirstRow(
            "SELECT id, usr_id, name, email, gruppo, valid,
                    notification_mail, lang, company_id, 
                    costo, sede, site_id, ore_lav, ferie_annuali, permessi_annuali, dashboard_default
             FROM user WHERE id = %i AND company_id = %i",
            $id, $companyId
        );

        return $user ?: null;
    }

    // ---------------------------------------------------------------
    // Utente corrente (da JWT) — include immagine profilo
    // ---------------------------------------------------------------
    public function me(string $usrId): ?array
    {
        $profile = $this->db->queryFirstRow(
            "SELECT id, usr_id, name, email, gruppo, valid,
                    notification_mail, lang, company_id, 
                    costo, sede, ore_lav, ferie_annuali, permessi_annuali, dashboard_default,
                    image_name
             FROM user WHERE usr_id = %s",
            $usrId
        );

        if (!$profile) {
            return null;
        }

        // Un utente ha un employee_id collegato solo se esiste una riga in
        // `employee` con lo stesso usr_id — determina se mostrare la sezione
        // Studi/Certificazioni/Competenze nella pagina "Il mio profilo".
        $profile['employee_id'] = $this->resolveEmployeeId($usrId, (int) $profile['company_id']);

        return $profile;
    }

    /** Lingua predefinita di un nuovo utente: quella (it/en) del profilo della sua company. */
    private function defaultLang(int $companyId): string
    {
        $l = $this->db->queryFirstField('SELECT lingua FROM company WHERE id = %i', $companyId);
        return in_array($l, ['it', 'en'], true) ? $l : 'it';
    }

    // ---------------------------------------------------------------
    // Crea un nuovo utente
    // Genera il token di reset se non viene passata una password
    // ---------------------------------------------------------------
    public function create(array $data, array $currentUser): array
    {
        // Verifica unicità username e nome
        $dupUser = $this->db->queryFirstField(
            'SELECT COUNT(1) FROM user WHERE usr_id = %s', $data['usr_id']
        );
        $dupName = $this->db->queryFirstField(
            'SELECT COUNT(1) FROM user WHERE name = %s', $data['name']
        );

        if ($dupUser > 0) {
            return ['success' => false, 'message' => "Username '{$data['usr_id']}' già in uso", 'data' => null];
        }
        if ($dupName > 0) {
            return ['success' => false, 'message' => "Nome '{$data['name']}' già in uso", 'data' => null];
        }

        // Verifica disponibilità seat
        if (!$this->hasSeatAvailable($currentUser)) {
            return ['success' => false, 'message' => 'Numero massimo di utenti raggiunto per questa company', 'data' => null];
        }

        $groupError = $this->checkAssignableGroups($data['gruppo'] ?? [], $currentUser);
        if ($groupError !== null) {
            return ['success' => false, 'message' => $groupError, 'data' => null];
        }

        $gruppoStr = $this->normalizeGroups($data['gruppo'] ?? []);

        $site = null;
        if (!empty($data['site_id'])) {
            $site = $this->resolveSite((int) $data['site_id'], (int) $currentUser['company_id']);
            if (!$site) {
                return ['success' => false, 'message' => 'Sede non valida', 'data' => null];
            }
        }

        $this->db->insert('user', [
            'usr_id'                  => $data['usr_id'],
            'name'                    => trim($data['name']),
            'email'                   => $data['email'],
            'passwd_hash'             => null,   // impostato sotto
            'gruppo'                  => $gruppoStr,
            'company_id'              => $currentUser['company_id'],
            'valid'                   => (int)($data['valid'] ?? 1),
            'notification_mail'       => (int)($data['notification_mail'] ?? 0),
            'lang'                    => $data['lang'] ?? $this->defaultLang((int) $currentUser['company_id']),
            'costo'                   => $this->nullableFloat($data['costo'] ?? null),
            'ore_lav'                 => $this->nullableFloat($data['ore_lav'] ?? null),
            'ferie_annuali'           => $this->nullableFloat($data['ferie_annuali'] ?? null),
            'permessi_annuali'        => $this->nullableFloat($data['permessi_annuali'] ?? null),
            'sede'                    => $site ? $site['nome'] . ' (' . $site['paese'] . ')' : ($data['sede'] ?? null),
            'site_id'                 => $site ? (int) $site['id'] : null,
            'read_notification_time'  => date('Y-m-d H:i:s'),
            'push_notification_time'  => date('Y-m-d H:i:s'),
        ]);

        $newId = $this->db->insertId();

        if (!empty($data['password'])) {
            // Password fornita — hashia subito
            $this->db->update('user', [
                'passwd_hash' => password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 12]),
            ], 'id=%i', $newId);
        } else {
            // Nessuna password — genera token per il primo accesso e invia l'email
            $resetToken = bin2hex(random_bytes(32));
            $this->db->update('user', [
                'reset_password'     => 2,
                'token_reset'        => $resetToken,
                'reset_link_sent'    => 0,
                'token_reset_expire' => date('Y-m-d H:i:s', strtotime('+24 hours')),
            ], 'id=%i', $newId);

            // Invio best-effort: se fallisce, reset_link_sent resta 0 e può essere
            // ripreso dal job bin/send-pending-mail.php senza rigenerare il token.
            $sent = $this->mailService->sendSignup($data['email'], trim($data['name']), $data['usr_id'], $resetToken);
            if ($sent) {
                $this->db->update('user', ['reset_link_sent' => 1], 'id=%i', $newId);
            }
        }

        // Aggiorna accessi in base al ruolo
        $this->syncRoleAccess((int)$newId, [], $data['gruppo'] ?? []);

        $this->logger->info('Utente creato', ['usr_id' => $data['usr_id'], 'by' => $currentUser['usr_id']]);

        $newUser = $this->findById((int)$newId, $currentUser['company_id']);
        return ['success' => true, 'message' => 'Utente creato', 'data' => $newUser];
    }

    // ---------------------------------------------------------------
    // Aggiorna un utente esistente
    // ---------------------------------------------------------------
    public function update(int $id, array $data, array $currentUser): array
    {
        // Perimetro: solo utenti della stessa company dell'utente corrente
        // (company 0 = SuperAdmin). Senza questo filtro un Admin potrebbe
        // modificare utenti di altre company conoscendone l'id numerico.
        $existing = $this->db->queryFirstRow(
            'SELECT * FROM user WHERE id = %i AND company_id = %i', $id, $currentUser['company_id']
        );
        if (!$existing || !$this->canManageTarget($existing, $currentUser)) {
            return ['success' => false, 'message' => 'Utente non trovato', 'data' => null];
        }

        $oldGroups = !empty($existing['gruppo']) ? explode(',', $existing['gruppo']) : [];
        $oldValid  = (int) $existing['valid'];
        $newValid  = array_key_exists('valid', $data) ? (int)$data['valid'] : $oldValid;

        $fields = [];

        foreach (['email', 'lang', 'sede', 'notification_mail'] as $f) {
            if (array_key_exists($f, $data)) {
                $fields[$f] = $data[$f];
            }
        }
        if (array_key_exists('site_id', $data)) {
            if ($data['site_id'] === null || $data['site_id'] === '' || $data['site_id'] === 0) {
                $fields['site_id'] = null; // scollegata: resta il testo "sede" (paese)
            } else {
                $site = $this->resolveSite((int) $data['site_id'], (int) $existing['company_id']);
                if (!$site) {
                    return ['success' => false, 'message' => 'Sede non valida', 'data' => null];
                }
                $fields['site_id'] = (int) $site['id'];
                $fields['sede']    = $site['nome'] . ' (' . $site['paese'] . ')';
            }
        }
        foreach (['costo', 'ore_lav', 'ferie_annuali', 'permessi_annuali'] as $f) {
            if (array_key_exists($f, $data)) {
                $fields[$f] = $this->nullableFloat($data[$f]);
            }
        }
        if (array_key_exists('valid', $data)) {
            $fields['valid'] = $newValid;
        }

        $newGroups = $oldGroups;
        if (!empty($data['gruppo'])) {
            $groupError = $this->checkAssignableGroups($data['gruppo'], $currentUser);
            if ($groupError !== null) {
                return ['success' => false, 'message' => $groupError, 'data' => null];
            }
            $newGroups     = (array)$data['gruppo'];
            $fields['gruppo'] = $this->normalizeGroups($newGroups);
        }

        if (!empty($data['password'])) {
            $fields['passwd_hash'] = password_hash($data['password'], PASSWORD_BCRYPT, ['cost' => 12]);
        }

        if (!empty($fields)) {
            $this->db->update('user', $fields, 'id=%i', $id);
        }

        // Password cambiata o account disattivato: le sessioni (refresh token)
        // già emesse non devono sopravvivere.
        if (!empty($data['password']) || $newValid === 0) {
            $this->db->query('UPDATE user_session SET token_expire = NOW() WHERE usr_id = %s', $existing['usr_id']);
        }

        // Aggiorna accessi in base ai cambiamenti di gruppo/validità
        if ($oldValid === 0 && $newValid === 1) {
            $this->syncRoleAccess($id, [], $newGroups);
        } elseif ($oldValid === 1 && $newValid === 0) {
            $this->syncRoleAccess($id, $oldGroups, []);
        } else {
            $this->syncRoleAccess($id, $oldGroups, $newGroups);
        }

        $this->logger->info('Utente aggiornato', ['id' => $id, 'by' => $currentUser['usr_id']]);

        return ['success' => true, 'message' => 'Utente aggiornato', 'data' => $this->findById($id, $currentUser['company_id'])];
    }

    // ---------------------------------------------------------------
    // Aggiorna il profilo dell'utente corrente (me)
    // ---------------------------------------------------------------
    public function updateMe(string $usrId, array $data): array
    {
        $user = $this->db->queryFirstRow('SELECT id FROM user WHERE usr_id = %s', $usrId);
        if (!$user) {
            return ['success' => false, 'message' => 'Utente non trovato', 'data' => null];
        }

        $fields = [];
        foreach (['email', 'lang', 'notification_mail', 'dashboard_default'] as $f) {
            if (array_key_exists($f, $data)) {
                $fields[$f] = $data[$f];
            }
        }

        // Cambio password — richiede la vecchia
        if (!empty($data['new_password'])) {
            $full = $this->db->queryFirstRow('SELECT passwd_hash FROM user WHERE id = %i', $user['id']);
            if (empty($data['current_password']) || !password_verify($data['current_password'], $full['passwd_hash'] ?? '')) {
                return ['success' => false, 'message' => 'Password attuale non corretta', 'data' => null];
            }
            $fields['passwd_hash'] = password_hash($data['new_password'], PASSWORD_BCRYPT, ['cost' => 12]);
        }

        if (!empty($fields)) {
            $this->db->update('user', $fields, 'id=%i', $user['id']);
        }

        return ['success' => true, 'message' => 'Profilo aggiornato', 'data' => $this->me($usrId)];
    }

    // ---------------------------------------------------------------
    // Studi / Certificazioni / Competenze (tabella user_skill).
    // Sempre e solo sul PROPRIO employee_id: la scrittura è self-service,
    // mai fatta da HR su un dipendente altrui (che invece li vede in sola
    // lettura, vedi EmployeeService::findById).
    // ---------------------------------------------------------------

    private const SKILL_TYPES = ['studi', 'cert', 'skill'];

    /**
     * employee_id collegato a un utente (stesso company_id, stesso usr_id),
     * oppure null se l'utente non ha un dipendente collegato — in quel caso
     * la sezione Studi/Certificazioni/Competenze va nascosta in UI.
     */
    private function resolveEmployeeId(string $usrId, int $companyId): ?int
    {
        $id = $this->db->queryFirstField(
            'SELECT id FROM employee WHERE usr_id = %s AND company_id = %i', $usrId, $companyId
        );
        return $id !== null ? (int) $id : null;
    }

    private function requireOwnEmployeeId(string $usrId): array
    {
        $user = $this->db->queryFirstRow('SELECT company_id FROM user WHERE usr_id = %s', $usrId);
        if (!$user) {
            return [null, 'Utente non trovato'];
        }
        $employeeId = $this->resolveEmployeeId($usrId, (int) $user['company_id']);
        if ($employeeId === null) {
            return [null, 'Nessuna scheda dipendente collegata al tuo utente'];
        }
        return [$employeeId, null];
    }

    public function mySkills(string $usrId): array
    {
        [$employeeId, $error] = $this->requireOwnEmployeeId($usrId);
        if ($employeeId === null) {
            return ['employee_id' => null, 'studi' => [], 'cert' => [], 'skill' => []];
        }

        return [
            'employee_id' => $employeeId,
            'studi' => $this->db->query(
                "SELECT * FROM user_skill WHERE user_id = %i AND tipologia = 'studi' ORDER BY data_inizio DESC", $employeeId
            ),
            'cert' => $this->db->query(
                "SELECT * FROM user_skill WHERE user_id = %i AND tipologia = 'cert' ORDER BY data_inizio DESC, data_scadenza", $employeeId
            ),
            'skill' => $this->db->query(
                "SELECT * FROM user_skill WHERE user_id = %i AND tipologia = 'skill'", $employeeId
            ),
        ];
    }

    private function resolveSite(int $siteId, int $companyId): ?array
    {
        return $this->db->queryFirstRow('SELECT id, nome, paese FROM company_site WHERE id = %i AND company_id = %i', $siteId, $companyId) ?: null;
    }

    public function createSkill(string $usrId, string $tipologia, array $data): array
    {
        if (!in_array($tipologia, self::SKILL_TYPES, true)) {
            return ['success' => false, 'message' => 'Tipologia non valida'];
        }
        [$employeeId, $error] = $this->requireOwnEmployeeId($usrId);
        if ($employeeId === null) {
            return ['success' => false, 'message' => $error];
        }

        $fields = $this->skillFields($tipologia, $data);
        $fields['user_id']     = $employeeId;
        $fields['tipologia']   = $tipologia;
        $fields['utente_ins']  = $usrId;
        $fields['utente_upd']  = $usrId;

        $this->db->insert('user_skill', $fields);
        return ['success' => true, 'data' => $this->mySkills($usrId)];
    }

    public function updateSkill(string $usrId, int $id, string $tipologia, array $data): array
    {
        if (!in_array($tipologia, self::SKILL_TYPES, true)) {
            return ['success' => false, 'message' => 'Tipologia non valida'];
        }
        [$employeeId, $error] = $this->requireOwnEmployeeId($usrId);
        if ($employeeId === null) {
            return ['success' => false, 'message' => $error];
        }

        // Verifica di ownership: la riga deve appartenere al chiamante.
        $owner = $this->db->queryFirstField('SELECT user_id FROM user_skill WHERE id = %i', $id);
        if ($owner === null || (int) $owner !== $employeeId) {
            return ['success' => false, 'message' => 'Voce non trovata'];
        }

        $fields = $this->skillFields($tipologia, $data);
        $fields['utente_upd'] = $usrId;

        $this->db->update('user_skill', $fields, 'id=%i', $id);
        return ['success' => true, 'data' => $this->mySkills($usrId)];
    }

    public function deleteSkill(string $usrId, int $id): array
    {
        [$employeeId, $error] = $this->requireOwnEmployeeId($usrId);
        if ($employeeId === null) {
            return ['success' => false, 'message' => $error];
        }

        $owner = $this->db->queryFirstField('SELECT user_id FROM user_skill WHERE id = %i', $id);
        if ($owner === null || (int) $owner !== $employeeId) {
            return ['success' => false, 'message' => 'Voce non trovata'];
        }

        $this->db->delete('user_skill', 'id=%i', $id);
        return ['success' => true, 'data' => $this->mySkills($usrId)];
    }

    /** Estrae solo i campi rilevanti per la tipologia. */
    private function skillFields(string $tipologia, array $data): array
    {
        return match ($tipologia) {
            'studi' => [
                'nome'         => $data['nome'] ?? '',
                'descrizione'  => $data['descrizione'] ?? null,
                'data_inizio'  => $data['data_inizio'] ?? null,
            ],
            'cert' => [
                'nome'           => $data['nome'] ?? '',
                'data_inizio'    => $data['data_inizio'] ?? null,
                'data_scadenza'  => $data['data_scadenza'] ?? null,
            ],
            'skill' => [
                'nome'          => $data['nome'] ?? '',
                'livello'       => $data['livello'] ?? null,
                'data_inizio'   => null,
                'data_scadenza' => null,
            ],
        };
    }

    // ---------------------------------------------------------------
    // Avatar — crop quadrato con l'estensione GD nativa di PHP (nessuna
    // dipendenza aggiuntiva): l'estensione `gd` deve essere abilitata sul
    // php-fpm/Apache del server.
    // ---------------------------------------------------------------

    private const AVATAR_MAX_BYTES = 5 * 1024 * 1024; // dimensione massima del file caricato (5 MB)
    private const AVATAR_MAX_SIDE  = 512;              // lato massimo (px) dell'immagine salvata

    public function updateAvatar(string $usrId, \Psr\Http\Message\UploadedFileInterface $file): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'Caricamento non riuscito'];
        }
        if (($file->getSize() ?? 0) > self::AVATAR_MAX_BYTES) {
            return ['success' => false, 'message' => 'Immagine troppo grande (max 5MB)'];
        }
        if (!extension_loaded('gd')) {
            $this->logger->error('updateAvatar: estensione gd non disponibile');
            return ['success' => false, 'message' => 'Elaborazione immagini non disponibile sul server'];
        }

        $stream = $file->getStream();
        $stream->rewind();
        $raw = $stream->getContents();
        $src = @imagecreatefromstring($raw);
        if ($src === false) {
            return ['success' => false, 'message' => 'Formato immagine non valido (usa PNG, JPEG o GIF)'];
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h, self::AVATAR_MAX_SIDE);

        $cropX = (int) (($w - min($w, $h)) / 2);
        $cropY = (int) (($h - min($w, $h)) / 2);

        $dst = imagecreatetruecolor($side, $side);
        imagesavealpha($dst, true);
        imagealphablending($dst, false);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));

        imagecopyresampled($dst, $src, 0, 0, $cropX, $cropY, $side, $side, min($w, $h), min($w, $h));

        ob_start();
        imagepng($dst);
        $pngData = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        $dataUri = 'data:image/png;base64,' . base64_encode($pngData);

        $this->db->update('user', ['image_name' => $dataUri], 'usr_id=%s', $usrId);

        return ['success' => true, 'data' => $this->me($usrId)];
    }

    // ---------------------------------------------------------------
    // Elimina un utente
    // ---------------------------------------------------------------
    public function delete(int $id, array $currentUser): array
    {
        $existing = $this->db->queryFirstRow(
            'SELECT * FROM user WHERE id = %i AND company_id = %i', $id, $currentUser['company_id']
        );
        if (!$existing || !$this->canManageTarget($existing, $currentUser)) {
            return ['success' => false, 'message' => 'Utente non trovato'];
        }

        // Non si può eliminare se stessi
        if ($existing['usr_id'] === $currentUser['usr_id']) {
            return ['success' => false, 'message' => 'Non puoi eliminare il tuo account'];
        }

        $oldGroups = !empty($existing['gruppo']) ? explode(',', $existing['gruppo']) : [];

        $this->db->delete('user_session', 'usr_id=%s', $existing['usr_id']);
        $this->db->delete('user', 'id=%i', $id);

        // Rimuove gli accessi
        $this->syncRoleAccess($id, $oldGroups, []);

        $this->logger->info('Utente eliminato', ['id' => $id, 'by' => $currentUser['usr_id']]);

        return ['success' => true, 'message' => 'Utente eliminato'];
    }

    // ---------------------------------------------------------------
    // Controlla se ci sono seat disponibili
    // ---------------------------------------------------------------
    public function hasSeatAvailable(array $user): bool
    {
        // SuperAdmin e company 0 non hanno limiti; in standalone non ci sono posti da vendere
        if ($user['company_id'] === 0 || \Geco\Support\Standalone::enabled()) {
            return true;
        }

        $seats = (int) $this->db->queryFirstField(
            'SELECT seats FROM company WHERE id = %i', $user['company_id']
        );
        $used = (int) $this->db->queryFirstField(
            "SELECT COUNT(id) FROM user WHERE company_id = %i AND valid = 1 AND gruppo NOT LIKE '%Admin%'",
            $user['company_id']
        );

        return $used < $seats;
    }

    // ---------------------------------------------------------------
    // Validazione
    // ---------------------------------------------------------------
    public function validate(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate) {
            if (empty($data['usr_id'])) {
                $errors[] = 'Lo username è obbligatorio';
            } elseif (!preg_match('/^[a-zA-Z0-9._\-]+$/', $data['usr_id'])) {
                $errors[] = 'Lo username può contenere solo lettere, numeri, punti, trattini e underscore';
            }
            if (empty($data['name'])) {
                $errors[] = 'Il nome è obbligatorio';
            }
            if (empty($data['email'])) {
                $errors[] = 'La mail è obbligatoria';
            }
        }

        if (!empty($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email non valida';
        }

        if (!empty($data['password'])) {
            if (strlen($data['password']) < 8) {
                $errors[] = 'La password deve avere almeno 8 caratteri';
            }
        }

        return $errors;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    private function getAccessibleUserIds(array $user): array
    {
        $groups = array_map('trim', explode(',', $user['group'] ?? ''));

        // SuperAdmin vede solo altri SuperAdmin — mai gli utenti delle
        // company (che sono dati interni alla company, mai visibili a
        // SuperAdmin). Prima qui c'era un "vede tutti" senza filtro: un
        // bug reale, non solo un'imprecisione.
        if (in_array('SuperAdmin', $groups, true)) {
            return $this->db->queryFirstColumn("SELECT id FROM user WHERE gruppo LIKE '%SuperAdmin%'");
        }

        // Admin vede gli utenti della propria company
        if (in_array('Admin', $groups, true)) {
            return $this->db->queryFirstColumn(
                'SELECT id FROM user WHERE company_id = %i', $user['company_id']
            );
        }

        // HR e Accounting vedono gli utenti della company ma non gli admin
        // (a HR/Accounting serve l'elenco completo per assegnazioni HR e per
        // generare timesheet "conto terzi" — vedi TIMESHEET_GENERATE_FOR_OTHERS
        // lato FE — non per amministrare gli account)
        if (array_intersect(['Human Resource', 'Accounting'], $groups)) {
            return $this->db->queryFirstColumn(
                "SELECT id FROM user WHERE company_id = %i AND gruppo NOT LIKE '%Admin%'",
                $user['company_id']
            );
        }

        // Tutti gli altri vedono solo se stessi
        return $this->db->queryFirstColumn(
            'SELECT id FROM user WHERE usr_id = %s', $user['usr_id']
        );
    }

    /**
     * Aggiorna gli accessi collegati ai ruoli quando un utente cambia gruppo o validità.
     * In GECO gli accessi sono calcolati dinamicamente da AccessService,
     * ma alcune tabelle (come prj_assignee) devono essere mantenute.
     */
    private function syncRoleAccess(int $userId, array $oldGroups, array $newGroups): void
    {
        $added   = array_diff($newGroups, $oldGroups);
        $removed = array_diff($oldGroups, $newGroups);

        $usrId = $this->db->queryFirstField('SELECT usr_id FROM user WHERE id = %i', $userId);
        if (!$usrId) {
            return;
        }

        // Rimuove l'utente dai progetti dove era assegnato per i ruoli rimossi
        foreach ($removed as $group) {
            if (in_array($group, ['Project Manager', 'Tech Leader'], true)) {
                $this->db->query(
                    "UPDATE project SET manager = NULL WHERE manager = %s AND company_id = (SELECT company_id FROM user WHERE id = %i)",
                    $usrId, $userId
                );
            }
        }
        // Nessuna assegnazione automatica per i nuovi ruoli — viene fatto manualmente
    }

    /** Ruoli assegnabili (stessi nomi di AccessService::$rolePermissions). */
    public const VALID_GROUPS = [
        'SuperAdmin', 'Admin', 'Project Manager', 'Tech Leader', 'Project Supervisor',
        'Seller', 'Seller Supervisor', 'Accounting', 'Human Resource', 'User',
    ];

    private function isSuperAdminUser(array $user): bool
    {
        $groups = array_map('trim', explode(',', (string) ($user['group'] ?? $user['gruppo'] ?? '')));
        return in_array('SuperAdmin', $groups, true);
    }

    /** Solo un SuperAdmin può gestire altri SuperAdmin. */
    private function canManageTarget(array $target, array $currentUser): bool
    {
        return $this->isSuperAdminUser($currentUser) || !$this->isSuperAdminUser($target);
    }

    /**
     * Valida i ruoli richiesti: devono essere noti e solo un SuperAdmin può
     * assegnare 'SuperAdmin' (evita l'escalation di privilegi da Admin).
     * Ritorna il messaggio d'errore oppure null se tutto ok.
     */
    private function checkAssignableGroups(mixed $groups, array $currentUser): ?string
    {
        $list = is_string($groups) ? explode(',', $groups) : (array) $groups;
        foreach (array_filter(array_map('trim', array_map('strval', $list))) as $g) {
            if (!in_array($g, self::VALID_GROUPS, true)) {
                return "Ruolo non valido: '{$g}'";
            }
            if ($g === 'SuperAdmin' && !$this->isSuperAdminUser($currentUser)) {
                return 'Non puoi assegnare il ruolo SuperAdmin';
            }
        }
        return null;
    }

    private function normalizeGroups(mixed $groups): string
    {
        if (is_string($groups)) {
            return $groups;
        }
        if (is_array($groups)) {
            return implode(',', array_filter(array_map('trim', $groups)));
        }
        return '';
    }

    private function nullableFloat(mixed $v): ?float
    {
        return ($v === null || $v === '') ? null : (float) str_replace(',', '.', (string)$v);
    }
}