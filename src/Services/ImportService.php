<?php

declare(strict_types=1);

namespace Geco\Services;

/**
 * Import massivo dati da JSON.
 *
 * Copre solo "utenti". Se in futuro serve importare anche altri moduli, si
 * aggiunge un metodo `importX()` qui seguendo lo stesso schema.
 *
 * La validazione non si ferma alla prima riga non valida: vengono raccolti
 * TUTTI gli errori in un solo passaggio, così chi importa vede subito l'intero
 * elenco di correzioni da fare.
 */
class ImportService
{
    public const MAX_ROWS = 1000;

    public function __construct(
        private readonly UserService $userService,
    ) {}

    /**
     * @param array $rows righe nel formato di export (login_id, name, email, group, ...)
     * @return array{imported: int, errors: array<int, array{row: int, message: string}>}
     */
    public function importUsers(array $rows, array $currentUser): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new \InvalidArgumentException('Massimo ' . self::MAX_ROWS . ' righe per singolo import');
        }

        $imported = 0;
        $errors = [];

        foreach ($rows as $index => $row) {
            $rowErrors = $this->validateUserRow($row);
            if (!empty($rowErrors)) {
                $errors[] = ['row' => $index + 1, 'message' => implode('; ', $rowErrors)];
                continue;
            }

            $payload = [
                'usr_id'   => $row['login_id'],
                'name'     => $row['name'],
                'email'    => $row['email'],
                'gruppo'   => $row['group'],
                'scheduler'=> $row['scheduler']     ?? null,
                'sede'     => $row['workplace']     ?? null,
                'costo'    => $row['daily_cost']    ?? null,
                'ore_lav'  => $row['working_hours'],
            ];

            $result = $this->userService->create($payload, $currentUser);

            if ($result['success']) {
                $imported++;
            } else {
                $errors[] = ['row' => $index + 1, 'message' => $result['message']];
            }
        }

        return ['imported' => $imported, 'errors' => $errors];
    }

    /**
     * Campi obbligatori: login_id, name, email, group, working_hours;
     * scheduler, workplace, daily_cost opzionali; nessun campo extra ammesso.
     */
    private function validateUserRow(array $row): array
    {
        $errors = [];
        $allowedKeys = ['login_id', 'name', 'email', 'group', 'scheduler', 'workplace', 'daily_cost', 'working_hours'];

        foreach (array_keys($row) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                $errors[] = "Campo non ammesso: '{$key}'";
            }
        }

        foreach (['login_id', 'name', 'email', 'group'] as $required) {
            if (empty($row[$required]) || !is_string($row[$required])) {
                $errors[] = "Campo obbligatorio mancante o non valido: '{$required}'";
            }
        }

        if (!isset($row['email']) || !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = "Email non valida";
        }

        if (!isset($row['working_hours']) || !is_int($row['working_hours'])) {
            $errors[] = "'working_hours' è obbligatorio e deve essere un numero intero";
        } elseif ($row['working_hours'] > 8) {
            $errors[] = "'working_hours' non può superare 8";
        }

        if (isset($row['daily_cost']) && !is_numeric($row['daily_cost'])) {
            $errors[] = "'daily_cost' deve essere un numero";
        }

        return $errors;
    }
}
