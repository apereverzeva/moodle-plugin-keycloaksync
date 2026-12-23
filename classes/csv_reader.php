<?php
// This file is part of Moodle - http://moodle.org/

namespace local_keycloaksync;

defined('MOODLE_INTERNAL') || die();

class csv_reader {
    /**
     * @return \Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $delimiter = ';'): \Generator {
        if (!is_readable($path)) {
            throw new \coding_exception('CSV file is not readable: ' . $path);
        }

        $handle = fopen($path, 'rb');
        if (!$handle) {
            throw new \coding_exception('Could not open CSV file: ' . $path);
        }

        try {
            $headers = null;
            $line = 0;
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $line++;
                if ($line === 1 && isset($row[0])) {
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
                }

                if ($headers === null) {
                    $headers = array_map(static fn($value) => trim((string)$value), $row);
                    continue;
                }

                if ($row === [null] || $row === false) {
                    continue;
                }

                $item = [];
                foreach ($headers as $index => $header) {
                    if ($header === '') {
                        continue;
                    }
                    $item[$header] = trim((string)($row[$index] ?? ''));
                }
                yield $line => $item;
            }
        } finally {
            fclose($handle);
        }
    }
}
