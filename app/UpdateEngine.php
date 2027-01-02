<?php
declare(strict_types=1);

/** Self-update engine facade (app/Update/*). */
final class UpdateEngine
{
    public static function updatesIniPath(): string
    {
        return UpdateConfig::updatesIniPath();
    }

    public static function exampleIniPath(): string
    {
        return UpdateConfig::exampleIniPath();
    }

    public static function statePath(): string
    {
        return UpdateFs::statePath();
    }

    public static function workDir(): string
    {
        return UpdateFs::workDir();
    }

    public static function sources(): array
    {
        return UpdateConfig::sources();
    }

    public static function privateModuleIds(): array
    {
        return UpdateConfig::privateModuleIds();
    }

    public static function packageLabel(string $target): string
    {
        return UpdateVersions::packageLabel($target);
    }

    public static function coreSource(): ?array
    {
        return UpdateConfig::coreSource();
    }

    public static function fetchRemoteCatalog(bool $force = false): array
    {
        return UpdateCatalog::fetchRemoteCatalog($force);
    }

    public static function availableToInstall(bool $forceRefresh = false, bool $includeDismissed = false): array
    {
        return UpdateCatalog::availableToInstall($forceRefresh, $includeDismissed);
    }

    public static function dismissedToInstall(): array
    {
        return UpdateCatalog::dismissedToInstall();
    }

    public static function dismissAvailable(string $id): array
    {
        return UpdateCatalog::dismissAvailable($id);
    }

    public static function restoreAvailable(string $id): array
    {
        return UpdateCatalog::restoreAvailable($id);
    }

    /** @return array{ok:bool,dismissed:list<string>,count:int,http:int} */
    public static function dismissAllAvailable(): array
    {
        return UpdateCatalog::dismissAllAvailable();
    }

    public static function installModule(string $id): array
    {
        return UpdateCatalog::installModule($id);
    }

    /**
     * Import a local zip (module / theme, plus kinds claimed by modules). No GitHub channel.
     *
     * @param array{kinds?:list<string>} $opts
     * @return array{ok:bool,kind?:string,id?:string,version?:string,files_copied?:int,error?:string,http:int}
     */
    public static function importLocalPackage(string $zipPath, array $opts = []): array
    {
        return UpdateLocalPackage::import($zipPath, $opts);
    }

    /**
     * @return array{ok:bool,path?:string,filename?:string,kind?:string,id?:string,error?:string,http:int}
     */
    public static function exportLocalPackage(string $kind, string $id): array
    {
        return UpdateLocalPackage::export($kind, $id);
    }

    public static function frozenModules(): array
    {
        return UpdateConfig::frozenModules();
    }

    public static function conflicts(): array
    {
        return UpdateConflicts::listAll();
    }

    public static function resolveConflict(?string $path, string $take, bool $all = false): array
    {
        return UpdateConflicts::resolve($path, $take, $all);
    }

    public static function versionJsonPath(string $target): string
    {
        return UpdateVersions::versionJsonPath($target);
    }

    public static function localVersion(string $target): string
    {
        return UpdateVersions::localVersion($target);
    }

    public static function bumpVersion(string $id, string $mode = 'patch', ?string $set = null): array
    {
        return UpdateVersions::bumpVersion($id, $mode, $set);
    }

    public static function repoFromUrl(string $url): string
    {
        return UpdateVersions::repoFromUrl($url);
    }

    public static function moduleHints(): array
    {
        return UpdateCatalog::moduleHints();
    }

    public static function discoverPackages(?string $target = null): array
    {
        return UpdateCheck::discoverPackages($target);
    }

    public static function resolvePackages(?string $target = null, bool $onlyNewer = false): array
    {
        return UpdateCheck::resolvePackages($target, $onlyNewer);
    }

    public static function status(): array
    {
        return UpdateCheck::status();
    }

    public static function coreSettings(): array
    {
        return UpdateConfig::coreSettings();
    }

    public static function saveCoreSettings(array $in): void
    {
        UpdateConfig::saveCoreSettings($in);
    }

    /** Core source points to a repo / manifest. */
    public static function coreSourceFilled(): bool
    {
        return UpdateConfig::coreSourceFilled();
    }

    /** Fill an empty core source with the canonical repo (see UpdateConfig::DEFAULT_CORE_REPO). */
    public static function fillDefaultCore(): void
    {
        UpdateConfig::fillDefaultCore();
    }

    public static function defaultCoreRepo(): string
    {
        return UpdateConfig::DEFAULT_CORE_REPO;
    }

    /** Private [module.<id>] / [theme.<id>] sources, tokens masked. */
    public static function externalSources(): array
    {
        return UpdateConfig::externalSources();
    }

    public static function saveExternalSource(array $in): array
    {
        return UpdateConfig::saveExternalSource($in);
    }

    public static function deleteExternalSource(string $kind, string $id): bool
    {
        return UpdateConfig::deleteExternalSource($kind, $id);
    }

    /** Signature policy + trusted key fingerprints (no key material). @return array<string,mixed> */
    public static function trustStatus(): array
    {
        return UpdateTrust::status();
    }

    /**
     * Change the signature policy: verify=off|warn|enforce, add_key=<base64 public key>, remove_key=<key id>.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed> trustStatus()
     */
    public static function saveTrust(array $in): array
    {
        UpdateConfig::saveTrust($in);
        return UpdateTrust::status();
    }

    public static function check(?string $target = null): array
    {
        return UpdateCheck::check($target);
    }

    public static function checkJobStart(?string $target = null): array
    {
        return UpdateCheck::checkJobStart($target);
    }

    public static function checkJobTick(string $id): array
    {
        return UpdateCheck::checkJobTick($id);
    }

    public static function apply(?string $target = null, bool $migrate = true, bool $dbBackup = false): array
    {
        return UpdateApply::apply($target, $migrate, $dbBackup);
    }

    public static function jobStart(?string $target = null, bool $migrate = true, bool $dbBackup = false): array
    {
        return UpdateApply::jobStart($target, $migrate, $dbBackup);
    }

    public static function jobGet(string $id): array
    {
        return UpdateApply::jobGet($id);
    }

    public static function jobPublic(array $job): array
    {
        return UpdateApply::jobPublic($job);
    }

    public static function jobCancel(string $id): array
    {
        return UpdateApply::jobCancel($id);
    }

    public static function jobTick(string $id): array
    {
        return UpdateApply::jobTick($id);
    }

}
