<?php
declare(strict_types=1);

$message = '';
$error = '';
$testResult = null;
$pollResult = null;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($isPost) {
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'test') {
            $to = trim((string)($_POST['to'] ?? ''));
            if ($to === '') {
                throw new InvalidArgumentException(t('mail.err.recipient'));
            }
            $testResult = MailSend::sendTest($to, (string)($_POST['subject'] ?? ''), (string)($_POST['text'] ?? ''));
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
            MailConfig::saveFromPost($_POST);
            $message = t('core.common.saved');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$values = MailConfig::formValues();
$pending = MailSendsRepository::countPending();
$accounts = [];
foreach (MailAccountsRepository::list() as $row) {
    $accounts[] = MailAccountsRepository::publicRow($row);
}
$settingsTab = trim((string)($_POST['tab'] ?? $_GET['tab'] ?? 'smtp'));
if (!in_array($settingsTab, ['smtp', 'accounts', 'test'], true)) {
    if ($isPost) {
        $action = (string)($_POST['action'] ?? 'save');
        $settingsTab = match ($action) {
            'test' => 'test',
            'account_save', 'account_delete', 'imap_poll', 'imap_resync' => 'accounts',
            default => 'smtp',
        };
    } else {
        $settingsTab = 'smtp';
    }
}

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
        'settings' => $values,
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
    'values' => $values,
    'pending' => $pending,
    'accounts' => $accounts,
    'settingsTab' => $settingsTab,
    'employees' => MailUi::employeeOptions(),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('mail.menu.settings'), 'current' => true],
    ]),
], 'layout', 'mail');
