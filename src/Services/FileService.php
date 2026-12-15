<?php

declare(strict_types=1);

namespace Geco\Services;

use MeekroDB;
use Psr\Log\LoggerInterface;

/**
 * Gestione dei file allegati (tabella `files`).
 *
 * Quando un record viene cancellato, i vari *Service::delete() si limitano a
 * marcare `files.deleted = 1` (vedi QuotationService, EmployeeService,
 * IssueService, ClientService, TimesheetService) ma NON toccano il disco: il
 * file fisico resta in data/upload finché non lo ripulisce cleanupOrphans(),
 * eseguito dal job cron `cleanup-orphan-files`.
 *
 * cleanupOrphans() fa due passaggi:
 *
 *  1) File già marcati deleted=1 ma ancora presenti su disco -> vengono
 *     rimossi dal filesystem. È il caso principale.
 *
 *  2) File NON marcati deleted il cui record collegato
 *     (reference/id_reference) non esiste più — rete di sicurezza per
 *     cancellazioni dirette a DB o bug futuri. Vengono marcati deleted=1 e
 *     il file fisico viene rimosso.
 *
 * Il record in tabella `files` non viene mai cancellato fisicamente
 * (DELETE), solo marcato deleted=1: si preserva così lo storico/audit.
 */
class FileService
{
    /**
     * reference (files.reference) => metadati necessari per validare e
     * autorizzare le operazioni su quel tipo di allegato:
     *   - table:      tabella con la entity collegata (per verificarne l'esistenza)
     *   - accessType: tipo da passare a AccessService::canAccessResource()
     *   - permission: permesso da passare a AccessService::canDo() per
     *                 caricare/eliminare un file (stesso permesso usato
     *                 dal relativo *Controller per la modifica del record)
     *
     * NB: 'project' usa accessType 'prj' (non 'project') e 'timesheet' usa
     * il permesso 'timesh-add' (non 'timesheet-edit') — sono le stesse
     * abbreviazioni già in uso in AccessService/TimesheetController, qui
     * replicate 1:1 per restare coerenti col resto dell'app.
     */
    private const REFERENCE_META = [
        'client'    => ['table' => 'client',    'accessType' => 'client',    'permission' => 'client-edit'],
        'project'   => ['table' => 'project',   'accessType' => 'prj',       'permission' => 'prj-edit'],
        'quotation' => ['table' => 'quotation', 'accessType' => 'quotation', 'permission' => 'quotation-edit'],
        'task'      => ['table' => 'task',      'accessType' => 'task',      'permission' => 'task-edit'],
        'issue'     => ['table' => 'issue',     'accessType' => 'issue',     'permission' => 'issue-edit'],
        'employee'  => ['table' => 'employee',  'accessType' => 'employee',  'permission' => 'employee-edit'],
        'timesheet' => ['table' => 'timesheet', 'accessType' => 'timesheet', 'permission' => 'timesheet-add'],
    ];

    private readonly string $uploadPath;
    private readonly int $maxUploadBytes;

    public function __construct(
        private readonly MeekroDB $db,
        private readonly LoggerInterface $logger,
        array $settings = [],
    ) {
        $this->uploadPath    = rtrim(str_replace('\\', '/', ($settings['storage']['upload_path'] ?? '') !== '' ? $settings['storage']['upload_path'] : (__DIR__ . '/../../data/upload')), '/');
        $this->maxUploadBytes = (int) ($settings['storage']['max_upload_mb'] ?? 25) * 1024 * 1024;
    }

    /**
     * True se 'reference' è uno dei tipi di entity supportati.
     */
    public function isValidReference(string $reference): bool
    {
        return isset(self::REFERENCE_META[$reference]);
    }

    /**
     * Metadati di autorizzazione (accessType/permission) per un reference,
     * usati dal FileController per i controlli di AccessService.
     */
    public function referenceMeta(string $reference): ?array
    {
        return self::REFERENCE_META[$reference] ?? null;
    }

    /**
     * True se il record collegato (reference/id_reference) esiste ancora.
     */
    public function parentExists(string $reference, int $idReference): bool
    {
        $meta = self::REFERENCE_META[$reference] ?? null;
        if ($meta === null) {
            return false;
        }
        $table = $meta['table'];
        return (int) $this->db->queryFirstField("SELECT COUNT(1) FROM {$table} WHERE id = %i", $idReference) > 0;
    }

