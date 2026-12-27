<?php
declare(strict_types=1);

/**
 * Keeps the memory up to date: new messages → facts → their place → repeats and contradictions → overviews that have changed.
 * Every step takes its work from the tables, so a run that broke off (error, spending limit, end of the night) goes on from the same place.
 * By hand it is the LongJob `memory.refresh`, at night the cron job of the same name; when nothing is new no model is called.
 */
final class MemRefresh
{
    public const TYPE = 'memory.refresh';
    /** Hours of the night run, local time. */
    private const NIGHT = [2, 5];
    /** Seconds one cron tick may start new steps. */
    private const TICK = 35;
    /** Value: the profile of the model, empty = off. */
    private const NIGHT_PREF = 'memory.night';
    private const LOG_PREF = 'memory.refresh_log';
    private const STATS = ['new' => 0, 'again' => 0, 'minor' => 0, 'masked' => 0, 'calls' => 0, 'in' => 0, 'out' => 0, 'merged' => 0, 'conflicts' => 0, 'skipped' => 0, 'sorted' => 0, 'built' => 0];

    public static function register(): void
    {
        LongJob::register(self::TYPE, [
            'module' => 'memory',
            'permission' => 'memory.use',
            'defaults' => ['tick_seconds' => 1],
            'agent' => ['mode' => 'tick', 'assistant' => false],
            'on_start' => static fn(array $job): array => ['message' => t('memory.facts.stage.start')] + $job,
            'tick' => [self::class, 'tick'],
        ]);
        Cron::register(self::TYPE, [
            'module' => 'memory',
            'label' => 'memory.cron.refresh',
            'every' => 5,
            'handler' => static fn(): array => self::nightly(),
        ]);
    }

    /** Language of what the model writes into the memory. */
    public static function language(): string
    {
        return ['ru' => 'Russian', 'en' => 'English', 'zh' => 'Chinese'][I18n::locale()] ?? 'Russian';
    }

    // ---- settings and the last run ----------------------------------------------------------

    public static function night(MemScope $scope): string
    {
        return (string)UserPrefsRepository::get($scope->ownerId(), self::NIGHT_PREF);
    }

    public static function setNight(MemScope $scope, string $profile): void
    {
        if ($profile !== '') {
            self::check($scope, $profile);
        }
        UserPrefsRepository::set($scope->ownerId(), self::NIGHT_PREF, $profile);
    }

    /** @return array<string,mixed> dt, error, finished, stats, cost of the last run */
    public static function lastRun(MemScope $scope): array
    {
        $log = UserPrefsRepository::getJson($scope->ownerId(), self::LOG_PREF);

        return (is_array($log) ? $log : []) + ['dt' => 0, 'day' => '', 'error' => '', 'finished' => false, 'stats' => self::STATS, 'cost' => 0.0];
    }

    /** The memory goes to an outside model only with the permission of the owner. */
    private static function check(MemScope $scope, string $profile): void
    {
        $cfg = LlmConfig::resolve($profile);
        if ($cfg === null || $cfg['id'] !== $profile) {
            throw new InvalidArgumentException(t('memory.facts.err.model'));
        }
        if (LlmConfig::isExternal($profile) && !(new MemFacts($scope))->egress()) {
            throw new InvalidArgumentException(t('memory.refresh.err.egress'));
        }
    }

    // ---- one step ---------------------------------------------------------------------------

