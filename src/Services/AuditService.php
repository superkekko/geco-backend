<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Registro delle azioni sensibili (tabella `audit_log`): chi ha fatto cosa, quando
 * e da quale IP. Registra autenticazione (login riusciti/falliti, reset password),
 * gestione utenti/ruoli, company, fatture, eliminazioni, upload, export/import e cron.
 *
 * Non salva MAI valori sensibili (password, token): per le modifiche tiene solo i
 * NOMI dei campi inviati, più il valore di pochi campi non sensibili (ruolo, stato).
 * Best-effort: un errore di scrittura non deve mai far fallire la richiesta.
 */
class AuditService
{
    /** Valori che è utile conservare (non sensibili). */
    private const SAFE_VALUE_FIELDS = ['gruppo', 'group', 'valid', 'stato', 'seats'];
    /** Campi mai registrati nemmeno come nome. */
    private const HIDDEN_FIELDS = ['password', 'password_confirm', 'passwd', 'passwd_hash', 'token', 'refresh_token'];

    public function __construct(
        private readonly MeekroDB $db,
        private readonly LoggerInterface $logger,
        private readonly int $retentionDays = 365,
    ) {}

    /** IP del client: REMOTE_ADDR, o CLIENT_IP_HEADER se configurato (solo dietro proxy fidato). */
    public static function clientIp(ServerRequestInterface $request): ?string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $header = trim((string) ($_ENV['CLIENT_IP_HEADER'] ?? ''));
        if ($header !== '') {
            $candidate = trim(explode(',', $request->getHeaderLine($header))[0]);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $ip = $candidate;
            }
        }
        return $ip;
    }

    /** @return array{usr_id: string, company_id: int}|null  l'utente se esiste, altrimenti null */
    public function knownUser(string $usrId): ?array
    {
        try {
            $row = $this->db->queryFirstRow('SELECT usr_id, company_id FROM user WHERE usr_id = %s', $usrId);
            return $row ? ['usr_id' => (string) $row['usr_id'], 'company_id' => (int) $row['company_id']] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function log(string $action, ?string $usrId, ?int $companyId, ?string $ip, string $target = '', string $detail = '', ?int $status = null): void
    {
        try {
            $this->db->insert('audit_log', [
                'usr_id'     => $usrId !== null ? mb_substr($usrId, 0, 250) : null,
                'company_id' => $companyId,
                'action'     => mb_substr($action, 0, 60),
                'target'     => mb_substr($target, 0, 120),
                'detail'     => mb_substr($detail, 0, 1000),
                'status'     => $status,
                'ip'         => $ip !== null ? mb_substr($ip, 0, 45) : null,
            ]);
            if (random_int(1, 200) === 1) {
                $this->db->query('DELETE FROM audit_log WHERE tms < DATE_SUB(NOW(), INTERVAL %i DAY)', max(30, $this->retentionDays));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('audit: impossibile registrare l\'azione', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    /** Dettaglio di una modifica: nomi dei campi inviati e valore dei soli campi non sensibili. */
    public function describeBody(mixed $body): string
    {
        if (!is_array($body)) {
            return '';
        }
        $parts = [];
        foreach ($body as $k => $v) {
            $k = (string) $k;
            if (in_array(strtolower($k), self::HIDDEN_FIELDS, true)) {
                continue;
            }
            $k = preg_replace('/[^A-Za-z0-9_\-]/', '', $k) ?? '';
            if ($k === '') {
                continue;
            }
            if (in_array($k, self::SAFE_VALUE_FIELDS, true) && (is_scalar($v) || $v === null)) {
                $parts[] = $k . '=' . mb_substr(preg_replace('/[^\p{L}\p{N}_,\-. ]/u', '', (string) $v) ?? '', 0, 60);
            } else {
                $parts[] = $k;
            }
        }
        return implode(', ', array_slice($parts, 0, 40));
    }

    /**
     * Elenco per la consultazione. SuperAdmin: tutte le company (filtro opzionale);
     * Admin: solo la propria.
     * @return array{items: array, total: int}
     */
    public function list(array $user, bool $isSuperAdmin, array $filters): array
    {
        $where = ['1=1'];
        $args  = [];
        if ($isSuperAdmin) {
            if (isset($filters['company_id']) && $filters['company_id'] !== '') {
                $where[] = 'company_id = %i'; $args[] = (int) $filters['company_id'];
            }
        } else {
            $where[] = 'company_id = %i'; $args[] = (int) $user['company_id'];
        }
        if (!empty($filters['usr_id']))  { $where[] = 'usr_id = %s';          $args[] = (string) $filters['usr_id']; }
        if (!empty($filters['action']))  { $where[] = 'action LIKE %ss';      $args[] = (string) $filters['action']; }
        if (!empty($filters['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['from'])) {
            $where[] = 'tms >= %s'; $args[] = $filters['from'] . ' 00:00:00';
        }
        if (!empty($filters['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['to'])) {
            $where[] = 'tms <= %s'; $args[] = $filters['to'] . ' 23:59:59';
        }
        $limit  = min(200, max(1, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $sql    = implode(' AND ', $where);

        $total = (int) $this->db->queryFirstField("SELECT COUNT(*) FROM audit_log WHERE {$sql}", ...$args);
        $items = $this->db->query(
            "SELECT id, tms, company_id, usr_id, action, target, detail, status, ip FROM audit_log WHERE {$sql} ORDER BY id DESC LIMIT %i OFFSET %i",
            ...[...$args, $limit, $offset]
        );
        foreach ($items as &$r) {
            $r['id']         = (int) $r['id'];
            $r['company_id'] = $r['company_id'] !== null ? (int) $r['company_id'] : null;
            $r['status']     = $r['status'] !== null ? (int) $r['status'] : null;
        }
        unset($r);
        return ['items' => $items, 'total' => $total];
    }
}
