<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Firebase\JWT\JWT;
use Geco\Services\AuditService;
use Geco\Services\AuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class AuthController extends BaseController
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly AuditService $audit,
    ) {}

    // ---------------------------------------------------------------
    // POST /api/auth/login
    // ---------------------------------------------------------------
    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body     = $request->getParsedBody() ?? [];
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');

        if (empty($username) || empty($password)) {
            return $this->badRequest($response, 'Username e password obbligatori');
        }

        $context = $this->requestContext($request);
        $result = $this->authService->attempt($username, $password, $context);

        // Registro audit. Per i tentativi falliti il nome utente è registrato solo se esiste
        // davvero (altrimenti potrebbe essere una password digitata nel campo sbagliato).
        if ($result['status'] === 'ok') {
            $this->audit->log('auth.login', $result['user']['usr_id'], (int) $result['user']['company_id'], $context['ip'] ?? null, '', '', 200);
        } else {
            $known = $this->audit->knownUser($username);
            $this->audit->log('auth.login_failed', $known['usr_id'] ?? null, $known['company_id'] ?? null, $context['ip'] ?? null, '', (string) $result['status'], $result['status'] === 'throttled' ? 429 : 401);
        }

        return match ($result['status']) {
            'ok'      => $this->ok($response, [
                'access_token'  => $result['access_token'],
                'refresh_token' => $result['refresh_token'],
                'user'          => $result['user'],
            ]),
            'locked'  => $this->json($response, ['error' => "Account temporaneamente bloccato per troppi tentativi falliti. Riprova tra {$result['retry_minutes']} minuti"], 403),
            'throttled' => $this->tooManyRequests($response, (int) $result['retry_minutes']),
            'inactive'=> $this->json($response, ['error' => 'Company non attiva'], 403),
            default   => $this->unauthorized($response, 'Credenziali non valide'),
        };
    }

    // ---------------------------------------------------------------
    // POST /api/auth/logout
    // ---------------------------------------------------------------
    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $this->authService->invalidateSession($user['usr_id'] ?? '');
        $this->audit->log('auth.logout', $user['usr_id'] ?? null, isset($user['company_id']) ? (int) $user['company_id'] : null, AuditService::clientIp($request), '', '', 204);
        return $this->noContent($response);
    }

    // ---------------------------------------------------------------
    // POST /api/auth/refresh
    // Body: { "refresh_token": "..." }
    // ---------------------------------------------------------------
    public function refresh(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = trim((string)($request->getParsedBody()['refresh_token'] ?? ''));

        if (empty($token)) {
            return $this->badRequest($response, 'refresh_token mancante');
        }

        $result = $this->authService->refreshTokens($token);

        if (!$result) {
            return $this->unauthorized($response, 'Refresh token non valido o scaduto');
        }

        return $this->ok($response, $result);
    }

    // ---------------------------------------------------------------
    // POST /api/auth/forgot-password
    // Body: { "email": "..." }
    // ---------------------------------------------------------------
    public function forgotPassword(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $email = filter_var(
            trim((string)($request->getParsedBody()['email'] ?? '')),
            FILTER_SANITIZE_EMAIL
        );

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->badRequest($response, 'Email non valida');
        }

        // Risposta sempre positiva per non rivelare se l'email esiste
        $this->audit->log('auth.password_forgot', null, null, AuditService::clientIp($request), '', '', 200);
        $status = $this->authService->requestPasswordReset($email, (string) ($this->requestContext($request)['ip'] ?? 'unknown'));
        if ($status === 'throttled') {
            return $this->tooManyRequests($response, 15);
        }

        return $this->ok($response, ['message' => 'Se l\'email è registrata riceverai le istruzioni']);
    }

    // ---------------------------------------------------------------
    // POST /api/auth/reset-password
    // Body: { "token": "...", "password": "...", "password_confirm": "..." }
    // ---------------------------------------------------------------
    public function resetPassword(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body    = $request->getParsedBody() ?? [];
        $token   = trim((string)($body['token']            ?? ''));
        $pass    = (string)($body['password']              ?? '');
        $confirm = (string)($body['password_confirm']      ?? '');

        if (empty($token) || empty($pass)) {
            return $this->badRequest($response, 'Token e password obbligatori');
        }

        if ($pass !== $confirm) {
            return $this->badRequest($response, 'Le password non coincidono');
        }

        $errors = $this->validatePasswordStrength($pass);
        if (!empty($errors)) {
            return $this->badRequest($response, 'Password non abbastanza sicura', $errors);
        }

        $ok = $this->authService->resetPassword($token, $pass);
        $this->audit->log($ok ? 'auth.password_reset' : 'auth.password_reset_failed', null, null, AuditService::clientIp($request), '', '', $ok ? 200 : 400);

        if (!$ok) {
            return $this->badRequest($response, 'Token non valido o scaduto');
        }

        return $this->ok($response, ['message' => 'Password aggiornata con successo']);
    }

    // ---------------------------------------------------------------
    // Helpers privati
    // ---------------------------------------------------------------

    private function validatePasswordStrength(string $password): array
    {
        $errors = [];

        if (strlen($password) < 8) {
            $errors[] = 'Minimo 8 caratteri';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Almeno una lettera maiuscola';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Almeno una lettera minuscola';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'Almeno un numero';
        }
        if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
            $errors[] = 'Almeno un carattere speciale';
        }

        return $errors;
    }

    /**
     * Estrae IP/User-Agent/country dalla request per il tracking login
     * (vedi AuthService::logLogin). Il country è valorizzato solo se il
     * reverse proxy davanti all'app inietta un header noto (Cloudflare o
     * simili) — altrimenti resta null.
     */
    private function requestContext(ServerRequestInterface $request): array
    {
        $server = $request->getServerParams();
        // Di default l'IP è REMOTE_ADDR: gli header tipo X-Forwarded-For li scrive
        // il client e chiunque potrebbe falsificarli per aggirare il rate limit.
        // Dietro a un reverse proxy fidato (Cloudflare Tunnel, nginx...) si indica in
        // CLIENT_IP_HEADER l'header con cui il proxy passa l'IP reale (es. CF-Connecting-IP):
        // da attivare SOLO se il backend è raggiungibile unicamente tramite quel proxy.
        $ip = $server['REMOTE_ADDR'] ?? null;
        $ipHeader = trim((string) ($_ENV['CLIENT_IP_HEADER'] ?? ''));
        if ($ipHeader !== '') {
            $candidate = trim(explode(',', $request->getHeaderLine($ipHeader))[0]);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $ip = $candidate;
            }
        }

        $country = $request->getHeaderLine('CF-IPCountry') ?: $request->getHeaderLine('X-Country-Code');

        return [
            'ip'         => $ip,
            'user_agent' => $request->getHeaderLine('User-Agent'),
            'country'    => $country !== '' ? $country : null,
        ];
    }
}
