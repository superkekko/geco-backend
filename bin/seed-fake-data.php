#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generatore di dati fittizi per demo/test.
 *
 * ⚠️ DISTRUTTIVO: cancella TUTTI i dati di test (company, utenti non-
 * SuperAdmin, clienti, progetti, task, issue, preventivi, fatture, ecc.) e
 * rigenera tutto da zero (`DELETE FROM x; ALTER TABLE x AUTO_INCREMENT=1`
 * su ogni tabella).
 * Preserva SOLO gli account SuperAdmin (identità della piattaforma, non
 * dati di test) e la tabella `cron` (configurazione infrastrutturale).
 *
 * ⚠️ SOLO PER SVILUPPO/TEST — NON VA MAI ESEGUITO IN PRODUZIONE, e questo
 * file non dovrebbe proprio esistere in un deploy di produzione: rimuovilo
 * (o escludilo dal pacchetto di release) prima di andare live. Come rete di
 * sicurezza aggiuntiva, lo script si rifiuta di partire se APP_ENV non è
 * 'development'.
 *
 * Usa la libreria Faker (locale it_IT) vendorizzata in vendor-extra/fakerphp
 * — nessuna dipendenza Composer.
 *
 * Passa dai Service reali (ClientService, ProjectService, ecc.) per la
 * GENERAZIONE, non da INSERT scritti a mano: così i dati generati
 * rispettano sempre le stesse regole di validazione/business logic
 * dell'app vera. La CANCELLAZIONE invece è DELETE diretto (i Service non
 * espongono un "cancella tutto", giustamente).
 *
 * Uso — vedi anche SEED-DATA.md per la guida completa:
 *   php bin/seed-fake-data.php --size=demo --yes   (default size=demo)
 *   php bin/seed-fake-data.php --size=small --yes
 *   php bin/seed-fake-data.php --size=medium --yes
 *   php bin/seed-fake-data.php --size=demo --lang=en --yes   (dati in inglese)
 *
 * --lang=it (default): company italiana (EUR, P.IVA/PEC, fatture elettroniche
 *   SDI), nomi/indirizzi italiani, testi in italiano.
 * --lang=en: company con profilo inglese (USD, solo PDF, P.IVA/PEC assenti),
 *   nomi/indirizzi anglosassoni (Faker en_US), testi liberi in inglese, utenti
 *   con interfaccia in inglese. Gli stati e le tipologie (Aperto, Da fare, ...)
 *   restano i valori italiani salvati nel DB: l'interfaccia li traduce da sola.
 *
 * --yes è obbligatorio: senza, lo script si ferma prima di cancellare
 * nulla (rete di sicurezza contro un lancio per sbaglio).
 *
 * Tutti gli utenti generati (compreso l'Admin della company demo) hanno
 * la stessa password fissa: vedi costante DEMO_PASSWORD qui sotto,
 * stampata anche a fine esecuzione insieme allo username dell'Admin.
 */

use DI\ContainerBuilder;
use Geco\Services\{
    CompanyService, UserService, EmployeeService, ClientService,
    QuotationService, ProjectService, TaskService, IssueService, InvoiceService
};

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor-extra/fakerphp/autoload.php';

\Geco\Support\Env::load(__DIR__ . '/../.env');

if (($_ENV['APP_ENV'] ?? '') !== 'development') {
    fwrite(STDERR, "Rifiutato: APP_ENV non è 'development' (è '" . ($_ENV['APP_ENV'] ?? '(vuoto)') . "').\n");
    fwrite(STDERR, "Questo script cancella dati e non deve MAI girare contro un ambiente di produzione.\n");
    exit(1);
}

$opts = getopt('', ['size::', 'lang::', 'yes']);
$size = $opts['size'] ?? 'demo';
$lang = $opts['lang'] ?? 'it';
if (!in_array($lang, ['it', 'en'], true)) {
    fwrite(STDERR, "Lingua non valida: '{$lang}'. Valori ammessi: it, en\n");
    exit(1);
}
$en = $lang === 'en';

if (!array_key_exists('yes', $opts)) {
    fwrite(STDERR, "Questo script CANCELLA tutti i dati di test esistenti (company, utenti, clienti,\n");
    fwrite(STDERR, "progetti, task, issue, preventivi, fatture...) e li rigenera da zero.\n");
    fwrite(STDERR, "Rilancia con --yes per confermare, es.: php bin/seed-fake-data.php --size=demo --yes\n");
    exit(1);
}

$presets = [
    'demo'   => ['users' => 8,  'employees' => 6,  'clients' => 3,  'quotations' => 5,  'projects' => 4,  'tasks' => 20,  'issues' => 15,  'invoices' => 5],
    'small'  => ['users' => 15, 'employees' => 12, 'clients' => 8,  'quotations' => 15, 'projects' => 10, 'tasks' => 80,  'issues' => 60,  'invoices' => 15],
    'medium' => ['users' => 25, 'employees' => 20, 'clients' => 15, 'quotations' => 30, 'projects' => 20, 'tasks' => 200, 'issues' => 150, 'invoices' => 30],
    'large'  => ['users' => 45, 'employees' => 40, 'clients' => 30, 'quotations' => 60, 'projects' => 50, 'tasks' => 400, 'issues' => 300, 'invoices' => 70],
    'big'    => ['users' => 120, 'employees' => 300, 'clients' => 250, 'quotations' => 1000, 'projects' => 850, 'tasks' => 1200, 'issues' => 2000, 'invoices' => 200],
];

if (!isset($presets[$size])) {
    fwrite(STDERR, "Size non valida: '{$size}'. Valori ammessi: " . implode(', ', array_keys($presets)) . "\n");
    exit(1);
}
$n = $presets[$size];

$faker = Faker\Factory::create($en ? 'en_US' : 'it_IT');

// Testo libero generato: italiano o inglese
function tx(string $it, string $enText): string
{
    global $en;
    return $en ? $enText : $it;
}

$containerBuilder = new ContainerBuilder();
$dependencies = require __DIR__ . '/../config/dependencies.php';
$dependencies($containerBuilder);
$container = $containerBuilder->build();

/** @var \MeekroDB $db */
$db = $container->get(\MeekroDB::class);

// -----------------------------------------------------------------
// 0) Cancellazione — tutto ciò che è dati di test. MAI toccati: `cron`
//    (configurazione, non dati di test) e gli account SuperAdmin (identità
//    della piattaforma — vengono preservati anche in `user`/`user_session`).
// -----------------------------------------------------------------
echo "Cancello i dati di test esistenti...\n";

$childTables = [
    'client_note', 'client_person', 'employee_note',
    'quotation_note', 'quotation_activity', 'issue_note', 'project_note',
    'project_avanzamento', 'task_note', 'watcher', 'invoice_detail',
    'timesheet_detail', 'timesheet_expenses', 'files', 'events', 'user_skill',
];
$mainTables = [
    'client', 'employee', 'quotation', 'project', 'task', 'issue',
    'invoice', 'schedule', 'sprint', 'timesheet',
];

foreach (array_merge($childTables, $mainTables) as $table) {
    $db->query("DELETE FROM {$table}");
    $db->query("ALTER TABLE {$table} AUTO_INCREMENT = 1");
}

$db->query("DELETE FROM user_session WHERE usr_id NOT IN (SELECT usr_id FROM user WHERE gruppo LIKE '%SuperAdmin%')");
$db->query("DELETE FROM user WHERE gruppo NOT LIKE '%SuperAdmin%'");
$db->query("ALTER TABLE user AUTO_INCREMENT = 1");
$db->query("DELETE FROM company");
$db->query("ALTER TABLE company AUTO_INCREMENT = 1");

echo "  \xE2\x9C\x93 Fatto.\n";

$companyService   = $container->get(CompanyService::class);
$userService      = $container->get(UserService::class);
$employeeService  = $container->get(EmployeeService::class);
$clientService    = $container->get(ClientService::class);
$quotationService = $container->get(QuotationService::class);
$projectService   = $container->get(ProjectService::class);
$taskService      = $container->get(TaskService::class);
$issueService     = $container->get(IssueService::class);
$invoiceService   = $container->get(InvoiceService::class);

// Nessun utente reale dietro questo script: un contesto sintetico basta,
// nessuna FK reale lo richiede (stesso principio già usato per l'attore
// 'system' del job cron generate-saas-invoices).
$seedActor = ['usr_id' => 'seed-script', 'company_id' => 0, 'group' => 'SuperAdmin'];

const DEMO_PASSWORD = 'Demo1234!';

$slug = 'demo';

/**
 * @param string $step
 * @param array|string $errors
 * @return void
 */
function fail($step, $errors)
{
    fwrite(STDERR, "Errore durante '{$step}': " . (is_array($errors) ? implode('; ', $errors) : $errors) . "\n");
    exit(1);
}

echo "Genero dati fittizi (size={$size}, lang={$lang})...\n";

// -----------------------------------------------------------------
// 1) Company + primo Admin (già gestito da CompanyService::create():
//    crea anche la prima fattura di abbonamento SaaS in automatico)
// -----------------------------------------------------------------
$companyData = [
    'name'           => $faker->company() . ' (demo)',
    // Profilo it: dati per lo SDI (P.IVA, PEC); profilo en: solo PDF, nessun dato fiscale italiano
    'piva'           => $en ? null : $faker->vat(),
    'cf'             => $en ? null : $faker->vat(),
    'sede'           => $faker->streetAddress() . ', ' . $faker->postcode() . ', ' . $faker->city(),
    'nazione'        => $en ? 'United States' : 'Italia',
    'telefono'       => $en ? $faker->bothify('+1 ### ### ####') : $faker->bothify('0## ### ####'),
    'pec'            => $en ? null : "pec.{$slug}@example.test",
    'lingua'         => $lang,
    'valuta'         => $en ? 'USD' : 'EUR',
    'reference_user' => "admin-{$slug}",
    'reference_name' => $faker->name(),
    'reference_mail' => "admin.{$slug}@example.test",
    'seats'          => $n['users'] + 5,
    'importo'        => $faker->randomElement([49, 99, 149, 249]),
    'sconto'         => 0,
    'bill_type'      => $faker->randomElement(['month', 'year']),
    'stato'          => 'Attiva',
];
$errors = $companyService->validate($companyData);
if (!empty($errors)) fail('creazione company', $errors);

$companyResult = $companyService->create($companyData, $seedActor);
if (!$companyResult['success']) fail('creazione company', $companyResult['message']);

$company = $companyResult['data'];
$companyId = (int) $company['id'];

// CompanyService::create() crea l'admin senza password (link di primo accesso
// via mail): per i dati di prova gli diamo subito la password demo.
$db->update('user', [
    'passwd_hash'        => password_hash(DEMO_PASSWORD, PASSWORD_BCRYPT, ['cost' => 12]),
    'reset_password'     => 0,
    'lang'               => $lang,
    'token_reset'        => null,
    'token_reset_expire' => null,
], 'usr_id=%s', $companyData['reference_user']);
echo "  \xE2\x9C\x93 Company #{$companyId} creata, admin '{$companyData['reference_user']}' (password: " . DEMO_PASSWORD . ")\n";

// Da qui in poi si opera "come" l'admin appena creato, dentro la nuova company.
$actor = ['usr_id' => $companyData['reference_user'], 'company_id' => $companyId, 'group' => 'Admin'];

// -----------------------------------------------------------------
// 2) Utenti (un ruolo a testa, distribuiti sui ruoli di business)
// -----------------------------------------------------------------
$roles = ['Project Manager', 'Tech Leader', 'Project Supervisor', 'Seller', 'Seller Supervisor', 'Accounting', 'Human Resource', 'User'];
$usersByRole = [];

for ($i = 0; $i < $n['users']; $i++) {
    $name = $faker->name();
    $usrId = 'u-' . $slug . '-' . ($i + 1);
    $role = $roles[$i % count($roles)];

    $result = $userService->create([
        'usr_id'            => $usrId,
        'name'              => $name,
        'email'             => "user{$i}.{$slug}@example.test",
        'gruppo'            => [$role],
        'costo'             => $faker->numberBetween(50, 500),
        'ore_lav'           => 8,
        'ferie_annuali'     => 26,
        'permessi_annuali'  => 32,
        'password'          => DEMO_PASSWORD,
        'lang'              => $lang,
    ], $actor);

    if (!$result['success']) {
        echo "  ! Utente {$usrId} saltato: {$result['message']}\n";
        continue;
    }

    $usersByRole[$role][] = $usrId;
}
echo "  \xE2\x9C\x93 " . array_sum(array_map('count', $usersByRole)) . " utenti creati\n";

function pickUser($usersByRole, $roles, $fallback)
{
    foreach ($roles as $role) {
        if (!empty($usersByRole[$role])) {
            return $usersByRole[$role][array_rand($usersByRole[$role])];
        }
    }
    return $fallback;
}

$fallbackUser = $companyData['reference_user'];

// -----------------------------------------------------------------
// 3) Dipendenti (alcuni collegati a un utente esistente, come nella realtà)
// -----------------------------------------------------------------
$employeeIds = [];
$linkableUsers = array_values(array_merge(...array_values($usersByRole ?: [[]])));

for ($i = 0; $i < $n['employees']; $i++) {
    $data = [
        'nominativo'  => $faker->name(),
        'cf'          => $en ? null : $faker->taxId(),
        'mail'        => "employee{$i}.{$slug}@example.test",
        'telefono'    => $en ? $faker->bothify('+1 ### ### ####') : $faker->bothify('3## ### ####'),
        'status'      => $faker->randomElement(['Attivo', 'Attivo', 'Attivo', 'In prova']),
        'data_inizio' => $faker->dateTimeBetween('-3 years', '-1 month')->format('Y-m-d'),
        'ral'         => $faker->numberBetween(22, 55) * 1000,
        // un dipendente su tre risulta collegato a un utente già creato
        'usr_id'      => ($i % 3 === 0 && !empty($linkableUsers)) ? $linkableUsers[array_rand($linkableUsers)] : null,
    ];
    $errors = $employeeService->validate($data);
    if (!empty($errors)) { echo "  ! Dipendente saltato: " . implode('; ', $errors) . "\n"; continue; }

    $employee = $employeeService->create($data, $actor);
    if ($employee) $employeeIds[] = (int) $employee['id'];
}
echo "  \xE2\x9C\x93 " . count($employeeIds) . " dipendenti creati\n";

// -----------------------------------------------------------------
// 4) Clienti
// -----------------------------------------------------------------
$clientIds = [];
for ($i = 0; $i < $n['clients']; $i++) {
    $data = [
        'intestazione' => $faker->company(),
        'piva'         => $en ? '' : $faker->vat(),
        'cf'           => $en ? null : $faker->vat(),
        'sede'         => $faker->streetAddress() . ', ' . $faker->postcode() . ', ' . $faker->city(),
        'pec'          => $en ? '' : "pec.client{$i}.{$slug}@example.test",
        'mail'         => "client{$i}.{$slug}@example.test",
        'telefono'     => $en ? $faker->bothify('+1 ### ### ####') : $faker->bothify('0## ### ####'),
        'assegnatario' => pickUser($usersByRole, ['Seller'], $fallbackUser),
        'supervisor'   => pickUser($usersByRole, ['Seller Supervisor'], $fallbackUser),
        'status'       => 'attivo',
    ];
    $errors = $clientService->validate($data, false, $companyId);
    if (!empty($errors)) { echo "  ! Cliente saltato: " . implode('; ', $errors) . "\n"; continue; }

    $client = $clientService->create($data, $actor);
    if ($client) $clientIds[] = (int) $client['id'];
}
echo "  \xE2\x9C\x93 " . count($clientIds) . " clienti creati\n";

if (empty($clientIds)) {
    fail('generazione dati', 'nessun cliente creato, impossibile proseguire con preventivi/progetti/fatture');
}

// -----------------------------------------------------------------
// 5) Preventivi
// -----------------------------------------------------------------
$quotationStatuses = ['Aperta', 'In negoziazione', 'Vinta', 'Persa'];
for ($i = 0; $i < $n['quotations']; $i++) {
    $data = [
        'nome'         => tx('Offerta ', 'Proposal: ') . $faker->bs(),
        'client_id'    => $clientIds[array_rand($clientIds)],
        'assegnatario' => pickUser($usersByRole, ['Seller', 'Seller Supervisor'], $fallbackUser),
        'dettagli'     => $faker->sentence(12),
        'stato'        => $faker->randomElement($quotationStatuses),
        'importo'      => $faker->numberBetween(1000, 80000),
        'affidabilita' => $faker->numberBetween(10, 100),
    ];
    $errors = $quotationService->validate($data);
    if (!empty($errors)) { echo "  ! Preventivo saltato: " . implode('; ', $errors) . "\n"; continue; }
    $quotationService->create($data, $actor);
}
echo "  \xE2\x9C\x93 {$n['quotations']} preventivi creati\n";

// -----------------------------------------------------------------
// 6) Progetti
// -----------------------------------------------------------------
$projectIds = [];
$projectsByClient = []; // client_id => [id progetto, ...]: le righe fattura usano solo i progetti del cliente
for ($i = 0; $i < $n['projects']; $i++) {
    $data = [
        'codice'        => 'PRJ' . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT) . '-' . strtoupper(substr($slug, 0, 4)),
        'nome'          => $faker->catchPhrase(),
        'client_id'     => $clientIds[array_rand($clientIds)],
        'tipologia'     => $faker->randomElement(['Sviluppo', 'Consulenza', 'Manutenzione', 'Supporto']),
        'stato'         => $faker->randomElement(['Aperto', 'Aperto', 'Chiuso']),
        'dettagli'      => $faker->paragraph(2),
        'data_apertura' => $faker->dateTimeBetween('-1 year', '-1 month')->format('Y-m-d'),
        'manager'       => pickUser($usersByRole, ['Project Manager'], $fallbackUser),
        'supervisor'    => pickUser($usersByRole, ['Project Supervisor'], $fallbackUser),
        'pmo'           => pickUser($usersByRole, ['Project Manager', 'Project Supervisor'], $fallbackUser),
        'tecnico'       => pickUser($usersByRole, ['Tech Leader'], $fallbackUser),
        'venditore'     => pickUser($usersByRole, ['Seller', 'Seller Supervisor'], $fallbackUser),
        'avanzamento'   => $faker->numberBetween(0, 100),
        'bc_ricavo'     => $faker->numberBetween(5000, 150000),
        'bc_costo'      => $faker->numberBetween(3000, 100000),
    ];
    $errors = $projectService->validate($data);
    if (!empty($errors)) { echo "  ! Progetto saltato: " . implode('; ', $errors) . "\n"; continue; }

    $project = $projectService->create($data, $actor);
    if ($project) {
        $projectIds[] = (int) $project['id'];
        $projectsByClient[(int) $data['client_id']][] = (int) $project['id'];
    }
}
echo "  \xE2\x9C\x93 " . count($projectIds) . " progetti creati\n";