    /**
     * Elenca i file attivi (non cancellati) per un reference/id_reference.
     */
    public function listFor(string $reference, int $idReference): array
    {
        return $this->db->query(
            "SELECT id, name, mimetype, icontype, dimension, upload_result, tms_ins
             FROM files WHERE reference = %s AND id_reference = %i AND deleted = 0
             ORDER BY tms_ins DESC",
            $reference, $idReference
        );
    }

    public function findById(int $fileId): ?array
    {
        return $this->db->queryFirstRow("SELECT * FROM files WHERE id = %i AND deleted = 0", $fileId) ?: null;
    }

    /**
     * Percorso assoluto su disco del file (per lo streaming in download).
     */
    public function pathFor(array $file): string
    {
        return $this->uploadPath . '/' . $file['ext_code'];
    }

    /**
     * Carica uno o più file (PSR-7 UploadedFileInterface) collegandoli a
     * reference/id_reference.
     *
     * Il chiamante (FileController) deve aver già verificato reference
     * valido, permessi e accesso alla risorsa — questo metodo assume che
     * l'input sia già autorizzato e si concentra solo sulla persistenza.
     *
     * @param \Psr\Http\Message\UploadedFileInterface[] $uploadedFiles
     * @return array{uploaded: array, errors: array}
     */
    public function upload(array $uploadedFiles, string $reference, int $idReference, array $user): array
    {
        $uploaded = [];
        $errors   = [];

        foreach ($uploadedFiles as $uploadedFile) {
            $originalName = $uploadedFile->getClientFilename() ?? 'file';

            if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
                $errors[] = "{$originalName}: " . $this->uploadErrorMessage($uploadedFile->getError());
                continue;
            }

            $size = $uploadedFile->getSize() ?? 0;
            if ($size > $this->maxUploadBytes) {
                $maxMb = (int) ($this->maxUploadBytes / 1024 / 1024);
                $errors[] = "{$originalName}: supera la dimensione massima consentita ({$maxMb} MB)";
                continue;
            }

            $rejection = $this->rejectionReason($uploadedFile, $originalName);
            if ($rejection !== null) {
                $this->logger->warning('upload-file: file rifiutato', ['usr_id' => $user['usr_id'], 'reason' => $rejection]);
                $errors[] = "{$originalName}: {$rejection}";
                continue;
            }

            $extCode = $this->generateExtCode();
            $mimetype = $uploadedFile->getClientMediaType() ?? 'application/octet-stream';
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            $icon = $this->detectIcon($mimetype, $extension);

            $this->db->insert('files', [
                'name'         => $originalName,
                'mimetype'     => $mimetype,
                'icontype'     => $icon,
                'dimension'    => $size,
                'reference'    => $reference,
                'id_reference' => $idReference,
                'ext_code'     => $extCode,
                'utente_ins'   => $user['usr_id'],
                'utente_upd'   => $user['usr_id'],
            ]);
            $fileId = $this->db->insertId();

            $uploadOk = false;
            try {
                if (!is_dir($this->uploadPath)) {
                    mkdir($this->uploadPath, 0775, true);
                }
                $uploadedFile->moveTo($this->uploadPath . '/' . $extCode);
                $uploadOk = true;
            } catch (\Throwable $e) {
                $this->logger->error('upload-file: moveTo fallito', ['file_id' => $fileId, 'error' => $e->getMessage()]);
                $errors[] = "{$originalName}: errore durante il salvataggio su disco";
            }

            $this->db->update('files', ['upload_result' => $uploadOk ? 1 : 0], 'id=%i', $fileId);

            if ($uploadOk) {
                $uploaded[] = $this->findById((int)$fileId);
            }
        }

