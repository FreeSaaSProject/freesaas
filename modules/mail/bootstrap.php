<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/MailConfig.php';
require_once __DIR__ . '/lib/SmtpClient.php';
require_once __DIR__ . '/lib/MailSendsRepository.php';
require_once __DIR__ . '/lib/MailCrmBridge.php';
require_once __DIR__ . '/lib/MailInvalid.php';
require_once __DIR__ . '/lib/MailMx.php';
require_once __DIR__ . '/lib/MailBounce.php';
require_once __DIR__ . '/lib/MailDrain.php';
require_once __DIR__ . '/lib/MailSend.php';
require_once __DIR__ . '/lib/MailAgentOps.php';
require_once __DIR__ . '/lib/MailAdvisor.php';
require_once __DIR__ . '/lib/MailAccess.php';
require_once __DIR__ . '/lib/MailAccountsRepository.php';
require_once __DIR__ . '/lib/MailDraftsRepository.php';
require_once __DIR__ . '/lib/MailMessagesRepository.php';
require_once __DIR__ . '/lib/MailDrafts.php';
require_once __DIR__ . '/lib/ImapClient.php';
require_once __DIR__ . '/lib/MailImapPoll.php';
require_once __DIR__ . '/lib/MailUi.php';
require_once __DIR__ . '/lib/MailDialogs.php';

MailAgentOps::register();

Assets::register('mail', [
    'css' => ['mail.css'],
]);

ModuleManager::registerMenuGroup('mail.menu.group', 1110, '/mail/dialogs', '✉️');

$pages = [
    '/mail/settings' => [
        'permission' => 'mail.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/mail/dialogs' => [
        // Auth only; page enforces MailDialogs::canUse() (inbox|view|draft|manage).
        'methods' => ['GET'],
        'file' => 'dialogs.php',
    ],
    '/mail/dialogs/{key}' => [
        'methods' => ['GET'],
        'file' => 'dialog.php',
    ],
    '/mail/sends' => [
        // Auth only; page enforces MailUi::canViewSends() (view|draft|manage|superadmin).
        'methods' => ['GET', 'POST'],
        'file' => 'sends.php',
    ],
    '/mail/sends/{id}' => [
        'methods' => ['GET', 'POST'],
        'file' => 'send.php',
    ],
    '/mail/drafts' => [
        'permission' => 'mail.draft',
        'methods' => ['GET', 'POST'],
        'file' => 'drafts.php',
    ],
    '/mail/drafts/{id}' => [
        'permission' => 'mail.draft',
        'methods' => ['GET', 'POST'],
        'file' => 'draft.php',
    ],
    '/mail/api/drafts' => [
        'permission' => 'mail.draft',
        'methods' => ['GET', 'POST'],
        'file' => 'drafts_api.php',
        'csrf' => false,
    ],
    '/mail/inbox' => [
        'permission' => 'mail.inbox',
        'methods' => ['GET', 'POST'],
        'file' => 'inbox.php',
    ],
    '/mail/inbox/{id}' => [
        'permission' => 'mail.inbox',
        'methods' => ['GET', 'POST'],
        'file' => 'inbox_message.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'mail',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/mail/pages/' . $file);
        },
    ];
    if (isset($def['permission']) && $def['permission'] !== '') {
        $route['permission'] = $def['permission'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if (array_key_exists('csrf', $def)) {
        $route['csrf'] = $def['csrf'];
    }
    ModuleManager::registerRoute($path, $route);
}

Cron::register('mail.sends_drain', [
    'module' => 'mail',
    'label' => 'mail.cron.sends_drain',
    'every' => 5,
    'handler' => static function (): array {
        $r = MailDrain::run(40);
        $errors = (int)($r['errors'] ?? 0);
        $notConfigured = empty($r['configured']) && MailSendsRepository::countPending() > 0;
        return [
            'ok' => $errors === 0 && !$notConfigured,
            'processed' => (int)($r['processed'] ?? 0),
            'sent' => (int)($r['sent'] ?? 0),
            'skipped' => (int)($r['skipped'] ?? 0),
            'errors' => $errors,
            'message' => $notConfigured
                ? 'smtp not configured'
                : 'sent=' . (int)($r['sent'] ?? 0) . ' errors=' . $errors,
        ];
    },
]);

Cron::register('mail.imap_poll', [
    'module' => 'mail',
    'label' => 'mail.cron.imap_poll',
    'every' => 5,
    'handler' => static function (): array {
        $r = MailImapPoll::run(20);
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['inserted'] ?? 0),
            'accounts' => (int)($r['accounts'] ?? 0),
            'fetched' => (int)($r['fetched'] ?? 0),
            'inserted' => (int)($r['inserted'] ?? 0),
            'errors' => (int)($r['errors'] ?? 0),
            'message' => (string)($r['message'] ?? ''),
        ];
    },
]);