if (empty($projectIds)) {
    echo "  ! Nessun progetto creato: salto task/issue.\n";
} else {
    // -----------------------------------------------------------------
    // 7) Task
    // -----------------------------------------------------------------
    $taskStatuses = ['Da fare', 'In corso', 'Completato'];
    $created = 0;
    for ($i = 0; $i < $n['tasks']; $i++) {
        $data = [
            'nome'         => $faker->sentence(4),
            'id_progetto'  => $projectIds[array_rand($projectIds)],
            'assegnatario' => pickUser($usersByRole, ['User', 'Tech Leader', 'Project Manager'], $fallbackUser),
            'dettagli'     => $faker->sentence(10),
            'stato'        => $faker->randomElement($taskStatuses),
            'data_inizio'  => $faker->dateTimeBetween('-6 months', 'now')->format('Y-m-d'),
            'data_fine'    => $faker->dateTimeBetween('now', '+2 months')->format('Y-m-d'),
            'avanzamento'  => $faker->numberBetween(0, 100),
        ];
        $errors = $taskService->validate($data);
        if (!empty($errors)) continue;
        if ($taskService->create($data, $actor)) $created++;
    }
    echo "  \xE2\x9C\x93 {$created} task creati\n";

    // -----------------------------------------------------------------
    // 8) Issue
    // -----------------------------------------------------------------
    $issueStatuses = ['Aperta', 'In corso', 'Chiusa'];
    $created = 0;
    for ($i = 0; $i < $n['issues']; $i++) {
        $data = [
            'nome'          => 'Bug: ' . $faker->sentence(5),
            'id_progetto'   => $projectIds[array_rand($projectIds)],
            'assegnatario'  => pickUser($usersByRole, ['User', 'Tech Leader', 'Project Manager'], $fallbackUser),
            'dettagli'      => $faker->paragraph(1),
            'stato'         => $faker->randomElement($issueStatuses),
            'data_scadenza' => $faker->dateTimeBetween('now', '+2 months')->format('Y-m-d'),
        ];
        $errors = $issueService->validate($data);
        if (!empty($errors)) continue;
        if ($issueService->create($data, $actor)) $created++;
    }
    echo "  \xE2\x9C\x93 {$created} issue create\n";
}

