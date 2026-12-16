<?php
declare(strict_types=1);

final class YandexDirectSync
{
    /**
     * Pull one account (live API). Without a token nothing is pulled and last_sync is untouched.
     *
     * @return array{ok:bool,skipped?:int,months?:int,message:string}
     */
    public static function syncAccount(array $account): array
    {
        $id = (int)($account['ID'] ?? 0);
        $token = YandexDirectRepository::tokenFor($account);
        if ($token === '') {
            return ['ok' => false, 'skipped' => 1, 'message' => 'no token'];
        }
        $res = YandexDirectClient::fetchMonths((string)($account['LOGIN'] ?? ''), $token, YandexDirectConfig::syncMonths());
        if (!$res['ok']) {
            YandexDirectRepository::markSync($id, false, $res['status'] . ': ' . $res['message']);
            return ['ok' => false, 'message' => $res['message']];
        }
        $n = 0;
        foreach ($res['months'] as $ym => $m) {
            $r = YandexDirectRepository::upsertMonth($id, (string)$ym, $m['spend'], $m['clicks'], $m['impressions'], 'api');
            if (!empty($r['ok'])) {
                $n++;
            }
        }
        YandexDirectRepository::markSync($id, true, 'ok, months: ' . $n);
        return ['ok' => true, 'months' => $n, 'message' => 'ok'];
    }

    /** @return array{ok:bool,synced:int,failed:int,skipped:int,message:string} */
    public static function syncAll(?int $onlyId = null): array
    {
        $synced = $failed = $skipped = 0;
        foreach (YandexDirectRepository::listAccounts() as $a) {
            if (empty($a['ENABLED']) || ($onlyId !== null && (int)$a['ID'] !== $onlyId)) {
                continue;
            }
            $r = self::syncAccount($a);
            if (!empty($r['skipped'])) {
                $skipped++;
            } elseif (!empty($r['ok'])) {
                $synced++;
            } else {
                $failed++;
            }
        }
        return [
            'ok' => $failed === 0,
            'synced' => $synced,
            'failed' => $failed,
            'skipped' => $skipped,
            'message' => "synced=$synced failed=$failed skipped=$skipped",
        ];
    }
}
