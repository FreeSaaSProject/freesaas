<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Каскады отправки.
 *  - wait   — наша цепочка: шлём в канал шага, ждём «доставлено» или «прочитано» N минут (или ответа клиента),
 *             не дождались или ошибка — следующий шаг. Последним шагом может быть SMS через модуль SMSGateway24.
 *  - wahelp — одна отправка каскадом самого Wahelp: он выбирает первый канал, где клиент есть, без ожидания.
 * Каждый запуск пишет журнал шагов (base_cascades_log).
 */
final class CascadeRunner
{
    public const SMS = 'sms';
    /** Шагов в цепочке — не больше. */
    public const MAX_STEPS = 8;
    /** Ожидание на шаге — не больше суток. */
    public const MAX_WAIT = 1440;
    /** Имена каскадов Wahelp, которые можно выбрать (API: cascade_name). */
    public const WAHELP_NAMES = ['', 'crm', 'notifications'];

    public static function ready(): bool
    {
        return Database::tableExists('base_cascades_runs');
    }

    // ——— Каскады ———

    /** @return list<array<string,mixed>> */
    public static function all(bool $enabledOnly = false): array
    {
        if (!self::ready()) {
            return [];
        }
        $sql = 'SELECT * FROM base_cascades_definitions' . ($enabledOnly ? ' WHERE enabled = 1' : '') . ' ORDER BY name ASC, id ASC';
        return Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::ready()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_cascades_definitions WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return list<array{ch:int|string,wait:int,until:string}> */
    public static function steps(array $row): array
    {
        $raw = json_decode((string)($row['steps'] ?? ''), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $s) {
            if (!is_array($s)) {
                continue;
            }
            $ch = ($s['ch'] ?? '') === self::SMS ? self::SMS : (int)($s['ch'] ?? 0);
            if ($ch === 0) {
                continue;
            }
            $out[] = [
                'ch' => $ch,
                'wait' => max(0, min(self::MAX_WAIT, (int)($s['wait'] ?? 0))),
                'until' => ($s['until'] ?? '') === 'seen' ? 'seen' : 'delivered',
            ];
        }
        return $out;
    }

    /**
     * Модуль SMSGateway24 включён и настроен (есть токен и устройство).
     */
    public static function smsAvailable(): bool
    {
        if (!class_exists('Sms24Service', false) || !method_exists('Sms24Service', 'send')) {
            return false;
        }
        return !class_exists('Sms24Config', false) || !method_exists('Sms24Config', 'configured') || Sms24Config::configured();
    }

    /** Состояние SMS из модуля SMSGateway24: queued|wait|sent|delivered|failed|error или ''. */
    public static function smsState(int $smsId): string
    {
        if ($smsId < 1 || !Database::tableExists('base_sms24_messages')) {
            return '';
        }
        $st = Database::pdo()->prepare('SELECT state FROM base_sms24_messages WHERE id = ? LIMIT 1');
        $st->execute([$smsId]);
        return (string)$st->fetchColumn();
    }

    /**
     * Сохранить каскад.
     * @param list<array<string,mixed>> $steps
     */
    public static function save(int $id, string $name, string $mode, array $steps, string $wahelpName, bool $enabled, int $userId): int
    {
        $name = mb_substr(trim($name), 0, 255);
        if ($name === '') {
            throw new InvalidArgumentException(t('cascades.cas.err.name'));
        }
        $mode = $mode === 'wahelp' ? 'wahelp' : 'wait';
        $wahelpName = in_array($wahelpName, self::WAHELP_NAMES, true) ? $wahelpName : '';
        $clean = [];
        $channels = WahelpStore::channelMap();
        foreach ($steps as $s) {
            $ch = (string)($s['ch'] ?? '');
            if ($ch === '') {
                continue;
            }
            if ($ch === self::SMS) {
                $clean[] = ['ch' => self::SMS, 'wait' => 0, 'until' => 'delivered'];
                continue;
            }
            if (!isset($channels[(int)$ch])) {
                continue;
            }
            $clean[] = [
                'ch' => (int)$ch,
                'wait' => max(0, min(self::MAX_WAIT, (int)($s['wait'] ?? 0))),
                'until' => ($s['until'] ?? '') === 'seen' ? 'seen' : 'delivered',
            ];
        }
        if ($mode === 'wait') {
            if ($clean === []) {
                throw new InvalidArgumentException(t('cascades.cas.err.steps'));
            }
            if (count($clean) > self::MAX_STEPS) {
                throw new InvalidArgumentException(t('cascades.cas.err.too_many', ['n' => self::MAX_STEPS]));
            }
            foreach ($clean as $i => $s) {
                if ($s['ch'] === self::SMS && $i !== count($clean) - 1) {
                    throw new InvalidArgumentException(t('cascades.cas.err.sms_last'));
                }
            }
        } else {
            $clean = [];
        }
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
        $now = time();
        $pdo = Database::pdo();
        if ($id > 0) {
            if (self::find($id) === null) {
                throw new InvalidArgumentException(t('core.common.not_found'));
            }
            $pdo->prepare('UPDATE base_cascades_definitions SET name = ?, mode = ?, steps = ?, wahelp_name = ?, enabled = ?, updated_by = ?, updated_at = ? WHERE id = ?')
                ->execute([$name, $mode, $json, $wahelpName, $enabled ? 1 : 0, $userId, $now, $id]);
            return $id;
        }
        $pdo->prepare('INSERT INTO base_cascades_definitions (name, mode, steps, wahelp_name, enabled, created_by, updated_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$name, $mode, $json, $wahelpName, $enabled ? 1 : 0, $userId, $userId, $now, $now]);
        return (int)$pdo->lastInsertId();
    }

    public static function delete(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM base_cascades_definitions WHERE id = ?')->execute([$id]);
    }

    /** Подпись шага: «Telegram номерной · ждать 30 мин доставки». */
    public static function stepLabel(array $s, array $channels): string
    {
        if ($s['ch'] === self::SMS) {
            return t('cascades.cas.sms_step');
        }
        $ch = $channels[(int)$s['ch']] ?? null;
        $name = $ch !== null ? (string)$ch['name'] : ('#' . (int)$s['ch']);
        if ((int)$s['wait'] < 1) {
            return $name;
        }
        return $name . ' · ' . t($s['until'] === 'seen' ? 'cascades.cas.wait_seen' : 'cascades.cas.wait_delivered', ['n' => (int)$s['wait']]);
    }

    // ——— Запуск ———

    /**
     * Запустить каскад для одного получателя. Первый шаг выполняется сразу; дальше — cron каждую минуту.
     * @return int id запуска
     */
    public static function start(int $cascadeId, string $phone, int $clientId, int $dealId, string $text, int $templateId, int $authorUserId): int
    {
        $cas = self::find($cascadeId);
        if ($cas === null || (int)$cas['enabled'] !== 1) {
            throw new InvalidArgumentException(t('cascades.cas.err.not_found'));
        }
        if (!WahelpConfig::configured()) {
            throw new RuntimeException(t('cascades.err.not_configured'));
        }
        $client = $clientId > 0 ? ClientsRepository::find($clientId) : null;
        if ($client === null) {
            $clientId = 0;
        }
        $phone = WahelpStore::normalizePhone($phone !== '' ? $phone : (string)($client['tel'] ?? ''));
        $text = trim($text);
        $tpl = $templateId > 0 ? WahelpTemplates::find($templateId) : null;
        if ($text === '' && ($tpl === null || WahelpTemplates::filePath($tpl) === '')) {
            throw new InvalidArgumentException(t('cascades.err.empty_message'));
        }
        if (mb_strlen($text) > 4000) {
            throw new InvalidArgumentException(t('cascades.err.too_long'));
        }
        if ($phone === '' && ($clientId === 0 || (string)$cas['mode'] === 'wahelp')) {
            throw new InvalidArgumentException(t('cascades.err.bad_phone'));
        }
        $now = time();
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_cascades_runs (cascade_id, cascade_name, mode, steps, wahelp_name, client_id, deal_id, phone, text, template_id,
               step, status, next_at, author_user_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $cascadeId, (string)$cas['name'], (string)$cas['mode'], (string)$cas['steps'], (string)$cas['wahelp_name'],
            // next_at с запасом: первый шаг делает этот запрос, cron подхватит, только если запрос оборвался.
            $clientId, $dealId, $phone, $text, $tpl !== null ? (int)$tpl['id'] : 0,
            -1, 'running', $now + 300, $authorUserId, $now, $now,
        ]);
        $runId = (int)$pdo->lastInsertId();
        $run = self::run($runId);
        if ($run !== null) {
            if ((string)$run['mode'] === 'wahelp') {
                self::runWahelp($run);
            } else {
                self::advance($run, '');
            }
        }
        return $runId;
    }

    public static function run(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_cascades_runs WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Режим wahelp: одна отправка их каскадом. */
    private static function runWahelp(array $run): void
    {
        $tpl = (int)$run['template_id'] > 0 ? WahelpTemplates::find((int)$run['template_id']) : null;
        $file = $tpl !== null ? WahelpTemplates::curlFile($tpl) : null;
        $label = t('cascades.cas.wahelp_name.' . ((string)$run['wahelp_name'] !== '' ? (string)$run['wahelp_name'] : 'default'));
        try {
            $m = WahelpApi::sendCascade((string)$run['phone'], (string)$run['text'], (string)$run['wahelp_name'], $file);
            [$msgId, $contactId] = WahelpService::recordCascadeMessage($m, (string)$run['phone'], (int)$run['client_id'], (int)$run['author_user_id']);
            $ch = WahelpStore::channel((int)($m['channel_id'] ?? 0));
            $chName = $ch !== null ? (string)$ch['name'] : '';
            self::log((int)$run['id'], 0, $label, 'sent', $chName !== '' ? t('cascades.cas.log.wahelp_chose', ['channel' => $chName]) : '');
            self::finish((int)$run['id'], 'done', $chName !== '' ? $chName : $label, ['msg_id' => $msgId, 'contact_id' => $contactId, 'step' => 0]);
        } catch (Throwable $e) {
            self::log((int)$run['id'], 0, $label, 'error', $e->getMessage());
            self::finish((int)$run['id'], 'failed', mb_substr($e->getMessage(), 0, 255), ['step' => 0]);
        }
    }

    /**
     * Перейти к следующему шагу (после ошибки, пропуска или тайм-аута). $why — запись в журнал о текущем шаге.
     */
    private static function advance(array $run, string $why): void
    {
        $steps = self::steps($run);
        $channels = WahelpStore::channelMap();
        $i = (int)$run['step'] + 1;
        $tpl = (int)$run['template_id'] > 0 ? WahelpTemplates::find((int)$run['template_id']) : null;
        // Пропуски (нет канала, клиент не подписан) идут сразу к следующему шагу — в одном вызове.
        for (; $i < count($steps); $i++) {
            $s = $steps[$i];
            $label = self::stepLabel(['ch' => $s['ch'], 'wait' => 0, 'until' => 'delivered'], $channels);
            if ($s['ch'] === self::SMS) {
                if (self::trySms($run, $i, $label)) {
                    return;
                }
                continue;
            }
            $ch = $channels[(int)$s['ch']] ?? null;
            if ($ch === null || (int)$ch['active'] !== 1) {
                self::log((int)$run['id'], $i, $label, 'skipped', t('cascades.cas.log.channel_off'));
                continue;
            }
            try {
                $contact = WahelpService::contactForPhone((int)$s['ch'], (string)$run['phone'], (int)$run['client_id'], true);
            } catch (Throwable $e) {
                self::log((int)$run['id'], $i, $label, 'skipped', $e->getMessage());
                continue;
            }
            try {
                $file = $tpl !== null ? WahelpTemplates::curlFile($tpl) : null;
                $msgId = WahelpService::sendToContact($contact, (string)$run['text'], null, (int)$run['author_user_id'], $file);
            } catch (Throwable $e) {
                self::log((int)$run['id'], $i, $label, 'error', $e->getMessage());
                continue;
            }
            $now = time();
            $wait = (int)$s['wait'];
            self::log((int)$run['id'], $i, $label, 'sent', $wait > 0
                ? t($s['until'] === 'seen' ? 'cascades.cas.log.waiting_seen' : 'cascades.cas.log.waiting_delivered', ['n' => $wait])
                : '');
            Database::pdo()->prepare('UPDATE base_cascades_runs SET step = ?, step_at = ?, next_at = ?, msg_id = ?, contact_id = ?, updated_at = ? WHERE id = ?')
                ->execute([$i, $now, $now + $wait * 60, $msgId, (int)$contact['id'], $now, (int)$run['id']]);
            if ($wait < 1) {
                // Без ожидания: отправили — каскад окончен (статус доставки виден в диалоге).
                self::finish((int)$run['id'], 'done', (string)$ch['name'], []);
            }
            return;
        }
        self::finish((int)$run['id'], (int)$run['msg_id'] > 0 || (int)$run['sms_id'] > 0 ? 'unconfirmed' : 'failed', $why !== '' ? $why : t('cascades.cas.log.no_channel'), ['step' => count($steps)]);
    }

    /** Шаг SMS через модуль SMSGateway24. true — отправлено (каскад окончен). */
    private static function trySms(array $run, int $i, string $label): bool
    {
        if (!self::smsAvailable()) {
            self::log((int)$run['id'], $i, $label, 'skipped', t('cascades.cas.log.sms_off'));
            return false;
        }
        if ((string)$run['phone'] === '') {
            self::log((int)$run['id'], $i, $label, 'skipped', t('cascades.err.bad_phone'));
            return false;
        }
        if (trim((string)$run['text']) === '') {
            self::log((int)$run['id'], $i, $label, 'skipped', t('cascades.cas.log.sms_no_text'));
            return false;
        }
        if (class_exists('Sms24Store', false) && method_exists('Sms24Store', 'isStopped') && method_exists('Sms24Store', 'phoneKey')
            && Sms24Store::isStopped(Sms24Store::phoneKey((string)$run['phone']))) {
            self::log((int)$run['id'], $i, $label, 'skipped', t('cascades.cas.log.sms_stopped'));
            return false;
        }
        // Повторно на этом шаге не шлём (обрыв запроса, повторный cron).
        if ((int)$run['sms_id'] > 0) {
            self::finish((int)$run['id'], 'done', $label, ['step' => $i]);
            return true;
        }
        try {
            $smsId = (int)Sms24Service::send([
                'phone' => (string)$run['phone'],
                'client_id' => (int)$run['client_id'],
                'deal_id' => (int)$run['deal_id'],
                'text' => (string)$run['text'],
                'author_user_id' => (int)$run['author_user_id'],
                'render' => false,
            ]);
        } catch (Throwable $e) {
            self::log((int)$run['id'], $i, $label, 'error', $e->getMessage());
            return false;
        }
        self::log((int)$run['id'], $i, $label, 'sent', '');
        self::finish((int)$run['id'], 'done', $label, ['step' => $i, 'sms_id' => $smsId]);
        return true;
    }

    /**
     * Проверка идущих каскадов (cron раз в минуту): подтверждение, ошибка, тайм-аут → следующий шаг.
     * @return array<string,int>
     */
    public static function tick(): array
    {
        if (!self::ready() || !WahelpConfig::configured()) {
            return ['skipped' => 1];
        }
        @set_time_limit(240);
        $started = time();
        $out = ['checked' => 0, 'done' => 0, 'next' => 0];
        $rows = Database::pdo()->query("SELECT * FROM base_cascades_runs WHERE status = 'running' ORDER BY next_at ASC, id ASC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $run) {
            if (time() - $started > 200) {
                break;
            }
            $out['checked']++;
            try {
                $r = self::check($run);
            } catch (Throwable $e) {
                error_log('[cascades] run ' . (int)$run['id'] . ': ' . $e->getMessage());
                continue;
            }
            if ($r !== '') {
                $out[$r]++;
            }
        }
        return $out;
    }

    /**
     * Событие из вебхука (статус сообщения или ответ клиента): проверить каскады этого диалога сразу,
     * не дожидаясь cron — ошибка доставки переводит на следующий шаг за секунды.
     */
    public static function poke(int $msgId, int $contactId): void
    {
        if (!self::ready() || ($msgId < 1 && $contactId < 1)) {
            return;
        }
        [$col, $val] = $msgId > 0 ? ['msg_id', $msgId] : ['contact_id', $contactId];
        $st = Database::pdo()->prepare("SELECT * FROM base_cascades_runs WHERE status = 'running' AND mode = 'wait' AND step >= 0 AND $col = ? LIMIT 5");
        $st->execute([$val]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $run) {
            try {
                self::check($run, false);
            } catch (Throwable $e) {
                error_log('[cascades] run poke ' . (int)$run['id'] . ': ' . $e->getMessage());
            }
        }
    }

    /** '' — ждём дальше, done — подтверждено, next — переход к следующему шагу. $timeouts = false — без тайм-аутов. */
    private static function check(array $run, bool $timeouts = true): string
    {
        if ((string)$run['mode'] !== 'wait') {
            return '';
        }
        $steps = self::steps($run);
        $i = (int)$run['step'];
        if ($i < 0) {
            if ((int)$run['next_at'] > time()) {
                return '';
            }
            self::advance($run, '');
            return 'next';
        }
        $s = $steps[$i] ?? null;
        $label = $s !== null ? self::stepLabel(['ch' => $s['ch'], 'wait' => 0, 'until' => 'delivered'], WahelpStore::channelMap()) : '';
        $msg = (int)$run['msg_id'] > 0 ? WahelpStore::message((int)$run['msg_id']) : null;
        $status = $msg !== null ? (string)$msg['status'] : '';
        $until = $s !== null ? (string)$s['until'] : 'delivered';
        $ok = $until === 'seen' ? $status === 'seen' : in_array($status, ['delivered', 'seen'], true);
        $replied = (int)$run['contact_id'] > 0 && WahelpStore::hasIncomingSince((int)$run['contact_id'], (int)$run['step_at']);
        if ($ok || $replied) {
            self::log((int)$run['id'], $i, $label, $replied ? 'replied' : $status, '');
            self::finish((int)$run['id'], 'done', $label, []);
            return 'done';
        }
        if ($status === 'error') {
            $why = (string)($msg['status_message'] ?? '');
            self::log((int)$run['id'], $i, $label, 'error', $why);
            self::advance($run, $why);
            return 'next';
        }
        if ($timeouts && (int)$run['next_at'] <= time()) {
            self::log((int)$run['id'], $i, $label, 'timeout', $status !== '' ? t('cascades.cas.log.last_status', ['status' => t('cascades.status.' . $status)]) : '');
            self::advance($run, t('cascades.cas.log.timeout_all'));
            return 'next';
        }
        return '';
    }

    public static function cancel(int $runId): void
    {
        $run = self::run($runId);
        if ($run === null || (string)$run['status'] !== 'running') {
            return;
        }
        self::log($runId, (int)$run['step'], '', 'canceled', '');
        self::finish($runId, 'canceled', '', []);
    }

    /** @param array<string,int> $extra поля msg_id, contact_id, sms_id, step */
    private static function finish(int $runId, string $status, string $result, array $extra): void
    {
        $sets = ['status = ?', 'result = ?', 'finished_at = ?', 'updated_at = ?'];
        $vals = [$status, mb_substr($result, 0, 255), time(), time()];
        foreach (['msg_id', 'contact_id', 'sms_id', 'step'] as $k) {
            if (array_key_exists($k, $extra)) {
                $sets[] = $k . ' = ?';
                $vals[] = (int)$extra[$k];
            }
        }
        $vals[] = $runId;
        Database::pdo()->prepare('UPDATE base_cascades_runs SET ' . implode(', ', $sets) . " WHERE id = ? AND status = 'running'")->execute($vals);
    }

    private static function log(int $runId, int $step, string $channel, string $action, string $note): void
    {
        Database::pdo()->prepare('INSERT INTO base_cascades_log (run_id, step, channel, action, note, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$runId, $step, mb_substr($channel, 0, 255), mb_substr($action, 0, 24), mb_substr($note, 0, 500), time()]);
    }

    // ——— Журнал ———

    /**
     * @param array{status?:string,client?:int,limit?:int,offset?:int} $f
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function runs(array $f): array
    {
        if (!self::ready()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $args = [];
        if ((string)($f['status'] ?? '') !== '') {
            $where[] = 'r.status = ?';
            $args[] = (string)$f['status'];
        }
        if ((int)($f['client'] ?? 0) > 0) {
            $where[] = 'r.client_id = ?';
            $args[] = (int)$f['client'];
        }
        $w = implode(' AND ', $where);
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM base_cascades_runs r WHERE $w");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        $st = $pdo->prepare("SELECT r.*, cl.name AS client_name FROM base_cascades_runs r LEFT JOIN base_clients cl ON cl.id = r.client_id
                             WHERE $w ORDER BY r.id DESC LIMIT $limit OFFSET $offset");
        $st->execute($args);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /** @return array<int,list<array<string,mixed>>> run_id => записи журнала */
    public static function logsFor(array $runIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $runIds), static fn(int $v): bool => $v > 0));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', $ids);
        $out = [];
        foreach (Database::pdo()->query("SELECT * FROM base_cascades_log WHERE run_id IN ($in) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['run_id']][] = $r;
        }
        return $out;
    }

    /** Журнал старше 180 дней — удалить. */
    public static function cleanup(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $pdo = Database::pdo();
        $cut = time() - 180 * 86400;
        $pdo->prepare("DELETE l FROM base_cascades_log l JOIN base_cascades_runs r ON r.id = l.run_id WHERE r.created_at < ? AND r.status <> 'running'")->execute([$cut]);
        $st = $pdo->prepare("DELETE FROM base_cascades_runs WHERE created_at < ? AND status <> 'running'");
        $st->execute([$cut]);
        return $st->rowCount();
    }
}