// -----------------------------------------------------------------
// 9) Fatture (verso i clienti della company — non SaaS: quelle sono
//    gestite dal ciclo automatico, vedi generate-saas-invoices)
// -----------------------------------------------------------------
$created = 0;
for ($i = 0; $i < $n['invoices']; $i++) {
    $dataEmissione = $faker->dateTimeBetween('-6 months', 'now');
    // Solo clienti con almeno un progetto: le righe fattura devono riferirsi a progetti del cliente
    if (empty($projectsByClient)) break;
    $invoiceClientId = array_rand($projectsByClient);
    $data = [
        'client_id'      => $invoiceClientId,
        'tipo_doc'       => 'TD01',
        'data_emissione' => $dataEmissione->format('Y-m-d'),
        'data_scadenza'  => (clone $dataEmissione)->modify('+30 days')->format('Y-m-d'),
        'cond_pagamento' => 'MP05',
        'descrizione'    => tx('Servizi professionali', 'Professional services'),
    ];
    $errors = $invoiceService->validate($data);
    if (!empty($errors)) { echo "  ! Fattura saltata: " . implode('; ', $errors) . "\n"; continue; }

    $invoice = $invoiceService->create($data, $actor);
    if (!$invoice) continue;

    $imponibile = $faker->numberBetween(500, 20000);
    $invoiceService->addRow((int) $invoice['id'], [
        'id_progetto'      => $projectsByClient[$invoiceClientId][array_rand($projectsByClient[$invoiceClientId])],
        'descrizione'      => tx('Attività di ', 'Activity: ') . $faker->bs(),
        'quantita'         => 1,
        'importo_unitario' => $imponibile,
        'aliquota_iva'     => 22,
        'imponibile'       => $imponibile,
        'imposta'          => round($imponibile * 0.22, 2),
        'sconto'           => 0,
    ], $actor);

    // Distribuisce le fatture lungo l'intera pipeline di stato (bozza ->
    // confermata -> inviata -> pagata, con annullamento occasionale) così
    // da avere dati di test per ogni stato, non solo bozza/confermata come
    // prima che esistessero anche 'inviata' e 'pagata' (vedi
    // InvoiceService::STATUS_TRANSITIONS per le transizioni ammesse).
    if ($faker->boolean(65)) {
        $invoiceService->changeStatus((int) $invoice['id'], 'confermata', $actor);

        if ($faker->boolean(15)) {
            $invoiceService->changeStatus((int) $invoice['id'], 'annullata', $actor);
        } elseif ($faker->boolean(70)) {
            $invoiceService->changeStatus((int) $invoice['id'], 'inviata', $actor);

            if ($faker->boolean(60)) {
                $invoiceService->changeStatus((int) $invoice['id'], 'pagata', $actor);
            }
        }
    }

    $created++;
}
echo "  \xE2\x9C\x93 {$created} fatture create\n";

echo "\nFatto. Company demo: '{$companyData['name']}' (id {$companyId}).\n";
echo "Login admin: {$companyData['reference_user']} / " . DEMO_PASSWORD . "\n";
echo "Tutti gli altri utenti generati hanno la stessa password: " . DEMO_PASSWORD . "\n";