EventBus::on('mail.send', static function ($payload) {
    return MailSend::onSend($payload);
});

EventBus::on('clients.context.collect', static function (array $payload): array {
    $clientId = (int)($payload['client_id'] ?? 0);
    if ($clientId < 1) {
        return $payload;
    }
    $limit = max(1, min(200, (int)($payload['limit'] ?? 80)));
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
    $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];

    if (MailMessagesRepository::tableReady() && Database::columnExists('base_mail_messages', 'CLIENT_ID')) {
        $st = Database::pdo()->prepare(
            'SELECT ID, SUBJECT, FROM_ADDR, FROM_NAME, RECEIVED_AT, SEEN
             FROM base_mail_messages WHERE CLIENT_ID = ?
             ORDER BY RECEIVED_AT DESC, ID DESC LIMIT ' . (int)$limit
        );
        $st->execute([$clientId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = [
                'source' => 'mail_in',
                'dir' => 'in',
                'id' => (int)$row['ID'],
                'at' => (int)($row['RECEIVED_AT'] ?? 0),
                'subject' => (string)($row['SUBJECT'] ?? ''),
                'title' => (string)($row['SUBJECT'] ?? ''),
                'href' => '/mail/inbox/' . (int)$row['ID'],
                'meta' => [
                    'from' => (string)($row['FROM_ADDR'] ?? ''),
                    'seen' => (int)($row['SEEN'] ?? 0) === 1,
                ],
            ];
        }
        $sources[] = 'mail';
    }

    if (MailSendsRepository::tableReady()) {
        $st = Database::pdo()->prepare(
            'SELECT ID, SUBJECT, TO_ADDR, STATUS, DTSEND, DTCREATE, ERROR
             FROM base_mail_sends WHERE CLIENT_ID = ? AND STATUS IN (1,2,3)
             ORDER BY CASE WHEN DTSEND > 0 THEN DTSEND ELSE DTCREATE END DESC, ID DESC
             LIMIT ' . (int)$limit
        );
        $st->execute([$clientId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $at = (int)($row['DTSEND'] ?? 0);
            if ($at < 1) {
                $at = (int)($row['DTCREATE'] ?? 0);
            }
            $items[] = [
                'source' => 'mail_out',
                'dir' => 'out',
                'id' => (int)$row['ID'],
                'at' => $at,
                'subject' => (string)($row['SUBJECT'] ?? ''),
                'title' => (string)($row['SUBJECT'] ?? ''),
                'href' => '/mail/sends/' . (int)$row['ID'],
                'meta' => [
                    'to' => (string)($row['TO_ADDR'] ?? ''),
                    'status' => (int)($row['STATUS'] ?? 0),
                    'error' => (string)($row['ERROR'] ?? ''),
                ],
            ];
        }
        if (!in_array('mail', $sources, true)) {
            $sources[] = 'mail';
        }
    }

    $payload['items'] = $items;
    $payload['sources'] = $sources;
    return $payload;
});

EventBus::on('ai_employees.approval.decided', [MailDrafts::class, 'onApprovalDecided']);

BulkActions::register('mail_inbox', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'mail.inbox',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        $scope = MailAccess::bulkEmployeeScope();
        return ['done' => MailMessagesRepository::deleteByIds($ids, $scope), 'skipped' => []];
    },
]);
BulkActions::register('mail_inbox', 'mark_seen', [
    'label' => 'mail.bulk.mark_seen',
    'permission' => 'mail.inbox',
    'run' => static function (array $ids, array $params): array {
        $scope = MailAccess::bulkEmployeeScope();
        return ['done' => MailMessagesRepository::markSeenByIds($ids, true, $scope), 'skipped' => []];
    },
]);
BulkActions::register('mail_inbox', 'mark_unseen', [
    'label' => 'mail.bulk.mark_unseen',
    'permission' => 'mail.inbox',
    'run' => static function (array $ids, array $params): array {
        $scope = MailAccess::bulkEmployeeScope();
        return ['done' => MailMessagesRepository::markSeenByIds($ids, false, $scope), 'skipped' => []];
    },
]);