    /**
     * @param list<int> $chats read these first, whatever has been read before
     * @param array<string,int> $s
     * @return array{done:bool,message:string,progress:int,chats:list<int>}
     */
    public static function step(MemScope $scope, string $profile, array $chats, array &$s): array
    {
        self::check($scope, $profile);
        $lock = 'mem_refresh_' . $scope->ownerId();
        $st = Database::pdo()->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute([$lock]);
        if ((int)$st->fetchColumn() !== 1) {
            throw new RuntimeException(t('memory.refresh.err.busy'));
        }
        try {
            return self::next($scope, $profile, $chats, $s);
        } finally {
            Database::pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    /** @param list<int> $chats @param array<string,int> $s @return array{done:bool,message:string,progress:int,chats:list<int>} */
    private static function next(MemScope $scope, string $profile, array $chats, array &$s): array
    {
        $say = static fn(string $stage, int $progress, array $p = [], array $chats = []): array => ['done' => $stage === 'done', 'message' => t('memory.refresh.stage.' . $stage, $p), 'progress' => $progress, 'chats' => $chats];
        $facts = new MemFacts($scope);
        $facts->index();
        $facts->enclose();
        $chat = $chats[0] ?? MemFactsJob::unread($scope, LlmConfig::isExternal($profile));
        if ($chat > 0) {
            if (MemFactsJob::read($scope, $chat, $profile, $s) && $chats !== []) {
                array_shift($chats);
            }

            return $say('read', 10, ['n' => $s['new'], 'left' => count($chats)], $chats);
        }
        $left = MemFactsJob::sort($scope, $profile, $s);
        if ($left !== null) {
            $s['sorted']++;

            return $say('sort', 40, ['n' => $left]);
        }
        $left = MemFactsJob::sweep($scope, $profile, $s);
        if ($left !== null) {
            return $say('sweep', 60, ['n' => $left]);
        }
        $overview = new MemOverview($scope);
        $project = $overview->stale();
        if ($project === null) {
            return $say('done', 100);
        }
        $ask = static function (string $system, string $text) use ($profile, &$s): array {
            return MemFactsJob::ask($system, $text, $profile, $s);
        };
        $mask = static function (string $text) use ($profile, &$s): string {
            return MemFactsJob::mask($text, $profile, $s);
        };
        if ($overview->build($project, $ask, $mask, (string)(LlmConfig::resolve($profile)['model_chat'] ?? ''))) {
            $s['built']++;
        }

        return $say('build', $project > 0 ? 80 : 95, ['name' => $project > 0 ? (string)((new MemStore($scope))->project($project)['name'] ?? '') : t('memory.overview.general')]);
    }

    /**
     * Step with its cost, written to the log of the owner.
     *
     * @param array<string,mixed> $run stats, cost, chats of the run so far
     * @return array{0:array<string,mixed>,1:array{done:bool,message:string,progress:int,chats:list<int>}}
     */
    private static function counted(MemScope $scope, string $profile, array $run): array
    {
        $uid = $scope->ownerId();
        $before = LlmUsage::spent($uid)['limit_user_month'];
        $r = null;
        try {
            $r = self::step($scope, $profile, $run['chats'], $run['stats']);
            $run['chats'] = $r['chats'];
            $run['error'] = '';
        } catch (RuntimeException | InvalidArgumentException $e) {
            $run['error'] = $e->getMessage();
        }
        $run['cost'] += max(0, LlmUsage::spent($uid)['limit_user_month'] - $before);
        UserPrefsRepository::setJson($uid, self::LOG_PREF, ['dt' => time(), 'finished' => $r !== null && $r['done']] + $run);
        if ($r === null) {
            throw new RuntimeException($run['error']);
        }

        return [$run, $r];
    }

    // ---- by hand ----------------------------------------------------------------------------

    /** @param list<int> $chatIds read these chats once more; empty = only what is new @return array<string,mixed> */
    public static function start(MemScope $scope, array $chatIds, string $profile): array
    {
        self::check($scope, $profile);
        MemFactsJob::again($scope, $chatIds);

        return LongJob::start(self::TYPE, ['profile' => $profile, 'total' => count($chatIds), 'run' => ['chats' => array_values($chatIds), 'stats' => self::STATS, 'cost' => 0.0, 'day' => self::lastRun($scope)['day']]]);
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    public static function tick(array $job): array
    {
        $scope = MemScope::current();
        if ((int)($job['user_id'] ?? 0) !== $scope->ownerId()) {
            throw new RuntimeException(t('memory.err.not_found'));
        }
        ignore_user_abort(true); // a slow answer is saved even when the browser has stopped waiting
        [$job['run'], $r] = self::counted($scope, (string)$job['profile'], $job['run']);
        $job['message'] = $r['message'];
        $job['progress_overall'] = $job['total'] > 0 && $r['chats'] !== [] ? (int)(40 * (1 - count($r['chats']) / $job['total'])) : $r['progress'];

        return $r['done'] ? ['status' => LongJob::STATUS_DONE, 'result' => $job['run']['stats']] + $job : $job;
    }

    // ---- at night ---------------------------------------------------------------------------

    /** Goes on with the owners who have turned the night refresh on, until each is done or stopped by an error for tonight. */
    public static function nightly(?int $hour = null): array
    {
        $hour = $hour ?? (int)date('G');
        $out = ['ok' => true, 'processed' => 0, 'message' => ''];
        if ($hour < self::NIGHT[0] || $hour >= self::NIGHT[1]) {
            return $out;
        }
        $until = microtime(true) + self::TICK;
        foreach (UserPrefsRepository::users(self::NIGHT_PREF) as $uid => $profile) {
            if ($profile === '' || microtime(true) > $until) {
                continue;
            }
            try {
                Auth::runAs((int)$uid, static function () use ($profile, $until, &$out): void {
                    $scope = MemScope::current();
                    $run = self::lastRun($scope);
                    if ($run['day'] !== date('Y-m-d')) {
                        $run = ['day' => date('Y-m-d'), 'stats' => self::STATS, 'cost' => 0.0, 'chats' => [], 'finished' => false, 'error' => ''];
                    } elseif ($run['finished'] || ($run['error'] !== '' && !MemFactsJob::transient($run['error']))) {
                        return;
                    }
                    $run['chats'] = [];
                    do {
                        [$run, $r] = self::counted($scope, $profile, $run);
                        $out['processed']++;
                    } while (!$r['done'] && microtime(true) < $until);
                });
            } catch (Throwable $e) {
                $out['message'] = $e->getMessage(); // written to the log of the owner; the next one still gets the turn
            }
        }

        return $out;
    }
}
