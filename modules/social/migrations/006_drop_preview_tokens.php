<?php
declare(strict_types=1);

/**
 * Preview share links are stateless (signed tokens); drop the short-lived table of the first iteration.
 */
return static function (PDO $pdo): void {
    $pdo->exec('DROP TABLE IF EXISTS `base_social_preview_tokens`');
};