BulkActions::register('mail_sends', 'delete', [
    'label' => 'core.bulk.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        if (!MailUi::canViewSends()) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('core.common.forbidden')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        return ['done' => MailSendsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('mail_sends', 'requeue', [
    'label' => 'mail.bulk.requeue',
    'confirm' => 'mail.bulk.confirm_requeue',
    'run' => static function (array $ids, array $params): array {
        if (!MailUi::canViewSends()) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('core.common.forbidden')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $skipped = [];
        foreach ($ids as $raw) {
            $id = (int)$raw;
            $row = MailSendsRepository::find($id);
            if ($row === null) {
                $skipped[] = ['id' => $id, 'reason' => t('mail.err.send_not_found')];
                continue;
            }
            if ((int)$row['STATUS'] !== MailSendsRepository::STATUS_ERROR) {
                $skipped[] = ['id' => $id, 'reason' => t('mail.bulk.err.not_error')];
            }
        }
        return ['done' => MailSendsRepository::requeueErrorsByIds($ids), 'skipped' => $skipped];
    },
]);

BulkActions::register('mail_drafts', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'mail.draft',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        $done = 0;
        $skipped = [];
        $manager = MailAccess::isManager();
        $eid = MailAccess::currentEmployeeId();
        foreach ($ids as $raw) {
            $id = (int)$raw;
            if ($id < 1) {
                continue;
            }
            $row = MailDraftsRepository::find($id);
            if ($row === null) {
                $skipped[] = ['id' => $id, 'reason' => t('mail.err.draft_not_found')];
                continue;
            }
            $st = (string)($row['STATUS'] ?? '');
            try {
                if (in_array($st, [MailDraftsRepository::STATUS_DRAFT, MailDraftsRepository::STATUS_REJECTED], true)) {
                    MailDrafts::discard($id, $eid, $manager);
                    $done++;
                } elseif ($st === MailDraftsRepository::STATUS_DISCARDED) {
                    if (!$manager && !MailAccess::canAccessEmployeeRow((int)($row['EMPLOYEE_ID'] ?? 0))) {
                        $skipped[] = ['id' => $id, 'reason' => t('mail.err.draft_forbidden')];
                        continue;
                    }
                    if (!$manager) {
                        $uid = (int)Auth::userId();
                        $rowUid = (int)($row['USER_ID'] ?? 0);
                        $rowEid = (int)($row['EMPLOYEE_ID'] ?? 0);
                        if ($eid > 0 && $rowEid !== $eid && !($rowEid === 0 && $rowUid === $uid)) {
                            $skipped[] = ['id' => $id, 'reason' => t('mail.err.draft_forbidden')];
                            continue;
                        }
                        if ($eid < 1 && $rowUid !== $uid) {
                            $skipped[] = ['id' => $id, 'reason' => t('mail.err.draft_forbidden')];
                            continue;
                        }
                    }
                    $done += MailDraftsRepository::deleteByIds([$id]);
                } else {
                    $skipped[] = ['id' => $id, 'reason' => t('mail.err.draft_locked')];
                }
            } catch (Throwable $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    },
]);

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    $listId = (string)($payload['list_id'] ?? '');
    if ($listId === 'mail_inbox') {
        if (MailAccess::isManager()) {
            return $payload;
        }
        $row = MailMessagesRepository::find((int)($payload['id'] ?? 0));
        if ($row === null || !MailAccess::canAccessEmployeeRow((int)($row['EMPLOYEE_ID'] ?? 0))) {
            $payload['blocked'] = true;
            $payload['reason'] = t('mail.err.draft_forbidden');
        }
        return $payload;
    }
    if ($listId === 'mail_drafts') {
        if (MailAccess::isManager()) {
            return $payload;
        }
        $row = MailDraftsRepository::find((int)($payload['id'] ?? 0));
        if ($row === null) {
            $payload['blocked'] = true;
            $payload['reason'] = t('mail.err.draft_not_found');
            return $payload;
        }
        $eid = MailAccess::currentEmployeeId();
        $uid = (int)Auth::userId();
        $rowEid = (int)($row['EMPLOYEE_ID'] ?? 0);
        $rowUid = (int)($row['USER_ID'] ?? 0);
        $ok = ($eid > 0 && $rowEid === $eid) || ($eid < 1 && $rowUid === $uid);
        if (!$ok) {
            $payload['blocked'] = true;
            $payload['reason'] = t('mail.err.draft_forbidden');
        }
        return $payload;
    }
    if ($listId === 'mail_sends' && !MailUi::canViewSends()) {
        $payload['blocked'] = true;
        $payload['reason'] = t('core.common.forbidden');
    }
    return $payload;
});

// Cabinet password reset: offer email when SMTP is ready and the client has mail.
EventBus::on('client_portal.password_reset.channels', static function ($payload) {
    if (!is_array($payload) || !MailConfig::isConfigured() || !MailSendsRepository::tableReady()) {
        return $payload;
    }
    $client = is_array($payload['client'] ?? null) ? $payload['client'] : null;
    $mail = '';
    if ($client !== null) {
        $mail = trim((string)($client['mail'] ?? $client['MAIL'] ?? ''));
    }
    $channels = is_array($payload['channels'] ?? null) ? $payload['channels'] : [];
    $channels[] = [
        'id' => 'email',
        'label' => t('mail.reset.channel.label'),
        'hint' => t('mail.reset.channel.hint'),
        'can_send' => $mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false,
    ];
    $payload['channels'] = $channels;
    return $payload;
});

