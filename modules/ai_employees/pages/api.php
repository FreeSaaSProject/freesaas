<?php
declare(strict_types=1);

/**
 * Entry for every employee self-operation route. $aiEmpOp is set by the route closure in bootstrap.php.
 * Reached through MCP / /llm/api/tools/call (bearer fsae_ token) — never by a human session.
 */
/** @var string $aiEmpOp */
AiEmpOps::run(static function () use ($aiEmpOp): void {
    AiEmpApi::handle((string)$aiEmpOp);
});
