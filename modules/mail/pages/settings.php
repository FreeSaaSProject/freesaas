<?php
declare(strict_types=1);

$message = '';
$error = '';
$testResult = null;
$pollResult = null;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($isPost) {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'test') {
            $to = trim((string)($_POST['to'] ?? ''));
            $aid = max(0, (int)($_POST['account_id'] ?? 0));
            if ($to === '') {
                throw new InvalidArgumentException(t('mail.err.recipient'));
            }
            if ($aid < 1) {
                throw new InvalidArgumentException(t('mail.err.account_not_found'));
            }
            $testResult = MailSend::sendTest(
                $to,
                (string)($_POST['subject'] ?? ''),
                (string)($_POST['text'] ?? ''),
                $aid
            );
            if (!empty($testResult['ok'])) {
                $message = t('mail.settings.test_ok', ['to' => $to]);
            } else {
                $error = t('mail.settings.test_fail') . ': ' . (string)$testResult['error'];
            }
        } elseif ($action === 'account_save') {
            $aid = (int)($_POST['account_id'] ?? 0);
            MailAccountsRepository::save($aid, [
                'name' => (string)($_POST['name'] ?? ''),
                'employee_id' => (int)($_POST['employee_id'] ?? 0),
                'from_email' => (string)($_POST['from_email'] ?? ''),
                'from_name' => (string)($_POST['from_name'] ?? ''),
                'imap_host' => (string)($_POST['imap_host'] ?? ''),
                'imap_port' => (int)($_POST['imap_port'] ?? 993),
                'imap_encryption' => (string)($_POST['imap_encryption'] ?? 'ssl'),
                'imap_user' => (string)($_POST['imap_user'] ?? ''),
                'imap_pass' => (string)($_POST['imap_pass'] ?? ''),
                'imap_folder' => (string)($_POST['imap_folder'] ?? 'INBOX'),
                'smtp_host' => (string)($_POST['smtp_host'] ?? ''),
                'smtp_port' => (int)($_POST['smtp_port'] ?? 587),
                'smtp_encryption' => (string)($_POST['smtp_encryption'] ?? 'tls'),
                'smtp_user' => (string)($_POST['smtp_user'] ?? ''),
                'smtp_pass' => (string)($_POST['smtp_pass'] ?? ''),
                'enabled' => !empty($_POST['enabled']),
            ]);
            $message = t('mail.settings.account.saved');
        } elseif ($action === 'account_delete') {
            $aid = (int)($_POST['account_id'] ?? 0);
            if ($aid < 1 || !MailAccountsRepository::delete($aid)) {
                throw new InvalidArgumentException(t('mail.err.account_not_found'));
            }
            $message = t('mail.settings.account.deleted');
        } elseif ($action === 'imap_poll' || $action === 'imap_resync') {
            $aid = (int)($_POST['account_id'] ?? 0);
            if ($action === 'imap_resync') {
                if ($aid > 0) {
                    MailAccountsRepository::touchPoll($aid, 0, '');
                } else {
                    foreach (MailAccountsRepository::listEnabledForPoll() as $accRow) {
                        MailAccountsRepository::touchPoll((int)$accRow['ID'], 0, '');
                    }
                }
            }
            if ($aid > 0) {
                $acc = MailAccountsRepository::find($aid);
                if ($acc === null) {
                    throw new InvalidArgumentException(t('mail.err.account_not_found'));
                }
                if ($action === 'imap_resync') {
                    $acc['LAST_UID'] = 0;
                }
                $pollResult = MailImapPoll::pollOne($acc);
                $pollResult['accounts'] = 1;
            } else {
                $pollResult = MailImapPoll::run(20);
            }
            if (!empty($pollResult['ok'])) {
                $message = t('mail.settings.imap_poll_ok', [
                    'inserted' => (string)(int)($pollResult['inserted'] ?? 0),
                    'errors' => (string)(int)($pollResult['errors'] ?? 0),
                ]);
            } else {
                $error = t('mail.settings.imap_poll_fail') . ': ' . (string)($pollResult['error'] ?? $pollResult['message'] ?? '');
            }
        } else {
            throw new InvalidArgumentException(t('mail.err.unknown_action'));
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$pending = MailSendsRepository::countPending();
$accounts = [];
foreach (MailAccountsRepository::list() as $row) {
    $accounts[] = MailAccountsRepository::publicRow($row);
}
$configured = MailAccountsRepository::hasAnySmtp();
$legacyIni = MailConfig::hasLegacyIniSmtp();

if (AgentHttp::wantsJson()) {
    if ($isPost && $error !== '') {
        AgentHttp::error($error, 400, array_filter([
            'test' => $testResult,
            'poll' => $pollResult,
        ], static fn($v) => $v !== null));
    }
    AgentHttp::emit([
        'ok' => true,
        'message' => $message,
        'configured' => $configured,
        'legacy_ini_smtp' => $legacyIni,
        'pending' => $pending,
        'accounts' => $accounts,
        'test' => $testResult,
        'poll' => $pollResult,
    ]);
}

View::render('settings', [
    'title' => t('mail.settings.title'),
    'message' => $message,
    'error' => $error,
    'pending' => $pending,
    'accounts' => $accounts,
    'configured' => $configured,
    'legacyIni' => $legacyIni,
    'employees' => MailUi::employeeOptions(),
    'employeeNames' => MailUi::employeeNamesById(),
    'storage' => MailStorage::report(),
    'openAdd' => (string)($_GET['add'] ?? '') === '1' || (string)($_POST['open_add'] ?? '') === '1',
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.settings'), 'current' => true],
    ]),
], 'layout', 'mail');
