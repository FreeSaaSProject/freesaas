<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$error = '';
$tab = (string)($_GET['tab'] ?? 'list');
if ($tab === 'groups') {
    $tab = 'list';
}
if (!in_array($tab, ['list', 'add', 'manage', 'merge', 'import'], true)) {
    $tab = 'list';
}
$scope = (string)($_GET['scope'] ?? 'chats');
if (!in_array($scope, ['chats', 'all'], true)) {
    $scope = 'chats';
}
$manageId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$importFlash = '';
$q = trim((string)($_GET['q'] ?? ''));
$filters = ['tab' => $tab, 'scope' => $scope];
if ($q !== '') {
    $filters['q'] = $q;
}
BulkActions::tryHandle('messages_contacts', '/messages/contacts', $filters);
if ($manageId > 0 && EntityDelete::tryHandle('messages_contacts', $manageId, '/messages/contacts', [
    'stay_path' => '/messages/contacts?tab=manage&id=' . $manageId,
])) {
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'contact_save') {
            $id = MessagesContacts::save(
                $uid,
                $manageId,
                (string)($_POST['name'] ?? ''),
                (string)($_POST['note'] ?? ''),
                (string)($_POST['phone'] ?? ''),
                (string)($_POST['email'] ?? '')
            );
            redirect($manageId > 0 ? '/messages/contacts?tab=manage&id=' . $id : '/messages/contact/' . $id);
        } elseif ($action === 'contact_merge') {
            $keepId = (int)($_POST['keep_id'] ?? $manageId);
            MessagesContacts::merge($uid, $keepId, (int)($_POST['drop_id'] ?? 0));
            redirect($tab === 'manage' || $manageId > 0
                ? '/messages/contacts?tab=manage&id=' . $keepId
                : '/messages/contacts?tab=merge');
        } elseif ($action === 'contact_split') {
            $newId = MessagesContacts::split($uid, (int)($_POST['link_id'] ?? 0));
            redirect('/messages/contacts?tab=manage&id=' . $newId);
        } elseif ($action === 'contact_unlink') {
            MessagesContacts::detachChat($uid, (int)($_POST['chat_id'] ?? 0), $manageId);
            redirect('/messages/contacts?tab=manage&id=' . $manageId);
        } elseif ($action === 'contact_link_client') {
            MessagesContacts::linkClient($uid, $manageId, (int)($_POST['client_id'] ?? 0));
            redirect('/messages/contacts?tab=manage&id=' . $manageId);
        } elseif ($action === 'contact_create_client') {
            $clientId = MessagesClients::createAndLink($uid, $manageId);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'client_id' => $clientId, 'contact_id' => $manageId]);
            }
            redirect('/messages/contacts?tab=manage&id=' . $manageId);
        } elseif ($action === 'contact_import') {
            $file = $_FILES['book'] ?? null;
            if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
                throw new InvalidArgumentException(t('messages.err.import'));
            }
            $result = MessagesContacts::importFile($uid, (string)$file['tmp_name'], (string)($file['name'] ?? ''));
            redirect('/messages/contacts?tab=import&created=' . (int)$result['created'] . '&updated=' . (int)$result['updated']);
        } elseif ($action === 'names_refresh') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            set_time_limit(180);
            MessagesContacts::repairPhoneNames($uid);
            redirect('/messages/contacts');
        } elseif ($action !== '') {
            throw new InvalidArgumentException(t('messages.err.action'));
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

if (isset($_GET['created']) || isset($_GET['updated'])) {
    $importFlash = t('messages.contacts.import_done', [
        'created' => (string)(int)($_GET['created'] ?? 0),
        'updated' => (string)(int)($_GET['updated'] ?? 0),
    ]);
}
MessagesContacts::ensureConnectedChats($uid);
$needList = $tab === 'list' || $tab === 'merge' || ($tab === 'manage' && $manageId < 1) || AgentHttp::wantsJson();
if ($needList && $tab === 'list' && $scope === 'chats' && !AgentHttp::wantsJson()) {
    $contacts = MessagesContacts::listWithChats($uid, $q);
} else {
    $contacts = $needList ? MessagesContacts::list($uid, $tab === 'merge' ? '' : $q) : [];
}
if ($contacts !== [] && ($tab === 'list' || ($tab === 'manage' && $manageId < 1) || AgentHttp::wantsJson())) {
    $ids = [];
    foreach ($contacts as $contact) {
        $ids[] = (int)$contact['ID'];
    }
    $linksByContact = MessagesContacts::linksForContacts($uid, $ids);
    foreach ($contacts as &$contact) {
        $channels = [];
        foreach ($linksByContact[(int)$contact['ID']] ?? [] as $link) {
            $channels[] = [
                'provider' => (string)$link['PROVIDER'],
                'label' => MessagesUi::channelLabel((string)$link['PROVIDER']),
                'account_id' => (int)$link['ACCOUNT_ID'],
                'chat_id' => (int)$link['CHAT_ID'],
                'peer_ext' => (string)$link['PEER_EXT'],
            ];
        }
        $contact['channels'] = $channels;
    }
    unset($contact);
}
$duplicateGroups = ($tab === 'merge' || AgentHttp::wantsJson()) ? MessagesContacts::duplicateGroups($uid) : [];
$phoneNames = 0;
if ($tab === 'list') {
    foreach (MessagesContacts::list($uid) as $row) {
        if (MessagesContacts::looksLikePhone((string)$row['NAME'])) {
            $phoneNames++;
        }
    }
}
$manage = $manageId > 0 ? MessagesContacts::find($uid, $manageId) : null;
$manageLinks = is_array($manage) ? MessagesContacts::links($uid, $manageId) : [];
$manageDuplicates = is_array($manage) ? MessagesContacts::duplicates($uid, $manageId) : [];
$clientQuery = trim((string)($_GET['client_q'] ?? ''));
$clientChoices = $clientQuery !== '' ? MessagesContacts::clientChoices($clientQuery) : [];
$linkedClient = null;
if (is_array($manage) && (int)$manage['CLIENT_ID'] > 0 && class_exists('ClientsRepository', false)) {
    $linkedClient = ClientsRepository::find((int)$manage['CLIENT_ID']);
}
$others = ($tab === 'manage' && is_array($manage)) || $tab === 'merge' ? MessagesContacts::list($uid) : [];
$bulkFlash = BulkActions::consumeFlash();
if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'contacts' => $contacts,
        'duplicate_groups' => $duplicateGroups,
        'contact' => $manage,
    ]);
}
View::render('contacts', [
    'title' => t('messages.contacts.title'),
    'contacts' => $contacts,
    'duplicateGroups' => $duplicateGroups,
    'phoneNames' => $phoneNames,
    'tab' => $tab,
    'scope' => $scope,
    'q' => $q,
    'error' => $error,
    'importFlash' => $importFlash,
    'bulkFlash' => $bulkFlash,
    'manage' => $manage,
    'manageLinks' => $manageLinks,
    'manageDuplicates' => $manageDuplicates,
    'others' => $others,
    'clientQuery' => $clientQuery,
    'clientChoices' => $clientChoices,
    'linkedClient' => $linkedClient,
    'clientsOn' => MessagesClients::ready(),
    'clientsCanCreate' => MessagesClients::canCreate(),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('messages.menu.contacts'), 'current' => true],
    ]),
], 'layout', 'messages');
