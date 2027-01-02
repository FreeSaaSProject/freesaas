<?php
declare(strict_types=1);

/**
 * Message hub scope.
 * By default each staff user sees only their own rows. SUPERADMIN_ACCESS does not open another person's chats.
 * An owner can publish their mailbox: then any user with messages.view may open it.
 */
final class MessagesOwner
{
    public const PREF_AGENT_SEND = 'messages.agent_send';
    public const PREF_SHARED = 'messages.shared';
    public const PREF_WORK = 'messages.work_mailbox';
    private const SESSION_MAILBOX = 'messages_mailbox';

    private static ?int $mailboxId = null;
    private static bool $forceOwn = false;

    public static function actorId(): int
    {
        $id = Auth::userId();
        if ($id < 1) {
            throw new RuntimeException(t('messages.err.auth'));
        }
        return $id;
    }

    /** Mailbox whose chats the current request works with. */
    public static function userId(): int
    {
        if (self::$forceOwn) {
            return self::actorId();
        }
        if (self::$mailboxId === null) {
            self::$mailboxId = self::resolveMailbox();
        }
        return self::$mailboxId;
    }

    /** Settings stay on the signed-in user's own connections. */
    public static function useOwnMailbox(): void
    {
        self::$forceOwn = true;
        self::$mailboxId = self::actorId();
    }

    public static function canUse(): bool
    {
        return Auth::check() && Auth::can('messages.view');
    }

    public static function isShared(int $userId): bool
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return false;
        }
        return UserPrefsRepository::get($userId, self::PREF_SHARED) === '1';
    }

    public static function setShared(int $userId, bool $on): void
    {
        if ($userId !== self::actorId()) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        if (!class_exists('UserPrefsRepository', false)) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        UserPrefsRepository::set($userId, self::PREF_SHARED, $on ? '1' : '0');
    }

    public static function canOpenMailbox(int $actorId, int $mailboxId): bool
    {
        if ($actorId < 1 || $mailboxId < 1) {
            return false;
        }
        if ($mailboxId === $actorId) {
            return true;
        }
        return Auth::can('messages.view') && self::isShared($mailboxId);
    }

    public static function viewingShared(): bool
    {
        $mailbox = self::userId();
        return self::isShared($mailbox);
    }

    public static function viewingOther(): bool
    {
        return self::userId() !== self::actorId();
    }

    /**
     * Shared mailboxes the current user may open, including their own when they published it.
     *
     * @return list<array{id:int,name:string}>
     */
    public static function sharedMailboxes(): array
    {
        if (!class_exists('UserPrefsRepository', false) || !Database::tableExists('base_users')) {
            return [];
        }
        $ids = [];
        foreach (UserPrefsRepository::users(self::PREF_SHARED) as $userId => $value) {
            if ((string)$value === '1' && (int)$userId > 0) {
                $ids[] = (int)$userId;
            }
        }
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT id, name, login FROM base_users WHERE enabled = '1' AND id IN ($ph) ORDER BY name, login"
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $name = trim((string)($row['name'] ?? ''));
            if ($name === '') {
                $name = (string)($row['login'] ?? '');
            }
            $out[] = ['id' => (int)$row['id'], 'name' => $name];
        }
        return $out;
    }

    public static function mailboxName(int $userId): string
    {
        foreach (self::sharedMailboxes() as $row) {
            if ((int)$row['id'] === $userId) {
                return (string)$row['name'];
            }
        }
        if ($userId < 1 || !Database::tableExists('base_users')) {
            return '';
        }
        $st = Database::pdo()->prepare('SELECT name, login FROM base_users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return '';
        }
        $name = trim((string)($row['name'] ?? ''));
        return $name !== '' ? $name : (string)($row['login'] ?? '');
    }

    public static function workMailbox(int $userId): int
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return 0;
        }
        return (int)(UserPrefsRepository::get($userId, self::PREF_WORK) ?? 0);
    }

    public static function setWorkMailbox(int $userId, int $mailboxId): void
    {
        if ($userId < 1 || !class_exists('UserPrefsRepository', false)) {
            return;
        }
        if ($mailboxId > 0 && $mailboxId !== $userId && !self::isShared($mailboxId)) {
            $mailboxId = 0;
        }
        UserPrefsRepository::set($userId, self::PREF_WORK, $mailboxId > 0 ? (string)$mailboxId : '');
    }

    /**
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    public static function requireOwned(?array $row): array
    {
        if ($row === null) {
            throw new InvalidArgumentException(t('messages.err.not_found'));
        }
        $owner = (int)($row['USER_ID'] ?? $row['user_id'] ?? 0);
        if ($owner !== self::userId()) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        return $row;
    }

    public static function externalBearer(): bool
    {
        return class_exists('BearerAuth', false) && BearerAuth::hasBearerHeader();
    }

    public static function agentSendAllowed(): bool
    {
        if (!class_exists('UserPrefsRepository', false)) {
            return false;
        }
        return UserPrefsRepository::get(self::userId(), self::PREF_AGENT_SEND) === '1';
    }

    public static function actorAgentSendAllowed(): bool
    {
        if (!class_exists('UserPrefsRepository', false)) {
            return false;
        }
        return UserPrefsRepository::get(self::actorId(), self::PREF_AGENT_SEND) === '1';
    }

    public static function setAgentSend(bool $on): void
    {
        if (!class_exists('UserPrefsRepository', false)) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        UserPrefsRepository::set(self::actorId(), self::PREF_AGENT_SEND, $on ? '1' : '0');
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function stampJob(array $job): array
    {
        $job['messages_mailbox'] = self::userId();
        return $job;
    }

    /** @param array<string,mixed> $job */
    public static function jobUserId(array $job): int
    {
        $mailbox = (int)($job['messages_mailbox'] ?? 0);
        $actor = self::actorId();
        if ($mailbox > 0 && self::canOpenMailbox($actor, $mailbox)) {
            return $mailbox;
        }
        return self::userId();
    }

    /** External MCP may send only after the mailbox owner turns the mode on. The in-app assistant still confirms. */
    public static function assertAgentMaySend(): void
    {
        if (self::externalBearer() && !self::agentSendAllowed()) {
            throw new RuntimeException(t('messages.err.mcp_confirm'));
        }
    }

    private static function resolveMailbox(): int
    {
        $actor = self::actorId();
        $requested = self::requestedMailbox();
        if ($requested !== null) {
            if ($requested < 1) {
                $requested = $actor;
            }
            if (!self::canOpenMailbox($actor, $requested)) {
                throw new RuntimeException(t('messages.err.forbidden'));
            }
            self::rememberMailbox($requested);
            return $requested;
        }
        $sessionId = self::sessionMailbox();
        if ($sessionId > 0 && self::canOpenMailbox($actor, $sessionId)) {
            return $sessionId;
        }
        $bound = self::workMailbox($actor);
        if ($bound > 0 && self::canOpenMailbox($actor, $bound)) {
            self::rememberMailbox($bound);
            return $bound;
        }
        return $actor;
    }

    private static function requestedMailbox(): ?int
    {
        if (isset($_GET['owner_id'])) {
            return (int)$_GET['owner_id'];
        }
        if (isset($_POST['owner_id'])) {
            return (int)$_POST['owner_id'];
        }
        return null;
    }

    private static function sessionMailbox(): int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return 0;
        }
        return (int)($_SESSION[self::SESSION_MAILBOX] ?? 0);
    }

    private static function rememberMailbox(int $mailboxId): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION[self::SESSION_MAILBOX] = $mailboxId;
    }
}