EventBus::on('client_portal.password_reset.notify', static function ($payload) {
    if (!is_array($payload) || !MailConfig::isConfigured() || !MailSendsRepository::tableReady()) {
        return $payload;
    }
    $channel = (string)($payload['channel'] ?? '');
    // Empty preferred channel = send on every available channel (same as UI "auto").
    if ($channel !== '' && $channel !== 'email' && $channel !== 'auto') {
        return $payload;
    }
    $client = is_array($payload['client'] ?? null) ? $payload['client'] : null;
    if ($client === null) {
        return $payload;
    }
    $to = trim((string)($client['mail'] ?? $client['MAIL'] ?? ''));
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return $payload;
    }
    $url = (string)($payload['reset_url'] ?? '');
    if ($url === '') {
        return $payload;
    }
    $delivered = is_array($payload['delivered'] ?? null) ? $payload['delivered'] : [];
    if (in_array('email', $delivered, true)) {
        return $payload;
    }
    try {
        $qid = MailSend::enqueue([
            'to' => $to,
            'subject' => t('mail.reset.subject'),
            'text' => t('mail.reset.body', ['url' => $url]),
            'html' => nl2br(e(t('mail.reset.body', ['url' => $url])), false),
            'client_id' => (int)($client['id'] ?? $client['ID'] ?? 0),
            'dedupe_key' => 'cpr-mail:' . (int)($client['id'] ?? 0) . ':' . substr(md5($url), 0, 12),
            'meta' => ['source' => 'password_reset'],
        ]);
        if ($qid > 0) {
            $delivered[] = 'email';
            $payload['delivered'] = $delivered;
        }
    } catch (Throwable $e) {
        $payload['error'] = trim((string)($payload['error'] ?? '') . ' email: ' . $e->getMessage());
    }
    return $payload;
});

// Recommendations: this module reports its own state to the advisor.
EventBus::on('advisor.collect', [MailAdvisor::class, 'collect']);

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'mail_message',
        'label' => t('projects.links.type.mail_message'),
        'module' => 'mail',
        'permission' => 'mail.inbox',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare("SELECT ID, SUBJECT, FROM_NAME, FROM_ADDR, RECEIVED_AT FROM base_mail_messages WHERE ID IN ({$in})");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $subj = trim((string)($r['SUBJECT'] ?? ''));
                $from = trim((string)($r['FROM_NAME'] ?? '')) !== '' ? (string)$r['FROM_NAME'] : (string)($r['FROM_ADDR'] ?? '');
                $dt = trim((string)($r['RECEIVED_AT'] ?? ''));
                $out[$id] = [
                    'title' => $subj !== '' ? mb_substr($subj, 0, 140) : ('#' . $id),
                    'subtitle' => implode(' · ', array_filter([$from, $dt])),
                    'url' => '/mail/inbox/' . $id,
                    'badge' => '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare(
                    'SELECT ID, SUBJECT, FROM_NAME, FROM_ADDR, RECEIVED_AT
                     FROM base_mail_messages
                     WHERE SUBJECT LIKE ? OR FROM_ADDR LIKE ? OR FROM_NAME LIKE ? OR TO_ADDRS LIKE ?
                     ORDER BY RECEIVED_AT DESC, ID DESC LIMIT ' . (int)$limit
                );
                $stmt->execute([$like, $like, $like, $like]);
            } else {
                $stmt = $pdo->query(
                    'SELECT ID, SUBJECT, FROM_NAME, FROM_ADDR, RECEIVED_AT
                     FROM base_mail_messages
                     ORDER BY RECEIVED_AT DESC, ID DESC LIMIT ' . (int)$limit
                );
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $subj = trim((string)($r['SUBJECT'] ?? ''));
                $from = trim((string)($r['FROM_NAME'] ?? '')) !== '' ? (string)$r['FROM_NAME'] : (string)($r['FROM_ADDR'] ?? '');
                $dt = trim((string)($r['RECEIVED_AT'] ?? ''));
                $out[] = [
                    'id' => $id,
                    'title' => $subj !== '' ? mb_substr($subj, 0, 140) : ('#' . $id),
                    'subtitle' => implode(' · ', array_filter([$from, $dt])),
                ];
            }
            return $out;
        },
    ];
    return $payload;
});
