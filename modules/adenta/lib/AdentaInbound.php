<?php
declare(strict_types=1);

/**
 * Official Adenta integration module: the desktop program calls this hook.
 * Success body contains the word Success so the clinic keyword check can pass.
 */
final class AdentaInbound
{
    public static function assertKey(): void
    {
        $expected = AdentaConfig::integrationKey();
        $got = trim((string)($_SERVER['HTTP_X_ADENTA_HOOK_TOKEN'] ?? $_GET['token'] ?? $_POST['token'] ?? ''));
        if ($expected === '') {
            if (AdentaConfig::isStub()) {
                return;
            }
            self::fail(503, 'hook token not configured');
        }
        if ($got === '' || !hash_equals($expected, $got)) {
            self::fail(401, 'unauthorized');
        }
    }

    public static function ok(): void
    {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Success';
        exit;
    }

    public static function fail(int $code, string $message): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
        exit;
    }

    /** @return array<string,mixed> */
    public static function readEvent(): array
    {
        $src = array_merge($_GET, $_POST);
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '') {
            $src = self::mergeText($src, $raw);
        }
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file((string)$_FILES['file']['tmp_name'])) {
            $file = (string)file_get_contents((string)$_FILES['file']['tmp_name']);
            $src['file_text'] = $file;
            $src = self::mergeText($src, $file);
        }

        $journal = strtolower(trim((string)($src['journal'] ?? $src['j'] ?? '')));
        $action = (int)($src['action'] ?? 0);
        if ($journal === '' || $action < 1) {
            self::fail(400, 'journal and action required');
        }
        if (!in_array($journal, ['patients', 'visits', 'payments'], true)) {
            self::fail(400, 'unknown journal');
        }

        $event = [
            'journal' => $journal,
            'action' => $action,
            'id' => '',
            'name' => '',
            'phone' => '',
            'doctor' => '',
            'date' => '',
            'amount' => 0.0,
            'total' => 0.0,
            'patient_id' => '',
            'deleted' => $action === 3,
        ];

        if ($journal === 'patients') {
            $event['name'] = trim((string)($src['p1'] ?? $src['name'] ?? $src['fio'] ?? ''));
            $event['phone'] = trim((string)($src['p2'] ?? $src['phone'] ?? ''));
            $event['id'] = trim((string)($src['id'] ?? $src['p3'] ?? ''));
            if ($event['id'] === '') {
                $event['id'] = self::fallbackId($event['phone'], $event['name']);
            }
        } elseif ($journal === 'visits') {
            $event['id'] = trim((string)($src['p1'] ?? $src['id'] ?? $src['visit_id'] ?? ''));
            $event['date'] = trim((string)($src['p2'] ?? $src['date'] ?? ''));
            $event['total'] = (float)($src['p3'] ?? $src['total'] ?? 0);
            $event['doctor'] = trim((string)($src['p4'] ?? $src['doctor'] ?? ''));
            $event['name'] = trim((string)($src['p5'] ?? $src['name'] ?? ''));
            $event['phone'] = trim((string)($src['p6'] ?? $src['phone'] ?? ''));
            $event['patient_id'] = trim((string)($src['patient_id'] ?? ''));
            if ($event['patient_id'] === '') {
                $event['patient_id'] = self::fallbackId($event['phone'], $event['name']);
            }
            if ($event['id'] === '') {
                self::fail(400, 'visit id required');
            }
        } else {
            $event['date'] = trim((string)($src['p1'] ?? $src['date'] ?? ''));
            $event['amount'] = (float)($src['p2'] ?? $src['amount'] ?? $src['sum'] ?? 0);
            $event['name'] = trim((string)($src['p5'] ?? $src['name'] ?? ''));
            $event['phone'] = trim((string)($src['phone'] ?? $src['p6'] ?? ''));
            $event['patient_id'] = trim((string)($src['patient_id'] ?? ''));
            $event['id'] = trim((string)($src['id'] ?? $src['p7'] ?? ''));
            if ($event['patient_id'] === '' && ($event['phone'] !== '' || $event['name'] !== '')) {
                $event['patient_id'] = self::fallbackId($event['phone'], $event['name']);
            }
            if ($event['id'] === '') {
                $event['id'] = ($event['date'] !== '' ? $event['date'] : date('Y-m-d')) . ':' . $event['amount'] . ':' . $event['patient_id'];
            }
        }

        return $event;
    }

    /**
     * Merge JSON, query-string, or vendor FILE labels into the request map.
     *
     * @param array<string,mixed> $src
     * @return array<string,mixed>
     */
    private static function mergeText(array $src, string $raw): array
    {
        $trim = ltrim($raw);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded + $src;
            }
        }
        if (str_contains($raw, '=') && !str_contains($raw, "\n")) {
            $parsed = [];
            parse_str($raw, $parsed);
            if ($parsed !== []) {
                return $parsed + $src;
            }
        }
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(p[1-7]|journal|action|id|token|name|phone|date|doctor)\s*=\s*(.*)$/i', $line, $m)) {
                $key = strtolower($m[1]);
                if (!isset($src[$key]) || trim((string)$src[$key]) === '') {
                    $src[$key] = trim($m[2]);
                }
                continue;
            }
            $pair = explode(':', $line, 2);
            if (count($pair) !== 2) {
                continue;
            }
            $label = mb_strtolower(trim($pair[0]));
            $value = trim($pair[1]);
            if ($value === '') {
                continue;
            }
            $map = [
                'номер приема' => 'p1',
                '№ приема' => 'p1',
                'прием.№' => 'p1',
                'дата приема' => 'p2',
                'прием.дата' => 'p2',
                'стоимость приема' => 'p3',
                'итого' => 'p3',
                'прием.итог' => 'p3',
                'врач в приеме' => 'p4',
                'врач' => 'p4',
                'прием.врач' => 'p4',
                'фио пациента' => 'p5',
                'пациент фио' => 'p5',
                'пациент.фио' => 'p5',
                'телефон пациента' => 'p6',
                'пациент.телмоб' => 'p6',
                'дата платежа' => 'p1',
                'ордер.дата' => 'p1',
                'сумма платежа' => 'p2',
                'ордер.сумма' => 'p2',
                'пациент' => 'p5',
            ];
            if (isset($map[$label])) {
                $key = $map[$label];
                if (!isset($src[$key]) || trim((string)$src[$key]) === '') {
                    $src[$key] = $value;
                }
            }
        }
        return $src;
    }

    private static function fallbackId(string $phone, string $name): string
    {
        $seed = trim($phone . '|' . $name);
        return $seed !== '|' ? substr(sha1($seed), 0, 16) : '';
    }
}
