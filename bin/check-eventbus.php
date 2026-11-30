#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * EventBus: emit chain order and `EventBus::without()` (listeners muted inside, restored after, also on throw).
 * Uses private event names only; no DB.
 * Exit: 0 ok, 1 fail.
 */
require_once dirname(__DIR__) . '/app/EventBus.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

$a = 'zz.eventbus.check.a';
$b = 'zz.eventbus.check.b';
$none = 'zz.eventbus.check.none';
EventBus::on($a, static fn($p) => $p . '1');
EventBus::on($a, static fn($p) => $p . '2');
EventBus::on($b, static fn($p) => $p . 'b');

$assert(EventBus::emit($a, 'x') === 'x12', 'emit: listeners run in registration order');
$assert(EventBus::emit($none, 'x') === 'x', 'emit: no listeners → payload unchanged');

$inside = EventBus::without([$a, $none], static function () use ($a, $b): array {
    EventBus::on($a, static fn($p) => $p . 'tmp');
    return [EventBus::emit($a, 'x'), EventBus::emit($b, 'x')];
});
$assert($inside[0] === 'xtmp', 'without: muted event has only listeners added inside');
$assert($inside[1] === 'xb', 'without: other events keep their listeners');
$assert(EventBus::emit($a, 'x') === 'x12', 'without: listeners restored, inside additions dropped');
$assert(EventBus::emit($none, 'x') === 'x', 'without: event without listeners stays empty');

try {
    EventBus::without([$a], static function (): void {
        throw new RuntimeException('boom');
    });
    $assert(false, 'without: exception propagates');
} catch (RuntimeException $e) {
    $assert($e->getMessage() === 'boom', 'without: exception propagates');
}
$assert(EventBus::emit($a, 'x') === 'x12', 'without: listeners restored after an exception');

echo $failed === 0 ? "check-eventbus: OK\n" : "check-eventbus: FAILED ($failed)\n";
exit($failed === 0 ? 0 : 1);
