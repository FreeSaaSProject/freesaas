<?php
declare(strict_types=1);

MessagesOwner::useOwnMailbox();
$uid = MessagesOwner::actorId();
$error = '';
$issued = '';
$accountId = (int)($_GET['account'] ?? $_POST['account_id'] ?? 0);

$settingsUrl = static function (int $id): string {
    return $id > 0 ? '/messages/settings?account=' . $id : '/messages/settings';
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'account_create') {
            $provider = strtolower(trim((string)($_POST['provider'] ?? '')));
            if (MessagesProviders::get($provider) === null) {
                throw new InvalidArgumentException(t('messages.err.provider'));
            }
            $account = MessagesRepository::ensureAccount(
                $uid,
                $provider,
                trim((string)($_POST['ext_id'] ?? '')),
                trim((string)($_POST['title'] ?? ''))
            );
            EventBus::emit('messages.provider.seed', [
                'provider' => $provider,
                'account' => $account,
                'handled' => false,
            ]);
            redirect($settingsUrl((int)$account['ID']));
        } elseif ($action === 'device_create') {
            $created = MessagesDeviceAuth::create(
                $uid,
                (int)($_POST['account_id'] ?? 0),
                trim((string)($_POST['device_id'] ?? 'mac')),
                trim((string)($_POST['label'] ?? ''))
            );
            $issued = (string)$created['token'];
            $accountId = (int)($_POST['account_id'] ?? 0);
        } elseif ($action === 'device_revoke') {
            $deviceId = (int)($_POST['device_id'] ?? 0);
            $accountId = (int)($_POST['account_id'] ?? 0);
            MessagesDeviceAuth::revoke($uid, $deviceId);
            redirect($settingsUrl($accountId));
        } elseif ($action === 'sync_api') {
            EventBus::emit('messages.provider.sync', ['user_id' => $uid, 'handled' => false]);
            redirect('/messages/settings');
        } elseif ($action === 'account_mode') {
            $keep = (string)($_POST['keep'] ?? '') === '1';
            $account = MessagesPolicy::setMode(
                $uid,
                (int)($_POST['account_id'] ?? 0),
                (string)($_POST['mode'] ?? 'all'),
                $keep
            );
            redirect($settingsUrl((int)$account['ID']));
        } elseif ($action === 'chat_disconnect') {
            $chat = MessagesOwner::requireOwned(MessagesRepository::chat($uid, (int)($_POST['chat_id'] ?? 0)));
            MessagesPolicy::disconnect($uid, (int)$chat['ID']);
            redirect($settingsUrl((int)$chat['ACCOUNT_ID']));
        } elseif ($action === 'chats_disconnect_all') {
            MessagesPolicy::disconnectAll($uid);
            redirect($settingsUrl($accountId));
        } elseif ($action === 'contacts_delete_all') {
            MessagesContacts::deleteAll($uid);
            redirect($settingsUrl($accountId));
        } elseif ($action === 'account_bind') {
            $ref = trim((string)($_POST['slot_ref'] ?? ''));
            $hostId = 0;
            $slot = '';
            if ($ref !== '' && preg_match('/^(\d+):([a-z0-9][a-z0-9_-]{0,31})$/', $ref, $m)) {
                $hostId = (int)$m[1];
                $slot = (string)$m[2];
            } elseif ($ref !== '') {
                throw new InvalidArgumentException(t('messages.err.slot'));
            }
            MessagesRepository::bindSlot($uid, (int)($_POST['account_id'] ?? 0), $hostId, $slot);
            $bound = MessagesRepository::account($uid, (int)($_POST['account_id'] ?? 0));
            if (is_array($bound)) {
                MessagesPolicy::push($bound);
            }
            redirect($settingsUrl((int)($_POST['account_id'] ?? 0)));
        } elseif ($action === 'clients_auto') {
            $result = MessagesClients::auto($uid);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true] + $result);
            }
            $back = $settingsUrl($accountId);
            redirect($back . (str_contains($back, '?') ? '&' : '?')
                . 'clients_linked=' . (int)$result['linked']
                . '&clients_created=' . (int)$result['created']
                . '&clients_skipped=' . (int)$result['skipped']);
        } elseif ($action === 'share') {
            if (MessagesOwner::externalBearer() || AgentHttp::wantsJson()) {
                throw new RuntimeException(t('messages.err.share_ui'));
            }
            MessagesOwner::setShared($uid, (string)($_POST['on'] ?? '') === '1');
            redirect($settingsUrl($accountId));
        } elseif ($action === 'triggers') {
            if (MessagesOwner::externalBearer() || AgentHttp::wantsJson()) {
                throw new RuntimeException(t('messages.err.triggers_ui'));
            }
            MessagesTriggers::save($uid, (string)($_POST['on'] ?? '') === '1', (int)($_POST['employee_id'] ?? 0));
            redirect($settingsUrl($accountId));
        } elseif ($action === 'agent_send') {
            if (MessagesOwner::externalBearer() || AgentHttp::wantsJson()) {
                throw new RuntimeException(t('messages.err.agent_send_ui'));
            }
            MessagesOwner::setAgentSend((string)($_POST['on'] ?? '') === '1');
            redirect($settingsUrl($accountId));
        } elseif ($action === 'channel_login') {
            $account = MessagesRepository::account($uid, (int)($_POST['account_id'] ?? 0));
            if ($account === null) {
                throw new InvalidArgumentException(t('messages.err.account'));
            }
            $class = [
                'telegram' => 'MessagesTelegramProvider',
            ][(string)$account['PROVIDER']] ?? '';
            if ($class === '' || !class_exists($class, false)) {
                throw new InvalidArgumentException(t('messages.err.provider'));
            }
            $login = $class::job($account, [
                'op' => 'login',
                'phone' => trim((string)($_POST['phone'] ?? '')),
                'code' => trim((string)($_POST['code'] ?? '')),
                'password' => (string)($_POST['password'] ?? ''),
            ]);
            if (empty($login['ok']) || empty($login['data']['ok'])) {
                throw new RuntimeException(t('messages.err.login'));
            }
            redirect($settingsUrl((int)$account['ID']));
        } else {
            throw new InvalidArgumentException(t('messages.err.action'));
        }
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        $error = $e->getMessage();
    }
}

