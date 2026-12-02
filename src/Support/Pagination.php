<?php

declare(strict_types=1);

namespace Geco\Support;

/**
 * Helper condiviso per la paginazione lato server degli elenchi.
 *
 * Query string supportata da tutti gli endpoint GET /api/{resource}:
 *  - page      numero pagina, 1-based (default 1)
 *  - per_page  righe per pagina (default 25, max 200)
 *  - q         ricerca libera (opzionale, gestita dal singolo Service
 *              sulle colonne testuali rilevanti per quella risorsa)
 */
final class Pagination
{
    public const DEFAULT_PER_PAGE = 25;
    public const MAX_PER_PAGE     = 200;

    /**
     * @return array{0:int,1:int,2:int} [page, perPage, offset]
     *
     * perPage = 0 è un valore sentinella che significa "nessun limite"
     * (richiesto passando per_page=all) — usato dalle select dei form che
     * devono vedere l'elenco completo, non solo una pagina.
     */
    public static function parse(array $filters, int $defaultPerPage = self::DEFAULT_PER_PAGE): array
    {
        if (($filters['per_page'] ?? null) === 'all') {
            return [1, 0, 0];
        }

        $page    = max(1, (int) ($filters['page'] ?? 1));
        $perPage = (int) ($filters['per_page'] ?? $defaultPerPage);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage ?: $defaultPerPage));
        $offset  = ($page - 1) * $perPage;

        return [$page, $perPage, $offset];
    }

    /**
     * Frammento SQL "LIMIT %i, %i" da appendere alla query, vuoto se
     * perPage è 0 (nessun limite, vedi parse()).
     */
    public static function limitClause(int $perPage): string
    {
        return $perPage > 0 ? 'LIMIT %i, %i' : '';
    }

    /**
     * Parametri da appendere a ...$params insieme a limitClause().
     * @return array{0?:int,1?:int}
     */
    public static function limitParams(int $offset, int $perPage): array
    {
        return $perPage > 0 ? [$offset, $perPage] : [];
    }

    public static function meta(int $page, int $perPage, int $total): array
    {
        if ($perPage === 0) {
            return ['page' => 1, 'per_page' => $total, 'total' => $total, 'total_pages' => 1];
        }

        return [
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => (int) ceil($total / $perPage),
        ];
    }

    /**
     * Struttura vuota, usata quando l'utente non ha accesso a nessuna riga
     * (mantiene la stessa forma { data, meta } della risposta paginata normale).
     */
    public static function empty(array $filters, int $defaultPerPage = self::DEFAULT_PER_PAGE): array
    {
        [$page, $perPage] = self::parse($filters, $defaultPerPage);

        return ['data' => [], 'meta' => self::meta($page, $perPage, 0)];
    }
}
