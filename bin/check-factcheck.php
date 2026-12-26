<?php
declare(strict_types=1);

/** Rules of the fact check verdict: verified quotes, independent sources (no network, no database). */
require_once dirname(__DIR__) . '/modules/factcheck/lib/FactCheck.php';

$fail = 0;
$ok = static function (bool $c, string $what) use (&$fail): void {
    if (!$c) {
        $fail++;
        fwrite(STDERR, "FAIL $what\n");
    }
};
$page = static fn (string $url, string $text): array => ['url' => $url, 'title' => '', 'passages' => [$text]];
$mark = static fn (string $stance, string $quote): array => ['stance' => $stance, 'quote' => $quote];
$run = static fn (array $pages, array $marks): string => FactCheck::verdict(FactCheck::evidence($pages, $marks));

$a = $page('https://a.ru/1', 'Высота Западной вершины — 5642 метра.');
$b = $page('https://b.ru/1', "Эльбрус:\nвысота 5642 метра над уровнем моря");
$ok($run([$a, $b], [$mark('supports', 'Западной вершины — 5642 метра'), $mark('supports', 'высота  5642 метра')]) === 'confirmed', 'two sites');
$ok($run([$a, $b], [$mark('contradicts', 'вершины — 5642 метра'), $mark('contradicts', 'высота 5642 метра')]) === 'refuted', 'two against');
$ok($run([$a, $b], [$mark('supports', 'вершины — 5642 метра'), $mark('contradicts', 'высота 5642 метра')]) === 'disputed', 'both sides');
$ok($run([$a, $b], [$mark('supports', 'вершины — 5642 метра'), $mark('supports', 'высота 4810 метров')]) === 'weak', 'invented quote is dropped');
$ok($run([$a, $page('https://www.a.ru/2', 'высота 5642 метра')], [$mark('supports', 'вершины — 5642 метра'), $mark('supports', 'высота 5642 метра')]) === 'weak', 'one site twice');
$ok($run([$page('https://ru.wikipedia.org/wiki/x', 'высота 5642 метра'), $page('https://ru.ruwiki.ru/x', 'имеет высоту 5642 м')], [$mark('supports', 'высота 5642 метра'), $mark('supports', 'имеет высоту 5642 м')]) === 'weak', 'encyclopedia mirrors');
$copy = 'Эльбрус это потухший вулкан на Кавказе и самая высокая вершина России и Европы';
$ok($run([$page('https://c.ru/', $copy), $page('https://d.ru/', $copy)], [$mark('supports', $copy), $mark('supports', $copy)]) === 'weak', 'copied text');
$ok($run([], []) === 'not_found' && $run([$a], [$mark('unrelated', 'вершины — 5642 метра')]) === 'not_found', 'nothing');

echo $fail === 0 ? "OK  fact check rules\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
