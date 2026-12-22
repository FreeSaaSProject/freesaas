<?php
declare(strict_types=1);
$dir=__DIR__;
foreach ([
    'UpdateFs.php',
    'UpdateConfig.php',
    'UpdateVersions.php',
    'UpdateGithub.php',
    'UpdateTrust.php',
    'UpdateOverlay.php',
    'UpdateManifest.php',
    'UpdateConflicts.php',
    'UpdateRollback.php',
    'UpdateCatalog.php',
    'UpdateCheck.php',
    'UpdateApply.php',
    'UpdateLocalPackage.php',
] as $f) {
    require_once $dir . '/' . $f;
}
