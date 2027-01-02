#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Improvement-journal candidates from git history (input for module.json `majorChanges`).
 *
 * For every commit that changes a module's `version` in modules/<id>/module.json, emits one candidate per module:
 * commit date, subject, version from -> to, kind of files touched, and the Russian UI strings the commit added to
 * modules/<id>/lang/ru.php (hints for writing the human wording). Big multi-module commits are split per module.
 * Housekeeping commits (chore/ci/docs/deps) and module changes that only touch lang/css/docs are marked `skip`.
 *
 *   php bin/changelog-from-git.php --since=2026-11-20 [--all|--patch] [--module=id] [--format=json|text] [--out=path]
 *
 * Default output: var/changelog/candidates.json (gitignored). Wording is written by a human or an agent;
 * see modules/advisor/docs/agent.md («Improvements journal»).
 */

$root = dirname(__DIR__);
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (strpos($a, '--') === 0) {
        $kv = explode('=', substr($a, 2), 2);
        $opts[$kv[0]] = $kv[1] ?? '1';
    }
}
$since = (string)($opts['since'] ?? date('Y-m-d', strtotime('-30 days')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
    fwrite(STDERR, "Bad --since (expected YYYY-MM-DD)\n");
    exit(2);
}
$onlyModule = (string)($opts['module'] ?? '');
$showAll = isset($opts['all']);
$format = (string)($opts['format'] ?? 'json');

function git(string $root, string $args): string
{
    $out = shell_exec('git -C ' . escapeshellarg($root) . ' ' . $args . ' 2>/dev/null');
    return is_string($out) ? $out : '';
}

$skipSubject = '/^(chore|ci|docs|build|test|style)(\(|:|!)|^fix\(ci\)|^Merge |dependabot|^chore\(deps\)/i';

// 1. commits -> files touched (per module)
$commits = [];
$log = git($root, 'log --no-merges --since=' . escapeshellarg($since) . ' --date=short --format=%x1e%H%x1f%ad%x1f%s --name-only -- modules');
foreach (explode("\x1e", $log) as $block) {
    $block = trim($block, "\n");
    if ($block === '') {
        continue;
    }
    $lines = explode("\n", $block);
    [$hash, $date, $subject] = array_pad(explode("\x1f", array_shift($lines), 3), 3, '');
    $files = [];
    foreach ($lines as $f) {
        if (preg_match('#^modules/([^/]+)/(.+)$#', trim($f), $m)) {
            $files[$m[1]][] = $m[2];
        }
    }
    $commits[$hash] = ['date' => $date, 'subject' => $subject, 'files' => $files];
}

// 2. version changes and added ru strings, from one patch pass limited to the two interesting files
$patch = git($root, 'log --no-merges --since=' . escapeshellarg($since)
    . ' -U0 --format=%x1e%H -- ' . escapeshellarg('modules/*/module.json') . ' ' . escapeshellarg('modules/*/lang/ru.php'));
$versions = [];
$ruAdded = [];
foreach (explode("\x1e", $patch) as $block) {
    $block = ltrim($block, "\n");
    if ($block === '') {
        continue;
    }
    $lines = explode("\n", $block);
    $hash = trim((string)array_shift($lines));
    $module = '';
    $file = '';
    foreach ($lines as $ln) {
        if (strpos($ln, '+++ ') === 0 || strpos($ln, '--- ') === 0) {
            if (preg_match('#modules/([^/]+)/(module\.json|lang/ru\.php)$#', $ln, $m)) {
                $module = $m[1];
                $file = $m[2];
            } elseif (strpos($ln, '+++ ') === 0 && $ln !== '+++ /dev/null') {
                $module = '';
            }
            continue;
        }
        if ($module === '' || $ln === '') {
            continue;
        }
        if ($file === 'module.json' && preg_match('/^([+-])\s+"version":\s*"([^"]+)"/', $ln, $m)) {
            $versions[$hash][$module][$m[1] === '-' ? 'from' : 'to'] = $m[2];
        } elseif ($file === 'lang/ru.php' && $ln[0] === '+' && preg_match("/^\\+\\s+'([^']+)'\\s*=>\\s*'(.*)',?\\s*\$/", $ln, $m)) {
            $ruAdded[$hash][$module][] = $m[1] . ' = ' . stripcslashes($m[2]);
        }
    }
}

// 3. candidates
$out = [];
foreach ($versions as $hash => $mods) {
    if (!isset($commits[$hash])) {
        continue;
    }
    $c = $commits[$hash];
    foreach ($mods as $module => $v) {
        if ($onlyModule !== '' && $module !== $onlyModule) {
            continue;
        }
        $to = (string)($v['to'] ?? '');
        $from = (string)($v['from'] ?? '');
        if ($to === '' || $to === $from) {
            continue;
        }
        $files = $c['files'][$module] ?? [];
        $kinds = [];
        foreach ($files as $f) {
            if (preg_match('#^(pages|views|lib|migrations|migrators|bootstrap\.php|workers)#', $f)) {
                $kinds['code'] = true;
            } elseif (preg_match('#^lang/#', $f)) {
                $kinds['lang'] = true;
            } elseif (preg_match('#^assets/#', $f)) {
                $kinds['assets'] = true;
            } elseif ($f !== 'module.json') {
                $kinds['other'] = true;
            }
        }
        $skip = '';
        if (preg_match($skipSubject, $c['subject'])) {
            $skip = 'housekeeping subject';
        } elseif (!isset($kinds['code'])) {
            $skip = 'no code files touched (lang/assets/docs only)';
        }
        $strings = array_slice($ruAdded[$hash][$module] ?? [], 0, 25);
        // Signals that a version bump is user-visible: new module, module named in the subject, >=3 new UI strings.
        // A bare minor/patch bump with code only is usually a fix or a mass bump (listed with --patch).
        $signals = [];
        if ($from === '') {
            $signals[] = 'new_module';
        } else {
            $a = explode('.', $from);
            $b = explode('.', $to);
            if (($a[0] ?? '') !== ($b[0] ?? '') || ($a[1] ?? '') !== ($b[1] ?? '')) {
                $signals[] = 'minor_bump';
            }
        }
        if (count($strings) >= 3) {
            $signals[] = 'new_ru_strings';
        }
        $q = preg_quote($module, '/');
        if (preg_match('/(?<![a-z_])' . $q . '\s+\d+\.\d+|(?<![a-z_])' . $q . ':|^' . $q . '\b|\(' . $q . '\)/i', $c['subject'])) {
            $signals[] = 'named_in_subject';
        }
        $strong = array_diff($signals, ['minor_bump']);
        if ($skip === '' && $strong === []) {
            $skip = 'patch bump without visible signals (use --patch to include)';
        }
        if ($skip !== '' && !$showAll && !(isset($opts['patch']) && strpos($skip, 'patch bump') === 0)) {
            continue;
        }
        $out[] = [
            'module' => $module,
            'date' => $c['date'],
            'commit' => substr($hash, 0, 8),
            'subject' => $c['subject'],
            'version_from' => $from,
            'version_to' => $to,
            'new_module' => $from === '',
            'files' => count($files),
            'touched' => array_keys($kinds),
            'signals' => $signals,
            'ru_strings_added' => $strings,
            'skip' => $skip,
        ];
    }
}
usort($out, static function (array $a, array $b): int {
    return [$a['module'], $a['date'], $a['version_to']] <=> [$b['module'], $b['date'], $b['version_to']];
});

if ($format === 'text') {
    foreach ($out as $r) {
        printf("%-18s %s %-8s %s -> %s  %s%s\n", $r['module'], $r['date'], $r['commit'], $r['version_from'] ?: '-', $r['version_to'], $r['subject'], $r['skip'] !== '' ? '  [skip: ' . $r['skip'] . ']' : '');
    }
    fwrite(STDERR, count($out) . " candidates since {$since}\n");
    exit(0);
}

$path = (string)($opts['out'] ?? $root . '/var/changelog/candidates.json');
if (!is_dir(dirname($path))) {
    mkdir(dirname($path), 0775, true);
}
file_put_contents($path, json_encode(['since' => $since, 'candidates' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
fwrite(STDERR, count($out) . " candidates since {$since} -> {$path}\n");