        return ['uploaded' => $uploaded, 'errors' => $errors];
    }

    /**
     * Cancella (soft-delete) un allegato e rimuove subito il file fisico
     * (quando l'utente rimuove un allegato dalla UI).
     */
    public function delete(int $fileId, array $user): bool
    {
        $file = $this->findById($fileId);
        if ($file === null) {
            return false;
        }

        $this->db->update('files', [
            'deleted'    => 1,
            'utente_upd' => $user['usr_id'],
        ], 'id=%i', $fileId);

        if (!empty($file['ext_code'])) {
            $path = $this->pathFor($file);
            if (file_exists($path) && !@unlink($path)) {
                $this->logger->warning('delete-file: unlink fallito', ['file_id' => $fileId, 'path' => $path]);
            }
        }

        return true;
    }

    private function generateExtCode(): string
    {
        do {
            $extCode = bin2hex(random_bytes(25)); // 50 caratteri alfanumerici, come Minsc::generateRandomString(50,'nospecial')
            $exists  = (int) $this->db->queryFirstField('SELECT COUNT(1) FROM files WHERE ext_code = %s', $extCode);
        } while ($exists > 0);

        return $extCode;
    }

    /** Estensioni mai accettate (eseguibili e script lato server). */
    private const BLOCKED_EXTENSIONS = [
        'exe', 'dll', 'msi', 'scr', 'pif', 'com', 'bat', 'cmd', 'vbs', 'vbe', 'wsf', 'wsh', 'ps1', 'psm1',
        'hta', 'cpl', 'lnk', 'reg', 'jar', 'apk',
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
        'cgi', 'asp', 'aspx', 'jsp', 'htaccess', 'htpasswd',
    ];

    /** Rifiutate anche se compaiono prima dell'ultima estensione (es. "fattura.php.pdf"). Senza 'com': "www.sito.com.pdf" è lecito. */
    private const BLOCKED_INNER_EXTENSIONS = [
        'exe', 'dll', 'msi', 'scr', 'bat', 'cmd', 'vbs', 'ps1', 'hta', 'jar',
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'cgi', 'asp', 'aspx', 'jsp',
    ];

    /** Firme (magic bytes) che l'estensione dichiarata deve rispettare. */
    private const SIGNATURES = [
        'pdf'  => ['%PDF-'],
        'png'  => ["\x89PNG\r\n\x1a\n"],
        'jpg'  => ["\xFF\xD8\xFF"],
        'jpeg' => ["\xFF\xD8\xFF"],
        'gif'  => ['GIF87a', 'GIF89a'],
        'docx' => ["PK\x03\x04"],
        'xlsx' => ["PK\x03\x04"],
        'pptx' => ["PK\x03\x04"],
        'zip'  => ["PK\x03\x04", "PK\x05\x06"],
    ];

    /**
     * Controlli sul contenuto di un upload (prima di salvarlo). Ritorna il motivo
     * del rifiuto in italiano, oppure null se il file è accettabile.
     * I file restano comunque fuori dalla cartella web e scaricabili solo come
     * "attachment": questi controlli proteggono chi li scarica e li apre.
     */
    private function rejectionReason(\Psr\Http\Message\UploadedFileInterface $file, string $originalName): ?string
    {
        $parts = array_map('strtolower', explode('.', basename(str_replace('\\', '/', $originalName))));
        $ext   = count($parts) > 1 ? end($parts) : '';
        $inner = count($parts) > 2 ? array_slice($parts, 1, -1) : [];

        if (in_array($ext, self::BLOCKED_EXTENSIONS, true) || array_intersect($inner, self::BLOCKED_INNER_EXTENSIONS) !== []) {
            return 'tipo di file non consentito';
        }

        $stream = $file->getStream();
        $stream->rewind();
        $head = $stream->read(1024);
        $stream->rewind();

        // Eseguibili Windows (MZ), Linux (ELF), macOS (Mach-O) riconosciuti dal contenuto,
        // qualunque estensione abbiano.
        if (str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF")
            || in_array(substr($head, 0, 4), ["\xCF\xFA\xED\xFE", "\xCE\xFA\xED\xFE", "\xFE\xED\xFA\xCF", "\xFE\xED\xFA\xCE", "\xCA\xFE\xBA\xBE"], true)) {
            return 'tipo di file non consentito';
        }

        if (isset(self::SIGNATURES[$ext])) {
            $ok = false;
            foreach (self::SIGNATURES[$ext] as $sig) {
                // il PDF può avere qualche byte prima dell'intestazione
                $ok = $ext === 'pdf' ? str_contains($head, $sig) : str_starts_with($head, $sig);
                if ($ok) { break; }
            }
            if (!$ok) {
                return "il contenuto non corrisponde all'estensione .{$ext}";
            }
        }

        return null;
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'file troppo grande',
            UPLOAD_ERR_PARTIAL                        => 'caricamento interrotto',
            UPLOAD_ERR_NO_FILE                        => 'nessun file inviato',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'errore del server durante il caricamento',
            default                                    => 'errore sconosciuto durante il caricamento',
        };
    }

    /** Sceglie l'icona (nome file-*) in base a MIME type ed estensione. */
    private function detectIcon(string $mimetype, string $extension): string
    {
        $icon = match (true) {
            str_contains($mimetype, 'image')                                  => 'file-image',
            str_contains($mimetype, 'video')                                  => 'file-video',
            str_contains($mimetype, 'audio')                                  => 'file-audio',
            str_contains($mimetype, 'word')                                   => 'file-word',
            str_contains($mimetype, 'spreadsheet') || str_contains($mimetype, 'excel') => 'file-excel',
            str_contains($mimetype, 'zip')                                    => 'file-zipper',
            str_contains($mimetype, 'presentation') || str_contains($mimetype, 'powerpoint') => 'file-powerpoint',
            str_contains($mimetype, 'text')                                   => 'file-lines',
            str_contains($mimetype, 'pdf')                                    => 'file-pdf',
            default                                                           => 'file',
        };

        if ($extension === 'p7m') {
            $icon = 'file-signature';
        } elseif (in_array($extension, ['js', 'php', 'json', 'html'], true)) {
            $icon = 'file-code';
        }

        return $icon;
    }

    /**
     * Esegue la pulizia completa. Ritorna un riepilogo utilizzabile sia per
     * il log dello script cron sia per un'eventuale risposta API.
     */
    public function cleanupOrphans(): array
    {
        $stats = [
            'disk_files_removed'   => 0,
            'newly_marked_deleted' => 0,
            'already_missing'      => 0,
            'unknown_reference'    => 0,
            'errors'               => [],
        ];

        // -----------------------------------------------------------
        // 1) File già deleted=1 ma ancora presenti su disco
        // -----------------------------------------------------------
        $deletedFiles = $this->db->query(
            "SELECT id, ext_code, name FROM files WHERE deleted = 1 AND upload_result = 1 AND ext_code IS NOT NULL AND ext_code <> ''"
        );

        foreach ($deletedFiles as $file) {
            $path = $this->uploadPath . '/' . $file['ext_code'];

            if (!file_exists($path)) {
                $stats['already_missing']++;
                continue;
            }

            if (@unlink($path)) {
                $stats['disk_files_removed']++;
            } else {
                $stats['errors'][] = "Impossibile rimuovere {$path} (file id {$file['id']}, {$file['name']})";
                $this->logger->warning('cleanup-orphan-files: unlink fallito', ['file_id' => $file['id'], 'path' => $path]);
            }
        }

        // -----------------------------------------------------------
        // 2) File non marcati deleted il cui record collegato non esiste più
        // -----------------------------------------------------------
        $activeFiles = $this->db->query(
            "SELECT id, reference, id_reference, ext_code, name FROM files WHERE deleted <> 1"
        );

        foreach ($activeFiles as $file) {
            $reference = $file['reference'];

            if (!isset(self::REFERENCE_META[$reference])) {
                $stats['unknown_reference']++;
                $this->logger->warning('cleanup-orphan-files: reference sconosciuto', [
                    'file_id'   => $file['id'],
                    'reference' => $reference,
                ]);
                continue;
            }

            if ($this->parentExists($reference, (int) $file['id_reference'])) {
                continue;
            }

            $this->db->update('files', [
                'deleted'    => 1,
                'utente_upd' => 'cleanup-orphan-files',
            ], 'id=%i', $file['id']);
            $stats['newly_marked_deleted']++;

            if (!empty($file['ext_code'])) {
                $path = $this->uploadPath . '/' . $file['ext_code'];
                if (file_exists($path)) {
                    if (@unlink($path)) {
                        $stats['disk_files_removed']++;
                    } else {
                        $stats['errors'][] = "Impossibile rimuovere {$path} (file id {$file['id']}, {$file['name']})";
                        $this->logger->warning('cleanup-orphan-files: unlink fallito', ['file_id' => $file['id'], 'path' => $path]);
                    }
                }
            }
        }

        return $stats;
    }
}
