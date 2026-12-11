<?php

declare(strict_types=1);

namespace Geco\Services;

use Geco\Mail\SmtpMailer;
use Geco\Support\I18n;
use MeekroDB;
use Psr\Log\LoggerInterface;

/**
 * Punto unico per l'invio di email transazionali (primo accesso, reset password,
 * digest notifiche). Se l'invio fallisce, NON lancia eccezioni verso il chiamante:
 * logga l'errore e ritorna false — un'email che non parte non deve mai far
 * fallire l'operazione principale (creazione utente, richiesta reset, ecc.).
 */
class MailService
{
    private readonly SmtpMailer $mailer;
    private readonly string $appUrl;
    private readonly bool $configured;

    public function __construct(
        private readonly LoggerInterface $logger,
        array $settings,
        private readonly ?MeekroDB $db = null,
    ) {
        $mail = $settings['mail'] ?? [];
        $this->appUrl = rtrim($settings['app']['url'] ?? '', '/');
        $this->configured = !empty($mail['host']);

        $this->mailer = new SmtpMailer(
            host: $mail['host'] ?? '',
            port: (int) ($mail['port'] ?? 587),
            username: $mail['username'] ?? '',
            password: $mail['password'] ?? '',
            encryption: $mail['encryption'] ?? 'tls',
            fromAddress: $mail['from_address'] ?? 'no-reply@localhost',
            fromName: $mail['from_name'] ?? 'GECO',
        );
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    /**
     * Riprova l'invio delle email di primo accesso/reset password rimaste
     * in sospeso (reset_link_sent = 0) — logica estratta da
     * bin/send-pending-mail.php per essere riusabile anche da
     * CronService::runNow() (pannello SuperAdmin, esecuzione sincrona
     * on-demand) oltre che dal job schedulato.
     */
    public function sendPendingMail(): array
    {
        if ($this->db === null) {
            throw new \LogicException('sendPendingMail() richiede MeekroDB iniettato in MailService');
        }
        if (!$this->configured) {
            return ['sent' => 0, 'total' => 0, 'errors' => ['SMTP non configurato (MAIL_HOST mancante)']];
        }

        $pending = $this->db->query(
            "SELECT usr_id, name, email, reset_password, token_reset
             FROM user
             WHERE reset_link_sent = 0
               AND token_reset IS NOT NULL
               AND token_reset_expire >= NOW()
               AND reset_password IN (1, 2)"
        );

        $sent = 0;
        $errors = [];
        foreach ($pending as $user) {
            $ok = $user['reset_password'] === 2
                ? $this->sendSignup($user['email'], $user['name'], $user['usr_id'], $user['token_reset'])
                : $this->sendPasswordReset($user['email'], $user['name'], $user['token_reset']);

            if ($ok) {
                $this->db->update('user', ['reset_link_sent' => 1], 'usr_id=%s', $user['usr_id']);
                $sent++;
            } else {
                $errors[] = "Invio fallito per {$user['email']}";
            }
        }

        return ['sent' => $sent, 'total' => count($pending), 'errors' => $errors];
    }

    /**
     * Email di benvenuto con link per impostare la password al primo accesso
     * (reset_password = 2 nella tabella user).
     */
    public function sendSignup(string $toEmail, string $userName, string $usrId, string $resetToken): bool
    {
        $actionUrl = "{$this->appUrl}/#/recupera-password/{$resetToken}";

        // L'email è nella lingua del destinatario (user.lang), non di chi la fa partire
        return I18n::using($this->langFor($toEmail), function () use ($toEmail, $userName, $usrId, $actionUrl) {
            $content = $this->render('signup.html', [
                'username'   => $userName,
                'user_id'    => $usrId,
                'action_url' => $actionUrl,
            ]);
            return $this->dispatch([$toEmail], I18n::t('GECO — Imposta la tua password'), $content);
        });
    }

    /**
     * Email di reset password (reset_password = 1, richiesta esplicita dall'utente).
     */
    public function sendPasswordReset(string $toEmail, string $userName, string $resetToken): bool
    {
        $actionUrl = "{$this->appUrl}/#/recupera-password/{$resetToken}";

        return I18n::using($this->langFor($toEmail), function () use ($toEmail, $userName, $actionUrl) {
            $content = $this->render('password-reset.html', [
                'username'   => $userName,
                'action_url' => $actionUrl,
            ]);
            return $this->dispatch([$toEmail], I18n::t('GECO — Reimposta la tua password'), $content);
        });
    }

    /**
     * Digest di notifiche per un utente. $events è un array di righe della
     * tabella `events` (già filtrate per quell'utente e non ancora inviate).
     *
     * @param array<int, array{title:string, description:string, link:string}> $events
     */
    public function sendNotificationDigest(string $toEmail, string $userName, array $events): bool
    {
        if (empty($events)) {
            return true;
        }

        $itemsHtml = '';
        foreach ($events as $event) {
            $itemsHtml .= $this->renderItem($event);
        }

        $content = $this->render('notification-digest.html', [
            'username' => $userName,
            'count'    => (string) count($events),
            'items'    => $itemsHtml,
        ]);

        $count = count($events);
        // La lingua è quella impostata dal chiamante (EventService::sendPendingDigests usa I18n::using)
        $subject = $count === 1
            ? I18n::t('GECO — 1 nuovo aggiornamento')
            : I18n::t('GECO — {count} nuovi aggiornamenti', ['count' => $count]);

        return $this->dispatch([$toEmail], $subject, $content);
    }

    /** Lingua del destinatario (user.lang); se non determinabile, quella della richiesta corrente. */
    private function langFor(string $email): string
    {
        if ($this->db !== null) {
            try {
                $lang = $this->db->queryFirstField('SELECT lang FROM user WHERE email = %s LIMIT 1', $email);
                if ($lang) {
                    return I18n::normalize($lang);
                }
            } catch (\Throwable) {
                // colonna/tabella non disponibile: ripiega sulla lingua corrente
            }
        }
        return I18n::locale();
    }

    private function renderItem(array $event): string
    {
        $link = htmlspecialchars($this->appUrl . $event['link'], ENT_QUOTES);
        $title = htmlspecialchars($event['title'], ENT_QUOTES);
        $description = htmlspecialchars($event['description'] ?? '', ENT_QUOTES);

        return <<<HTML
        <table role="presentation" width="100%" style="border-top:1px solid #E2E6EA;padding:12px 0;margin-bottom:4px;">
          <tr>
            <td style="padding:12px 0;">
              <a href="{$link}" style="font-size:14px;font-weight:600;color:#1B2430;text-decoration:none;">{$title}</a><br />
              <span style="font-size:13px;color:#57636F;">{$description}</span>
            </td>
          </tr>
        </table>
        HTML;
    }

    private function render(string $templateFile, array $placeholders): string
    {
        $baseDir = __DIR__ . '/../../resources/mail-templates';
        // Template localizzati in resources/mail-templates/<lingua>/ (it = cartella principale)
        $locale = I18n::locale();
        $dir = ($locale !== I18n::DEFAULT && is_dir("{$baseDir}/{$locale}")) ? "{$baseDir}/{$locale}" : $baseDir;
        $layout = file_get_contents("{$dir}/layout.html");
        $content = file_get_contents("{$dir}/{$templateFile}");

        foreach ($placeholders as $key => $value) {
            $content = str_replace('{{' . $key . '}}', $value, $content);
        }

        return str_replace('{{content}}', $content, $layout);
    }

    private function dispatch(array $to, string $subject, string $htmlBody): bool
    {
        if (!$this->configured) {
            $this->logger->warning('Invio email saltato: SMTP non configurato', ['to' => $to, 'subject' => $subject]);
            return false;
        }

        $ok = $this->mailer->send($to, $subject, $htmlBody);

        if (!$ok) {
            $this->logger->error('Invio email fallito', [
                'to' => $to,
                'subject' => $subject,
                'error' => $this->mailer->getLastError(),
            ]);
        }

        return $ok;
    }
}
