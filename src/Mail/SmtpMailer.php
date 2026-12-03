<?php

declare(strict_types=1);

namespace Geco\Mail;

/**
 * Client SMTP minimale, senza dipendenze esterne (niente PHPMailer/Composer package).
 *
 * Copre il caso d'uso comune: connessione in chiaro o STARTTLS, autenticazione
 * AUTH LOGIN, invio di un messaggio HTML a uno o più destinatari. Non è un
 * client SMTP completo (niente AUTH PLAIN/CRAM-MD5, niente allegati, niente
 * pool di connessioni) — è pensato per il volume di un gestionale interno,
 * non per l'invio massivo.
 *
 * Se in futuro serve qualcosa di più robusto, il modo più semplice è
 * sostituire l'interno di questa classe con PHPMailer via Composer — l'uso
 * esterno (MailService) non cambierebbe.
 */
class SmtpMailer
{
    private $socket = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
        private readonly string $encryption, // 'tls' | 'ssl' | 'none'
        private readonly string $fromAddress,
        private readonly string $fromName,
        private readonly int $timeoutSeconds = 15,
    ) {}

    /**
     * Invia un'email HTML. Ritorna true/false — non lancia eccezioni per errori
     * di invio (il chiamante decide se loggare/riprovare), lancia solo per
     * errori di configurazione palesemente irrecuperabili.
     *
     * @param string[] $toAddresses
     */
    public function send(array $toAddresses, string $subject, string $htmlBody): bool
    {
        // Difesa contro l'iniezione di header/comandi SMTP: i destinatari finiscono
        // in "RCPT TO" e nell'header "To", quindi devono essere indirizzi validi
        // (FILTER_VALIDATE_EMAIL rifiuta CR/LF e spazi).
        $toAddresses = array_values(array_filter($toAddresses, fn($a) => is_string($a) && filter_var($a, FILTER_VALIDATE_EMAIL) !== false));
        if (empty($toAddresses)) {
            $this->lastError = 'Nessun destinatario valido';
            return false;
        }

        try {
            $this->connect();
            $this->hello();
            if ($this->encryption === 'tls') {
                $this->startTls();
                $this->hello(); // EHLO va ripetuto dopo STARTTLS
            }
            if ($this->username !== '') {
                $this->authenticate();
            }
            $this->mailFrom();
            foreach ($toAddresses as $to) {
                $this->rcptTo($to);
            }
            $this->data($toAddresses, $subject, $htmlBody);
            $this->quit();
            return true;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->closeQuietly();
            return false;
        }
    }

    private ?string $lastError = null;

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    private function connect(): void
    {
        $transport = $this->encryption === 'ssl' ? 'ssl://' : '';
        $this->socket = @stream_socket_client(
            "{$transport}{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeoutSeconds
        );
        if (!$this->socket) {
            throw new \RuntimeException("Connessione SMTP fallita: $errstr ($errno)");
        }
        stream_set_timeout($this->socket, $this->timeoutSeconds);
        $this->expect(220);
    }

    private function hello(): void
    {
        $this->command('EHLO ' . gethostname(), 250);
    }

    private function startTls(): void
    {
        $this->command('STARTTLS', 220);
        $ok = @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$ok) {
            throw new \RuntimeException('Attivazione STARTTLS fallita');
        }
    }

    private function authenticate(): void
    {
        $this->command('AUTH LOGIN', 334);
        $this->command(base64_encode($this->username), 334);
        $this->command(base64_encode($this->password), 235);
    }

    private function mailFrom(): void
    {
        $this->command('MAIL FROM:<' . $this->fromAddress . '>', 250);
    }

    private function rcptTo(string $address): void
    {
        $this->command('RCPT TO:<' . $address . '>', [250, 251]);
    }

    private function data(array $to, string $subject, string $htmlBody): void
    {
        $this->command('DATA', 354);

        $headers = [
            'From: ' . $this->encodeHeader($this->fromName) . ' <' . $this->fromAddress . '>',
            'To: ' . implode(', ', $to),
            'Subject: ' . $this->encodeHeader($subject),
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Date: ' . date('r'),
        ];

        // Byte-stuffing: una riga che inizia per '.' va raddoppiata (RFC 5321)
        $escapedBody = preg_replace('/^\./m', '..', $htmlBody);

        $message = implode("\r\n", $headers) . "\r\n\r\n" . $escapedBody . "\r\n.";
        $this->write($message);
        $this->expect(250);
    }

    private function quit(): void
    {
        $this->write('QUIT');
        $this->closeQuietly();
    }

    private function closeQuietly(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    private function command(string $line, int|array $expectedCodes): void
    {
        $this->write($line);
        $this->expect($expectedCodes);
    }

    private function write(string $line): void
    {
        fwrite($this->socket, $line . "\r\n");
    }

    private function expect(int|array $expectedCodes): void
    {
        $expected = is_array($expectedCodes) ? $expectedCodes : [$expectedCodes];
        $response = '';
        do {
            $line = fgets($this->socket, 515);
            if ($line === false) {
                throw new \RuntimeException('Connessione SMTP interrotta durante la lettura della risposta');
            }
            $response .= $line;
        } while (isset($line[3]) && $line[3] === '-'); // risposte multilinea: "250-...", ultima riga "250 ..."

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new \RuntimeException("Risposta SMTP inattesa: $response");
        }
    }

    private function encodeHeader(string $value): string
    {
        // Encoded-word per header con caratteri non-ASCII (nomi con accenti, ecc.)
        if (preg_match('/[^\x20-\x7E]/', $value)) {
            return '=?UTF-8?B?' . base64_encode($value) . '?=';
        }
        return $value;
    }
}
