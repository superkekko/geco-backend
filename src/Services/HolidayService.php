<?php

declare(strict_types=1);

namespace Geco\Services;

use DateTime;

/**
 * Verifica se una data è festiva usando l'API date.nager.at.
 * I risultati vengono memoizzati in file per anno+paese,
 * con TTL di 30 giorni per evitare chiamate ripetute.
 */
class HolidayService
{
    private array $cache = [];
    private string $cacheDir;

    public function __construct(string $cacheDir = '')
    {
        $this->cacheDir = $cacheDir ?: __DIR__ . '/../../var/cache/holidays';
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }
    }

    public function isHoliday(DateTime $date, string $countryCode = 'IT'): int
    {
        $year      = (int) $date->format('Y');
        $dateStr   = $date->format('Y-m-d');
        $dayOfWeek = (int) $date->format('N'); // 6=Sat, 7=Sun

        // Weekend = sempre festivo
        if ($dayOfWeek >= 6) {
            return 1;
        }

        $holidays = $this->getHolidaysForYear($year, $countryCode);

        return in_array($dateStr, $holidays, true) ? 1 : 0;
    }

    /**
     * `user.sede` è testo libero (es. "Trento (IT)"): lo riduce a un codice
     * paese ISO a 2 lettere. Il valore finisce in un URL e in un nome di file
     * di cache, quindi non deve mai contenere altro (path traversal / SSRF).
     */
    private function normalizeCountry(string $sede): string
    {
        $sede = trim($sede);
        if (preg_match('/\(([A-Za-z]{2})\)\s*$/', $sede, $m) || preg_match('/^([A-Za-z]{2})$/', $sede, $m)) {
            return strtoupper($m[1]);
        }
        return 'IT';
    }

    private function getHolidaysForYear(int $year, string $countryCode): array
    {
        $countryCode = $this->normalizeCountry($countryCode);
        $cacheKey = "{$countryCode}_{$year}";

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $cacheFile = "{$this->cacheDir}/{$cacheKey}.json";

        // Usa cache su file se recente (30 giorni)
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 86400 * 30) {
            $data = json_decode(file_get_contents($cacheFile), true);
            if (is_array($data)) {
                $this->cache[$cacheKey] = $data;
                return $data;
            }
        }

        // Recupera dall'API esterna
        $holidays = $this->fetchFromApi($year, $countryCode);

        // Un esito vuoto è quasi sempre un errore di rete: non lo salviamo su
        // disco per 30 giorni (resterebbero "nessun festivo" fino a scadenza).
        if (!empty($holidays)) {
            file_put_contents($cacheFile, json_encode($holidays), LOCK_EX);
        }
        $this->cache[$cacheKey] = $holidays;

        return $holidays;
    }

    private function fetchFromApi(int $year, string $countryCode): array
    {
        $url = "https://date.nager.at/api/v3/PublicHolidays/{$year}/{$countryCode}";

        $ctx  = stream_context_create(['http' => ['timeout' => 5]]);
        $body = @file_get_contents($url, false, $ctx);

        if (!$body) {
            return [];
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            return [];
        }

        return array_column($data, 'date');
    }
}
