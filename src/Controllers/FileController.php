<?php

declare(strict_types=1);

namespace Geco\Controllers;

use Geco\Services\AccessService;
use Geco\Services\FileService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Allegati generici (upload, elenco, download, eliminazione).
 *
 * Tutte le route sono sotto /api/files ed espongono un'unica interfaccia
 * riusabile da qualsiasi modulo (client, project, quotation, task, issue,
 * employee, timesheet): il modulo di appartenenza è indicato dai parametri
 * `reference` e `id_reference`.
 */
class FileController extends BaseController
{
    public function __construct(
        private readonly FileService $fileService,
        private readonly AccessService $accessService,
    ) {}

    // GET /api/files?reference=client&id_reference=12
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user      = $this->currentUser($request);
        $reference = (string) $this->queryParam($request, 'reference', '');
        $idRef     = (int) $this->queryParam($request, 'id_reference', 0);

        $check = $this->checkAccess($user, $reference, $idRef, requireEdit: false);
        if ($check !== null) {
            return $check($response);
        }

        return $this->ok($response, $this->fileService->listFor($reference, $idRef));
    }

    // POST /api/files  (multipart/form-data: reference, id_reference, files[])
    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->currentUser($request);
        $body = $request->getParsedBody() ?? [];

        $reference = (string) ($body['reference'] ?? '');
        $idRef     = (int) ($body['id_reference'] ?? 0);

        $check = $this->checkAccess($user, $reference, $idRef, requireEdit: true);
        if ($check !== null) {
            return $check($response);
        }

        $uploadedFiles = $this->extractUploadedFiles($request);
        if (empty($uploadedFiles)) {
            return $this->badRequest($response, 'Nessun file inviato (campo "files")');
        }

        $result = $this->fileService->upload($uploadedFiles, $reference, $idRef, $user);

        if (empty($result['uploaded']) && !empty($result['errors'])) {
            return $this->badRequest($response, 'Caricamento non riuscito', $result['errors']);
        }

        return $this->created($response, $result);
    }

    // GET /api/files/{id}/download
    public function download(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        $file = $this->fileService->findById($id);
        if ($file === null) {
            return $this->notFound($response, 'File non trovato');
        }

        $check = $this->checkAccess($user, $file['reference'], (int) $file['id_reference'], requireEdit: false);
        if ($check !== null) {
            return $check($response);
        }

        $path = $this->fileService->pathFor($file);
        if (!file_exists($path)) {
            return $this->notFound($response, 'File non presente sul disco');
        }

        $stream = fopen($path, 'rb');
        $body   = (new \Slim\Psr7\Factory\StreamFactory())->createStreamFromResource($stream);

        // Nome file "sicuro" per l'header: via caratteri di controllo, virgolette e backslash.
        $safeName = preg_replace('/[\x00-\x1F\x7F"\\\\]/u', '_', (string) $file['name']) ?: 'download';

        return $response
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($safeName))
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('Cache-Control', 'no-cache, must-revalidate')
            ->withBody($body);
    }

    // DELETE /api/files/{id}
    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->currentUser($request);
        $id   = (int) $args['id'];

        $file = $this->fileService->findById($id);
        if ($file === null) {
            return $this->notFound($response, 'File non trovato');
        }

        $check = $this->checkAccess($user, $file['reference'], (int) $file['id_reference'], requireEdit: true);
        if ($check !== null) {
            return $check($response);
        }

        $this->fileService->delete($id, $user);
        return $this->noContent($response);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Valida reference/id_reference e verifica permessi + accesso alla
     * risorsa collegata. Ritorna null se tutto ok, altrimenti una closure
     * che produce la risposta di errore da restituire.
     */
    private function checkAccess(array $user, string $reference, int $idReference, bool $requireEdit): ?\Closure
    {
        if ($idReference <= 0 || !$this->fileService->isValidReference($reference)) {
            return fn(ResponseInterface $r) => $this->badRequest($r, 'reference/id_reference non validi');
        }

        $meta = $this->fileService->referenceMeta($reference);

        if ($requireEdit && !$this->accessService->canDo($user, $meta['permission'])) {
            return fn(ResponseInterface $r) => $this->forbidden($r);
        }

        if (!$this->accessService->canAccessResource($user, $idReference, $meta['accessType'])) {
            return fn(ResponseInterface $r) => $this->forbidden($r);
        }

        return null;
    }

    /**
     * Normalizza gli UploadedFileInterface ricevuti in un array piatto,
     * accettando sia il campo singolo "file" sia quello multiplo "files[]".
     *
     * @return \Psr\Http\Message\UploadedFileInterface[]
     */
    private function extractUploadedFiles(ServerRequestInterface $request): array
    {
        $all = $request->getUploadedFiles();
        $flat = [];

        foreach (['files', 'file'] as $key) {
            if (!isset($all[$key])) {
                continue;
            }
            $value = $all[$key];
            if (is_array($value)) {
                foreach ($value as $f) {
                    if ($f->getError() !== UPLOAD_ERR_NO_FILE) {
                        $flat[] = $f;
                    }
                }
            } elseif ($value->getError() !== UPLOAD_ERR_NO_FILE) {
                $flat[] = $value;
            }
        }

        return $flat;
    }
}
