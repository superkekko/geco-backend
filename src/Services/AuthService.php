<?php

declare(strict_types=1);

namespace Geco\Services;

use Firebase\JWT\JWT;
use MeekroDB;
use Psr\Log\LoggerInterface;

class AuthService
{
    /** Hash bcrypt (cost 12) di un valore casuale: serve solo per uniformare i tempi di login. */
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
        $user = $this->db->queryFirstRow(
            'SELECT * FROM user WHERE usr_id = %s AND valid = 1',
            $username
        );

        if (empty($user)) {
            // Verifica fittizia: tempo di risposta simile a quello di un utente
            // esistente, così non si distingue "utente inesistente" da "password errata".
            password_verify($password, self::DUMMY_HASH);
            $this->logger->info('Login fallito: utente non trovato');
            return ['status' => 'invalid'];
        }

        if (!password_verify($password, $user['passwd_hash'] ?? '')) {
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
            'SELECT * FROM user_session WHERE token = %s AND token_expire >= NOW()',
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
    public function requestPasswordReset(string $email): void
    {
        $user = $this->db->queryFirstRow(
            'SELECT usr_id, name FROM user WHERE email = %s AND valid = 1',
            $email
        );

        if (empty($user)) {
            return; // Non rivela se l'email esiste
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
            'passwd_hash'        => password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]),
        ], 'usr_id=%s', $usrId);

        // Dopo un cambio password le sessioni già aperte vanno chiuse.
        $this->invalidateSession($usrId);

        return true;
    }

    // ---------------------------------------------------------------
    // Privati
    // ---------------------------------------------------------------

    /** I refresh token sono salvati come SHA-256: un dump del DB non li rende utilizzabili. */
    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function handleFailedAttempt(array $user, string $username): void
    {
        $maxAttempts = $this->settings['app']['max_failed_attempts'];
        $newCount    = (int)$user['failed_attempt'] + 1;

        $this->db->update('user', [
            'failed_attempt' => $newCount,
        ], 'usr_id=%s', $user['usr_id']);

        if ($newCount >= $maxAttempts) {
            $this->db->update('user', ['valid' => 0], 'usr_id=%s', $user['usr_id']);
            $this->logger->warning('Account bloccato per troppi tentativi', ['usr_id' => $user['usr_id']]);
        } else {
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
        return [
            'usr_id'     => $user['usr_id'],
            'name'       => $user['name'],
            'email'      => $user['email'],
            'group'      => $user['gruppo'],
            'company_id' => (int)$user['company_id'],
            'lang'       => $user['lang'] ?? 'it',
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
