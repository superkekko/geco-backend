<?php

declare(strict_types=1);

namespace Geco\Services;

use Firebase\JWT\JWT;
use MeekroDB;
use Psr\Log\LoggerInterface;

class AuthService
{
    /** Hash bcrypt (cost 12) di un valore casuale: serve solo per uniformare i tempi di login. */
    /** Richieste di reset password consentite per IP (nella finestra) e per email (in un'ora). */
    private const FORGOT_MAX_PER_IP         = 5;
    private const FORGOT_MAX_PER_EMAIL_HOUR = 3;

    private const DUMMY_HASH = '$2y$12$5QTDDOLGeWmRv28sqqxgsOntD/5SlJZUuIrdKcsQTG.81QIQeBEyu';

    public function __construct(
        private readonly MeekroDB        $db,
        private readonly LoggerInterface $logger,
        private readonly array           $settings,
        private readonly MailService     $mailService,
    ) {}

    // ---------------------------------------------------------------
    // Tenta il login
    // ---------------------------------------------------------------
    public function attempt(string $username, string $password, array $context = []): array
    {
        $ip     = (string) ($context['ip'] ?? 'unknown');
        $window = $this->settings['app']['rate_limit_window_minutes'];

        // Rate limit per IP: troppi login falliti dallo stesso indirizzo → 429
        if ($this->countAttempts('login', 'ip', $ip, $window) >= $this->settings['app']['rate_limit_login_per_ip']) {
            return ['status' => 'throttled', 'retry_minutes' => $window];
        }

        // is_locked / lock_minutes sono calcolati dal DB (stesso orologio di locked_until)
        $user = $this->db->queryFirstRow(
            'SELECT *,
                    (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked,
                    GREATEST(1, CEIL(TIMESTAMPDIFF(SECOND, NOW(), locked_until) / 60)) AS lock_minutes
             FROM user WHERE usr_id = %s AND valid = 1',
            $username
        );

        if (empty($user)) {
            // Verifica fittizia: tempo di risposta simile a quello di un utente
            // esistente, così non si distingue "utente inesistente" da "password errata".
            password_verify($password, self::DUMMY_HASH);
            $this->recordAttempt('login', $ip);
            $this->logger->info('Login fallito: utente non trovato');
            return ['status' => 'invalid'];
        }

        // Account bloccato temporaneamente: nemmeno con la password giusta si entra
        // (altrimenti il blocco non fermerebbe chi sta indovinando la password).
        if ((int) $user['is_locked'] === 1) {
            return ['status' => 'locked', 'retry_minutes' => (int) $user['lock_minutes']];
        }

        if (!password_verify($password, $user['passwd_hash'] ?? '')) {
            $this->recordAttempt('login', $ip);
            $this->handleFailedAttempt($user, $username);
            return ['status' => 'invalid'];
        }

        // Controlla stato company
        if ($this->getCompanyStatus($user) === 'inactive') {
            return ['status' => 'inactive'];
        }

        // Login riuscito
        $this->logLogin($user, $context);

        $tokens = $this->generateTokenPair($user);

        $this->db->update('user', [
            'failed_attempt'         => 0,
            'locked_until'           => null,
            'push_notification_time' => $this->db->sqleval('NOW()'),
        ], 'usr_id=%s', $user['usr_id']);

        // Salva refresh token
        $this->db->insert('user_session', [
            'usr_id'       => $user['usr_id'],
            'token'        => self::hashToken($tokens['refresh_token']),
            'token_expire' => date('Y-m-d H:i:s', strtotime(
                '+' . $this->settings['jwt']['refresh_expiry'] . ' days'
            )),
        ]);

        // Rehash se il cost factor è cambiato
        if (password_needs_rehash($user['passwd_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
            $this->db->update('user', [
                'passwd_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
            ], 'usr_id=%s', $user['usr_id']);
        }

        $this->logger->info('Login riuscito', ['usr_id' => $user['usr_id']]);

        return [
            'status'        => 'ok',
            'access_token'  => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'user'          => $this->userPayload($user),
        ];
    }

    // ---------------------------------------------------------------
    // Logout — invalida tutte le sessioni
    // ---------------------------------------------------------------
    public function invalidateSession(string $usrId): void
    {
        $this->db->query(
            'UPDATE user_session SET token_expire = NOW() WHERE usr_id = %s',
            $usrId
        );
    }

    // ---------------------------------------------------------------
    // Refresh token
    // ---------------------------------------------------------------
    public function refreshTokens(string $refreshToken): ?array
    {
        $session = $this->db->queryFirstRow(
            'SELECT * FROM user_session WHERE token = %s AND token_expire > NOW()',
            self::hashToken($refreshToken)
        );

        if (empty($session)) {
            return null;
        }

        $user = $this->db->queryFirstRow(
            'SELECT * FROM user WHERE usr_id = %s AND valid = 1',
            $session['usr_id']
        );

        if (empty($user)) {
            return null;
        }

        $tokens = $this->generateTokenPair($user);

        // Rotation: invalida il vecchio, salva il nuovo
        $this->db->query(
            'UPDATE user_session SET token_expire = NOW() WHERE token = %s',
            self::hashToken($refreshToken)
        );
        $this->db->insert('user_session', [
            'usr_id'       => $user['usr_id'],
            'token'        => self::hashToken($tokens['refresh_token']),
            'token_expire' => date('Y-m-d H:i:s', strtotime(
                '+' . $this->settings['jwt']['refresh_expiry'] . ' days'
            )),
        ]);

        return $tokens;
    }

    // ---------------------------------------------------------------
    // Reset password — richiesta
    // ---------------------------------------------------------------
    /**
     * Ritorna 'throttled' se l'IP ha fatto troppe richieste, altrimenti 'ok'
     * (anche quando l'email non esiste o è oltre il limite per email: la
     * risposta non deve rivelare nulla sull'esistenza dell'account).
     */
    public function requestPasswordReset(string $email, string $ip = 'unknown'): string
    {
        $window = $this->settings['app']['rate_limit_window_minutes'];
        if ($this->countAttempts('forgot', 'ip', $ip, $window) >= self::FORGOT_MAX_PER_IP) {
            return 'throttled';
        }

        $email = strtolower($email);
        $recentForEmail = $this->countAttempts('forgot', 'subject', $email, 60);
        $this->recordAttempt('forgot', $ip, $email);
        if ($recentForEmail >= self::FORGOT_MAX_PER_EMAIL_HOUR) {
            // Anti mail-bombing e anti chiusura continua delle sessioni altrui
            $this->logger->info('Reset password: limite per email raggiunto');
            return 'ok';
        }

        $user = $this->db->queryFirstRow(
            'SELECT usr_id, name FROM user WHERE email = %s AND valid = 1',
            $email
        );

        if (empty($user)) {
            return 'ok'; // Non rivela se l'email esiste
        }

        $token = bin2hex(random_bytes(32));

        $this->db->update('user', [
            'reset_password'     => 1,
            'reset_link_sent'    => 0,
            'token_reset'        => $token,
            'token_reset_expire' => date('Y-m-d H:i:s', strtotime('+24 hours')),
        ], 'usr_id=%s', $user['usr_id']);

        $this->invalidateSession($user['usr_id']);

        // Invio best-effort: se fallisce, reset_link_sent resta 0 e può essere
        // ripreso dal job bin/send-pending-mail.php senza rigenerare il token.
        $sent = $this->mailService->sendPasswordReset($email, $user['name'], $token);
        if ($sent) {
            $this->db->update('user', ['reset_link_sent' => 1], 'usr_id=%s', $user['usr_id']);
        }

        $this->logger->info('Reset password richiesto', ['usr_id' => $user['usr_id'], 'mail_sent' => $sent]);

        return 'ok';
    }

    // ---------------------------------------------------------------
    // Reset password — esecuzione
    // ---------------------------------------------------------------
    public function resetPassword(string $token, string $newPassword): bool
    {
        $usrId = $this->db->queryFirstField(
            "SELECT usr_id FROM user
             WHERE token_reset = %s
               AND reset_password IN (1, 2)
               AND token_reset_expire >= NOW()",
            $token
        );

        if (empty($usrId)) {
            return false;
        }

        $this->db->update('user', [
            'reset_password'     => 0,
            'token_reset'        => null,
            'token_reset_expire' => null,
            'failed_attempt'     => 0,
            'locked_until'       => null,
            'passwd_hash'        => password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]),
        ], 'usr_id=%s', $usrId);

        // Dopo un cambio password le sessioni già aperte vanno chiuse.
        $this->invalidateSession($usrId);

        return true;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    /** Tentativi (falliti) registrati in `login_attempt` negli ultimi $minutes minuti. */
    private function countAttempts(string $kind, string $column, string $value, int $minutes): int
    {
        if (!in_array($column, ['ip', 'subject'], true)) {
            return 0;
        }
        try {
            return (int) $this->db->queryFirstField(
                "SELECT COUNT(*) FROM login_attempt
                 WHERE kind = %s AND {$column} = %s AND tms_ins > DATE_SUB(NOW(), INTERVAL %i MINUTE)",
                $kind, $value, $minutes
            );
        } catch (\Throwable $e) {
            // Tabella assente (upgrade SQL non eseguito): meglio perdere il rate limit che il login
            $this->logger->warning('rate limit non disponibile', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    private function recordAttempt(string $kind, string $ip, ?string $subject = null): void
    {
        try {
            $this->db->insert('login_attempt', ['kind' => $kind, 'ip' => $ip, 'subject' => $subject]);
            if (random_int(1, 100) === 1) { // pulizia occasionale, senza bisogno di un job
                $this->db->query('DELETE FROM login_attempt WHERE tms_ins < DATE_SUB(NOW(), INTERVAL 1 DAY)');
            }
        } catch (\Throwable $e) {
            $this->logger->warning('rate limit: registrazione tentativo fallita', ['error' => $e->getMessage()]);
        }
    }

    /** I refresh token sono salvati come SHA-256: un dump del DB non li rende utilizzabili. */
    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function handleFailedAttempt(array $user, string $username): void
    {
        $maxAttempts = $this->settings['app']['max_failed_attempts'];
        $newCount    = (int)$user['failed_attempt'] + 1;

        if ($newCount >= $maxAttempts) {
            // Blocco a tempo (non più permanente): chi conosce uno username non può
            // più disattivare l'account di qualcun altro, solo rallentarlo di qualche minuto.
            // `valid` resta riservato alla disattivazione decisa da un amministratore.
            $minutes = $this->settings['app']['lockout_minutes'];
            $this->db->update('user', [
                'failed_attempt' => 0,
                'locked_until'   => $this->db->sqleval('DATE_ADD(NOW(), INTERVAL %i MINUTE)', $minutes),
            ], 'usr_id=%s', $user['usr_id']);
            $this->logger->warning('Account bloccato temporaneamente per troppi tentativi', [
                'usr_id' => $user['usr_id'], 'minutes' => $minutes,
            ]);
        } else {
            $this->db->update('user', ['failed_attempt' => $newCount], 'usr_id=%s', $user['usr_id']);
            $this->logger->info('Tentativo di login fallito', ['usr_id' => $user['usr_id']]);
        }
    }

    private function getCompanyStatus(array $user): string
    {
        if ((int)$user['company_id'] === 0) {
            return 'active';
        }

        $stato = $this->db->queryFirstField(
            'SELECT stato FROM company WHERE id = %i',
            $user['company_id']
        );

        return ($stato === 'Attiva') ? 'active' : 'inactive';
    }

    private function generateTokenPair(array $user): array
    {
        $now         = time();
        $secret      = $this->settings['jwt']['secret'];
        $expiryHours = $this->settings['jwt']['expiry'];

        $accessToken = JWT::encode([
            'iss'  => 'geco-api',
            'iat'  => $now,
            'exp'  => $now + ($expiryHours * 3600),
            'user' => $this->userPayload($user),
        ], $secret, 'HS256');

        $refreshToken = bin2hex(random_bytes(32));

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $refreshToken,
        ];
    }

    private function userPayload(array $user): array
    {
        try {
            $company = $this->db->queryFirstRow('SELECT lingua, valuta FROM company WHERE id = %i', (int) $user['company_id']) ?: [];
        } catch (\Throwable) {
            $company = []; // tabella non ancora aggiornata: default it/EUR
        }
        return [
            'usr_id'     => $user['usr_id'],
            'name'       => $user['name'],
            'email'      => $user['email'],
            'group'      => $user['gruppo'],
            'company_id' => (int)$user['company_id'],
            'lang'       => $user['lang'] ?? 'it',
            // Profilo della company (lingua dei documenti, valuta, fatturazione SDI): serve al frontend
            'company_lang'     => $company['lingua'] ?? 'it',
            'company_currency' => $company['valuta'] ?? 'EUR',
            // Modalità standalone (mono-company): il frontend nasconde i flussi SaaS
            'standalone'          => \Geco\Support\Standalone::enabled(),
            'can_manage_platform' => \Geco\Support\Standalone::enabled() && in_array('Admin', array_map('trim', explode(',', (string) $user['gruppo'])), true)
                || in_array('SuperAdmin', array_map('trim', explode(',', (string) $user['gruppo'])), true),
        ];
    }

    // ---------------------------------------------------------------
    // Tracking login per le statistiche aggregate SuperAdmin (browser/OS/
    // country) — tabella `login_log`, letta da DashboardService::superadmin().
    // Best-effort: un errore qui non deve mai far fallire il login.
    // ---------------------------------------------------------------
    private function logLogin(array $user, array $context): void
    {
        try {
            $userAgent = (string) ($context['user_agent'] ?? '');
            $this->db->insert('login_log', [
                'usr_id'     => $user['usr_id'],
                'company_id' => (int) $user['company_id'],
                'ip'         => $context['ip'] ?? null,
                'browser'    => $this->parseBrowser($userAgent),
                'os'         => $this->parseOs($userAgent),
                'country'    => $context['country'] ?? null,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('logLogin: impossibile registrare il login', ['error' => $e->getMessage()]);
        }
    }

    /** Rilevamento browser semplice via User-Agent (no dipendenze esterne). */
    private function parseBrowser(string $userAgent): string
    {
        return match (true) {
            $userAgent === ''                          => 'Sconosciuto',
            str_contains($userAgent, 'Edg/')            => 'Edge',
            str_contains($userAgent, 'OPR/')
                || str_contains($userAgent, 'Opera')    => 'Opera',
            str_contains($userAgent, 'Firefox/')        => 'Firefox',
            str_contains($userAgent, 'CriOS/')
                || (str_contains($userAgent, 'Chrome/') && !str_contains($userAgent, 'Chromium')) => 'Chrome',
            str_contains($userAgent, 'Safari/')
                && str_contains($userAgent, 'Version/') => 'Safari',
            default                                     => 'Altro',
        };
    }

    /** Rilevamento OS semplice via User-Agent (no dipendenze esterne). */
    private function parseOs(string $userAgent): string
    {
        return match (true) {
            $userAgent === ''                       => 'Sconosciuto',
            str_contains($userAgent, 'Windows')     => 'Windows',
            str_contains($userAgent, 'iPhone')
                || str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Mac OS X')    => 'macOS',
            str_contains($userAgent, 'Android')     => 'Android',
            str_contains($userAgent, 'Linux')       => 'Linux',
            default                                 => 'Altro',
        };
    }
}
