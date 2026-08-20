<?php

namespace App\Services\Bulk;

use App\Services\Normalization\DomainNormalizer;
use App\Services\Normalization\NormalizationResult;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Turns pasted text or an uploaded spreadsheet into unique valid domains.
 * Cap and dedupe happen here so the HTTP layer never enqueues unbounded work.
 */
final class BulkDomainParser
{
    public const MAX_DOMAINS = 500;

    public function __construct(
        private readonly DomainNormalizer $normalizer = new DomainNormalizer,
    ) {
    }

    /**
     * @return array{
     *   valid: list<array{raw: string, domain: string}>,
     *   invalid: list<array{raw: string, reason: string}>,
     *   duplicates: list<string>,
     *   over_cap: bool
     * }
     */
    public function parsePaste(string $text): array
    {
        $parts = preg_split('/[\r\n,;]+/', $text) ?: [];

        return $this->collect(array_map('trim', $parts));
    }

    /**
     * @return array{
     *   valid: list<array{raw: string, domain: string}>,
     *   invalid: list<array{raw: string, reason: string}>,
     *   duplicates: list<string>,
     *   over_cap: bool
     * }
     */
    public function parseFile(string $path, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        $raws = match ($extension) {
            'csv', 'txt' => $this->readCsv($path),
            'xlsx', 'xls' => $this->readSpreadsheet($path),
            default => throw new RuntimeException('unsupported_file_type'),
        };

        return $this->collect($raws);
    }

    /**
     * @param  list<string>  $raws
     * @return array{
     *   valid: list<array{raw: string, domain: string}>,
     *   invalid: list<array{raw: string, reason: string}>,
     *   duplicates: list<string>,
     *   over_cap: bool
     * }
     */
    private function collect(array $raws): array
    {
        $valid = [];
        $invalid = [];
        $duplicates = [];
        $seen = [];
        $overCap = false;

        foreach ($raws as $raw) {
            $raw = trim((string) $raw);
            if ($raw === '' || $this->isHeaderRow($raw)) {
                continue;
            }

            if (count($valid) >= self::MAX_DOMAINS) {
                $overCap = true;
                break;
            }

            $result = $this->normalizer->normalize($raw);

            if (! $result->success) {
                $invalid[] = [
                    'raw' => $raw,
                    'reason' => $result->errorReason ?? 'invalid',
                ];
                continue;
            }

            /** @var NormalizationResult $result */
            $domain = $result->domain;
            if (isset($seen[$domain])) {
                $duplicates[] = $domain;
                continue;
            }

            $seen[$domain] = true;
            $valid[] = ['raw' => $raw, 'domain' => $domain];
        }

        return [
            'valid' => $valid,
            'invalid' => $invalid,
            'duplicates' => array_values(array_unique($duplicates)),
            'over_cap' => $overCap,
        ];
    }

    /**
     * @return list<string>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('unreadable_file');
        }

        $rows = [];
        $domainColumn = 0;
        $isFirst = true;

        while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if ($data === [null] || $data === false) {
                continue;
            }

            if ($isFirst) {
                $isFirst = false;
                $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $data);
                $idx = array_search('domain', $headers, true);
                if ($idx !== false) {
                    $domainColumn = (int) $idx;
                    continue;
                }
            }

            $rows[] = (string) ($data[$domainColumn] ?? '');
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function readSpreadsheet(string $path): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);

        if ($rows === []) {
            return [];
        }

        $domainColumn = 0;
        $first = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0] ?? []);
        $idx = array_search('domain', $first, true);
        if ($idx !== false) {
            $domainColumn = (int) $idx;
            array_shift($rows);
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = (string) ($row[$domainColumn] ?? '');
        }

        return $out;
    }

    private function isHeaderRow(string $raw): bool
    {
        return strcasecmp($raw, 'domain') === 0;
    }
}