$accounts = MessagesRepository::accounts($uid);
$active = null;
foreach ($accounts as $account) {
    if ($accountId > 0 && (int)$account['ID'] === $accountId) {
        $active = $account;
        break;
    }
}
if ($active === null && $accounts !== [] && (string)($_GET['tab'] ?? '') !== 'add') {
    $active = $accounts[0];
    $accountId = (int)$active['ID'];
}

$slotChoicesFor = static function (string $provider): array {
    $class = [
        'max' => 'MessagesMaxProvider',
        'telegram' => 'MessagesTelegramProvider',
        'whatsapp' => 'MessagesWhatsappProvider',
        'instagram' => 'MessagesInstagramProvider',
    ][$provider] ?? '';
    if ($class === '' || !class_exists($class, false) || !method_exists($class, 'slotChoices')) {
        return [];
    }
    $out = [];
    foreach ($class::slotChoices() as $choice) {
        $choice['provider'] = $provider;
        $out[] = $choice;
    }
    return $out;
};

$boundSlots = MessagesRepository::boundSlots();
if (is_array($active)) {
    $provider = (string)$active['PROVIDER'];
    $edge = in_array($provider, ['max', 'telegram', 'whatsapp', 'instagram'], true);
    $boundHost = (int)($active['EDGE_HOST_ID'] ?? 0);
    $boundSlot = (string)($active['SLOT'] ?? '');
    if ($edge && ($boundHost < 1 || $boundSlot === '')) {
        $free = [];
        foreach ($slotChoicesFor($provider) as $choice) {
            $ref = (int)$choice['host_id'] . ':' . (string)$choice['slot'];
            $taken = $boundSlots[$ref] ?? null;
            if ($taken === null || (int)$taken['account_id'] === (int)$active['ID']) {
                $free[] = $choice;
            }
        }
        if (count($free) === 1) {
            MessagesRepository::bindSlot($uid, (int)$active['ID'], (int)$free[0]['host_id'], (string)$free[0]['slot']);
            $reloaded = MessagesRepository::account($uid, (int)$active['ID']);
            if (is_array($reloaded)) {
                MessagesPolicy::push($reloaded);
                $active = $reloaded;
                foreach ($accounts as $i => $row) {
                    if ((int)$row['ID'] === (int)$active['ID']) {
                        $accounts[$i] = $active;
                    }
                }
                $boundSlots = MessagesRepository::boundSlots();
            }
        }
    }
}

