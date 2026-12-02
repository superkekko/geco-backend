#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Bootstrap del primo utente SuperAdmin — da eseguire UNA SOLA VOLTA, subito
 * dopo aver creato lo schema del database e prima di aprire l'app al
 * pubblico.
 *
 * Il primo SuperAdmin non può nascere "dal programma" — non esiste ancora
 * nessuno con i permessi per crearlo — quindi va seminato direttamente nel
 * DB, da riga di comando. Segue esattamente lo stesso schema di invito degli
 * altri utenti (nessuna password in chiaro: link di reset via email, o
 * stampato a terminale se l'SMTP non è configurato) — vedi
 * CompanyService::create() per il caso equivalente del primo Admin di una company.
 *
 * Uso:
 *   php bin/seed-first-superadmin.php <usr_id> "<nome>" <email>
 *
 * Esempio:
 *   php bin/seed-first-superadmin.php platform-admin "Francesco Bianchi" francesco@example.com
 *
 * Lo user creato ha company_id=0 (il bucket riservato alla piattaforma,
 * mai a un tenant) e gruppo=SuperAdmin.
 */

use DI\ContainerBuilder;
use Geco\Services\MailService;

require __DIR__ . '/../vendor/autoload.php';

$dotenv = __DIR__ . '/../.env';
if (file_exists($dotenv)) {
    foreach (parse_ini_file($dotenv) as $key => $value) {
        $_ENV[$key] = $value;
    }
}

[, $usrId, $name, $email] = $argv + [null, null, null, null];

if (!$usrId || !$name || !$email) {
    fwrite(STDERR, "Uso: php bin/seed-first-superadmin.php <usr_id> \"<nome>\" <email>\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Email non valida: {$email}\n");
    exit(1);
}

$containerBuilder = new ContainerBuilder();
$dependencies = require __DIR__ . '/../config/dependencies.php';
$dependencies($containerBuilder);
$container = $containerBuilder->build();

/** @var \MeekroDB $db */
$db = $container->get(\MeekroDB::class);

// Idempotenza: non creare un secondo SuperAdmin per errore rilanciando lo script.
$existing = (int) $db->queryFirstField("SELECT COUNT(1) FROM user WHERE gruppo LIKE '%SuperAdmin%'");
if ($existing > 0) {
    fwrite(STDERR, "Esiste già almeno un utente SuperAdmin — questo script va eseguito una sola volta.\n");
    fwrite(STDERR, "Per aggiungerne altri, usa il pannello Utenti da un account SuperAdmin esistente.\n");
    exit(1);
}

$dupUser = (int) $db->queryFirstField('SELECT COUNT(1) FROM user WHERE usr_id = %s', $usrId);
if ($dupUser > 0) {
    fwrite(STDERR, "Username '{$usrId}' già in uso.\n");
    exit(1);
}

$resetToken = bin2hex(random_bytes(32));

$db->insert('user', [
    'usr_id'                 => $usrId,
    'name'                   => $name,
    'email'                  => $email,
    'gruppo'                 => 'SuperAdmin',
    'company_id'             => 0,
    'valid'                  => 1,
    'notification_mail'      => 1,
    'reset_password'         => 2, // primo accesso, come i nuovi utenti company
    'token_reset'            => $resetToken,
    'reset_link_sent'        => 0,
    'token_reset_expire'     => date('Y-m-d H:i:s', strtotime('+24 hours')),
    'read_notification_time' => date('Y-m-d H:i:s'),
]);

echo "SuperAdmin '{$usrId}' creato.\n";

/** @var MailService $mail */
$mail = $container->get(MailService::class);

if ($mail->isConfigured()) {
    $sent = $mail->sendSignup($email, $name, $usrId, $resetToken);
    if ($sent) {
        $db->update('user', ['reset_link_sent' => 1], 'usr_id=%s', $usrId);
        echo "Email di primo accesso inviata a {$email}.\n";
        exit(0);
    }
    echo "Invio email fallito — usa il link qui sotto.\n";
}

$appUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
echo "Link di primo accesso (valido 24 ore):\n";
echo "  {$appUrl}/#/recupera-password/{$resetToken}\n";
