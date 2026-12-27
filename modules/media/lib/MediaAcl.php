<?php
declare(strict_types=1);

final class MediaAcl
{
    public static function canAccessOwner(string $ownerTable, int $ownerId): bool
    {
        $ownerTable = MediaOwners::normalizeTable($ownerTable);
        if (!MediaOwners::isRegistered($ownerTable)) {
            return false;
        }
        if (MediaOwners::isLibrary($ownerTable)) {
            return Auth::check() && (
                Auth::capability('SUPERADMIN_ACCESS')
                || Auth::can('media.manage')
                || Auth::can('media.upload')
            );
        }
        if ($ownerId < 1) {
            return false;
        }
        if (!Auth::check()) {
            return false;
        }
        if (Auth::capability('SUPERADMIN_ACCESS') && !MediaOwners::isOwnerOnly($ownerTable)) {
            return true;
        }
        $payload = EventBus::emit('media.owner.acl', [
            'owner_table' => $ownerTable,
            'owner_id' => $ownerId,
            'user_id' => Auth::userId(),
            'allowed' => false,
        ]);
        return !empty($payload['allowed']);
    }

    public static function canAccessAttachment(array $row): bool
    {
        return self::canAccessOwner(
            (string)($row['owner_table'] ?? ''),
            (int)($row['owner_id'] ?? 0)
        );
    }

    public static function canUploadOwner(string $ownerTable, int $ownerId): bool
    {
        $ownerTable = MediaOwners::normalizeTable($ownerTable);
        if (!MediaOwners::isRegistered($ownerTable)) {
            return false;
        }
        if (!self::canAccessOwner($ownerTable, $ownerId)) {
            return false;
        }
        if (Auth::capability('SUPERADMIN_ACCESS')) {
            return true;
        }
        $perm = MediaOwners::uploadPermission($ownerTable);
        if ($perm !== '' && Auth::can($perm)) {
            return true;
        }
        if ($ownerTable === 'base_procedures') {
            return Auth::can('procedures.edit');
        }
        if ($ownerTable === 'base_news') {
            $news = NewsRepository::find($ownerId);
            return $news !== null && NewsRepository::canEdit($news, Auth::userId());
        }
        if (MediaOwners::isLibrary($ownerTable)) {
            return Auth::can('media.upload') || Auth::can('media.manage');
        }
        // Fall back: EventBus may have allowed access; require an upload permission if set.
        return $perm === '';
    }
}