$devices = MessagesDeviceAuth::listFor($uid);
$devicesByAccount = [];
foreach ($devices as $device) {
    $devicesByAccount[(int)$device['ACCOUNT_ID']][] = $device;
}
$connected = [];
$live = [];
$slotChoices = [];
$windowChoices = [];
if (is_array($active)) {
    $accountKey = (int)$active['ID'];
    $provider = (string)$active['PROVIDER'];
    if (MessagesPolicy::mode($active) === MessagesPolicy::CONNECTED) {
        $connected = MessagesPolicy::connectedChats($uid, $accountKey);
    }
    if ($provider === 'max' && class_exists('MessagesMaxProvider', false) && method_exists('MessagesMaxProvider', 'slotState')) {
        $live = MessagesMaxProvider::slotState($active);
    } elseif (in_array($provider, ['telegram', 'whatsapp', 'instagram'], true)) {
        $class = [
            'telegram' => 'MessagesTelegramProvider',
            'whatsapp' => 'MessagesWhatsappProvider',
            'instagram' => 'MessagesInstagramProvider',
        ][$provider];
        if (class_exists($class, false)) {
            $live = $class::slotState($active);
        }
    }
    $slotChoices = $slotChoicesFor($provider);
    foreach ($slotChoices as $choice) {
        $ref = (int)$choice['host_id'] . ':' . (string)$choice['slot'];
        $taken = $boundSlots[$ref] ?? null;
        if ($taken !== null && (int)$taken['account_id'] !== $accountKey) {
            continue;
        }
        $windowChoices[] = $choice;
    }
}
$hasSim = false;
foreach ($accounts as $account) {
    if ((string)$account['PROVIDER'] === 'sim') {
        $hasSim = true;
        break;
    }
}
$providers = MessagesProviders::all();
$showAdd = !is_array($active) || (string)($_GET['tab'] ?? '') === 'add';
$clientsFlash = '';
if (isset($_GET['clients_linked']) || isset($_GET['clients_created']) || isset($_GET['clients_skipped'])) {
    $clientsFlash = t('messages.settings.clients_auto_done', [
        'linked' => (string)(int)($_GET['clients_linked'] ?? 0),
        'created' => (string)(int)($_GET['clients_created'] ?? 0),
        'skipped' => (string)(int)($_GET['clients_skipped'] ?? 0),
    ]);
}
if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'agent_send' => MessagesOwner::actorAgentSendAllowed(),
        'shared' => MessagesOwner::isShared($uid),
        'triggers' => MessagesTriggers::on($uid),
        'employee_id' => MessagesTriggers::employeeId($uid),
        'clients_on' => MessagesClients::ready(),
        'accounts' => $accounts,
        'devices' => $devices,
        'connected' => is_array($active) ? [(int)$active['ID'] => $connected] : [],
        'providers' => array_values($providers),
        'slot_choices' => $slotChoices,
        'issued' => $issued !== '' ? ['token' => $issued] : null,
    ]);
}
View::render('settings', [
    'title' => t('messages.settings.title'),
    'accounts' => $accounts,
    'active' => $active,
    'showAdd' => $showAdd,
    'devicesByAccount' => $devicesByAccount,
    'connected' => $connected,
    'hasSim' => $hasSim,
    'live' => $live,
    'providers' => $providers,
    'slotChoices' => $slotChoices,
    'windowChoices' => $windowChoices,
    'issued' => $issued,
    'agentSend' => MessagesOwner::actorAgentSendAllowed(),
    'shared' => MessagesOwner::isShared($uid),
    'employeesOn' => MessagesTriggers::employeesReady(),
    'triggers' => MessagesTriggers::on($uid),
    'triggerEmployee' => MessagesTriggers::employeeId($uid),
    'employeeOptions' => MessagesTriggers::employeeOptions(),
    'clientsOn' => MessagesClients::ready(),
    'clientsFlash' => $clientsFlash,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('messages.menu.settings'), 'current' => true],
    ]),
], 'layout', 'messages');
