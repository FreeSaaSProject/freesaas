<?php
declare(strict_types=1);

final class SmsDrain
{
    /** @return array{processed:int,sent:int,errors:int,status:int} */
    public static function run(int $limit = 20): array
    {
        $out = ['processed' => 0, 'sent' => 0, 'errors' => 0, 'status' => 0];
        $provider = SmsConfig::provider();
        $client = $provider !== '' ? SmsProviders::client($provider) : null;
        foreach (SmsSendsRepository::claimPending($limit) as $row) {
            $out['processed']++;
            $id = (int)$row['ID'];
            if ($client === null || !method_exists($client, 'send')) {
                SmsSendsRepository::mark($id, SmsSendsRepository::STATUS_ERROR, 'no sms provider');
                $out['errors']++;
                continue;
            }
            try {
                $res = $client->send((string)$row['PHONE'], (string)$row['TEXT'], [
                    'sender' => SmsConfig::get('sender'),
                    'client_id' => (string)$id,
                ]);
            } catch (Throwable $e) {
                $res = ['ok' => false, 'error' => $e->getMessage(), 'id' => ''];
            }
            if (!empty($res['ok'])) {
                SmsSendsRepository::mark($id, SmsSendsRepository::STATUS_SENT, '', (string)($res['id'] ?? ''));
                $out['sent']++;
            } else {
                SmsSendsRepository::mark($id, SmsSendsRepository::STATUS_ERROR, (string)($res['error'] ?? 'send failed'));
                $out['errors']++;
            }
        }
        $out['status'] = self::refreshStatuses(50);
        return $out;
    }

    public static function refreshStatuses(int $limit = 50): int
    {
        $n = 0;
        $provider = SmsConfig::provider();
        $client = $provider !== '' ? SmsProviders::client($provider) : null;
        if ($client === null || !method_exists($client, 'status')) {
            return 0;
        }
        foreach (SmsSendsRepository::listSentForStatus($limit) as $row) {
            try {
                $st = $client->status((string)$row['PROVIDER_MSG_ID']);
            } catch (Throwable $e) {
                continue;
            }
            $state = (string)($st['state'] ?? '');
            if (in_array($state, ['delivered', 'delivery error', 'smsc reject', 'failed'], true)) {
                if ($state !== 'delivered') {
                    SmsSendsRepository::mark((int)$row['ID'], SmsSendsRepository::STATUS_ERROR, $state);
                }
                $n++;
            }
        }
        return $n;
    }
}
