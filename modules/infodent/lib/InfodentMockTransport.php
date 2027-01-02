<?php
declare(strict_types=1);

/**
 * Stub XML/BI replies built from Infoclinica.RU spec examples and public demo shape.
 * Change journals stay until ACCEPT so dry-run can be repeated.
 */
final class InfodentMockTransport
{
    /**
     * @return array{ok:bool,body:string,http:int,error?:string}
     */
    public static function xml(string $requestXml): array
    {
        $method = InfodentXml::methodFromXml($requestXml);
        $filial = self::filialFromXml($requestXml);
        $body = match ($method) {
            'GET_FILIAL_LIST' => self::filials(),
            'GET_DEPARTMENT_LIST' => self::departments(),
            'GET_DOCTOR_LIST' => self::doctors($filial),
            'PRICE_LIST' => self::price(),
            'CLIENTS_CHANGE_LIST' => self::clientsChange($filial),
            'CLIENTS_CHANGE_ACCEPT' => self::accept('clients', $requestXml, $filial),
            'CLIENT_INFO' => self::clientInfo($requestXml),
            'CLIENT_ADD' => self::clientAdd(),
            'SCHEDULE_CHANGE_LIST' => self::scheduleChange($filial),
            'SCHEDULE_CHANGE_ACCEPT' => self::accept('schedule', $requestXml, $filial),
            'DOCT_SCHEDULE' => self::doctSchedule($filial),
            'SCHEDULE' => self::scheduleSlots(),
            'SCHEDULE_REC_RESERVE' => self::reserve($requestXml),
            'SCHEDULE_REC_REMOVE' => self::okOut('SCHEDULE_REC_REMOVE', 'Запись снята'),
            'SCHEDULE_REC_CONFIRM' => self::okOut('SCHEDULE_REC_CONFIRM', 'Запись подтверждена'),
            default => self::fail($method !== '' ? $method : 'UNKNOWN', 'stub: unknown method'),
        };
        return ['ok' => true, 'body' => $body, 'http' => 200];
    }

    /**
     * @param list<mixed> $params
     * @return array{ok:bool,success:bool,result?:array<string,mixed>,error?:string}
     */
    public static function bi(string $sql, array $params = []): array
    {
        unset($params);
        $sqlU = strtoupper($sql);
        if (str_contains($sqlU, 'BI_PAYMENTS')) {
            return [
                'ok' => true,
                'success' => true,
                'result' => [
                    'data' => [
                        [
                            'treatcode' => 143434,
                            'paydate' => date('Y-m-d'),
                            'payamount' => 1500.50,
                            'paytype' => 0,
                            'paymethod' => 1,
                            'pcode' => 990003564,
                        ],
                        [
                            'treatcode' => 143435,
                            'paydate' => date('Y-m-d'),
                            'payamount' => 500.00,
                            'paytype' => 1,
                            'paymethod' => 1,
                            'pcode' => 990003564,
                        ],
                    ],
                ],
            ];
        }
        return ['ok' => true, 'success' => true, 'result' => ['data' => []]];
    }

    private static function filials(): string
    {
        return '<GET_FILIAL_LIST_OUT>
    <GETFILIALLIST>
        <FILIAL>1</FILIAL>
        <FNAME>Клиника №1</FNAME>
        <FADDR>Москва, ул. Тверская, д. 1</FADDR>
        <FPHONE>+7(000)000-0001</FPHONE>
        <VIEWINWEB_OUT>1</VIEWINWEB_OUT>
        <TIMEZONE>3</TIMEZONE>
    </GETFILIALLIST>
    <GETFILIALLIST>
        <FILIAL>3</FILIAL>
        <FNAME>Филиал №3 (Корпус 1)</FNAME>
        <FADDR>Москва, ул. улица 800-летия Москвы, д. 517</FADDR>
        <VIEWINWEB_OUT>1</VIEWINWEB_OUT>
        <TIMEZONE>3</TIMEZONE>
    </GETFILIALLIST>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>Данные по филиалам получены</SPCOMMENT>
</GET_FILIAL_LIST_OUT>';
    }

    private static function departments(): string
    {
        return '<GET_DEPARTMENT_LIST_OUT>
    <GETDEPARTMENTLIST>
        <DEPNUM>16210</DEPNUM>
        <DEPNAME>Терапия</DEPNAME>
        <FILIAL>1</FILIAL>
    </GETDEPARTMENTLIST>
    <GETDEPARTMENTLIST>
        <DEPNUM>40001402</DEPNUM>
        <DEPNAME>Хирургия</DEPNAME>
        <FILIAL>1</FILIAL>
    </GETDEPARTMENTLIST>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>ok</SPCOMMENT>
</GET_DEPARTMENT_LIST_OUT>';
    }

    private static function doctors(int $filial): string
    {
        unset($filial);
        return '<GET_DOCTOR_LIST_OUT>
    <GETDOCTORLIST>
        <DCODE>10000002</DCODE>
        <DNAME>Медицинский Иван Иванович</DNAME>
        <DEPNUM>16210</DEPNUM>
        <DEPNAME>Терапия</DEPNAME>
        <FILIAL>1</FILIAL>
        <FNAME>Клиника №1</FNAME>
    </GETDOCTORLIST>
    <GETDOCTORLIST>
        <DCODE>10000006</DCODE>
        <DNAME>Иванвичовы Иван Винва</DNAME>
        <DEPNUM>40001402</DEPNUM>
        <DEPNAME>Хирургия</DEPNAME>
        <FILIAL>1</FILIAL>
        <FNAME>Клиника №1</FNAME>
    </GETDOCTORLIST>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>Данные по врачам получены</SPCOMMENT>
</GET_DOCTOR_LIST_OUT>';
    }

    private static function price(): string
    {
        return '<PRICE_LIST_OUT>
  <SCH>
    <SCHID>10000002</SCHID>
    <KODOPER>123</KODOPER>
    <SCHNAME>Консультация специалиста</SCHNAME>
    <SPRICE>1500.50</SPRICE>
    <FILIAL>1</FILIAL>
  </SCH>
  <SCH>
    <SCHID>990000001</SCHID>
    <KODOPER>789</KODOPER>
    <SCHNAME>Рентген</SCHNAME>
    <SPRICE>500.00</SPRICE>
    <FILIAL>1</FILIAL>
  </SCH>
  <SPRESULT>1</SPRESULT>
  <SPCOMMENT>ok</SPCOMMENT>
</PRICE_LIST_OUT>';
    }

    private static function clientsChange(int $filial): string
    {
        if ($filial > 0 && $filial !== 1) {
            return '<CLIENTS_CHANGE_LIST_OUT>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>Список изменений получен</SPCOMMENT>
</CLIENTS_CHANGE_LIST_OUT>';
        }
        $pending = self::pending('clients', $filial > 0 ? $filial : 1, ['990000661', '990000662', '990000663']);
        $rows = '';
        if (in_array('990000661', $pending, true)) {
            $rows .= '<CLIENT_CHANGE_INFO>
        <CHANGEID>990000661</CHANGEID>
        <CHANGEOP>0</CHANGEOP>
        <PCODE>990003564</PCODE>
        <LASTNAME>Адельшина</LASTNAME>
        <FIRSTNAME>Татьяна</FIRSTNAME>
        <MIDNAME>Александровна</MIDNAME>
        <GENDER>2</GENDER>
        <BDATE>19880426</BDATE>
        <SNILS>112-233-445 95</SNILS>
        <PPHONE>+7(919)412-34-11</PPHONE>
        <PADDR>г. Москва, stub</PADDR>
        <PASPSER>4500</PASPSER>
        <PASPNUM>123456</PASPNUM>
        <TREATPLACE>ООО Пример</TREATPLACE>
        <COMMENT>stub</COMMENT>
    </CLIENT_CHANGE_INFO>';
        }
        if (in_array('990000662', $pending, true)) {
            $rows .= '<CLIENT_CHANGE_INFO>
        <CHANGEID>990000662</CHANGEID>
        <CHANGEOP>0</CHANGEOP>
        <PCODE>990003565</PCODE>
        <LASTNAME>Кузнецов</LASTNAME>
        <FIRSTNAME>Сергей</FIRSTNAME>
        <MIDNAME>Константинович</MIDNAME>
        <GENDER>1</GENDER>
        <BDATE>20130101</BDATE>
        <PPHONE>+7(495)775-34-35</PPHONE>
        <EMAIL>demo@example.test</EMAIL>
    </CLIENT_CHANGE_INFO>';
        }
        if (in_array('990000663', $pending, true)) {
            $rows .= '<CLIENT_CHANGE_INFO>
        <CHANGEID>990000663</CHANGEID>
        <CHANGEOP>0</CHANGEOP>
        <PCODE>990003566</PCODE>
        <LASTNAME>Безтелефона</LASTNAME>
        <FIRSTNAME>Пациент</FIRSTNAME>
        <MIDNAME></MIDNAME>
        <PPHONE></PPHONE>
    </CLIENT_CHANGE_INFO>';
        }
        return '<CLIENTS_CHANGE_LIST_OUT>' . $rows . '
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>Список изменений получен</SPCOMMENT>
</CLIENTS_CHANGE_LIST_OUT>';
    }

    private static function clientInfo(string $xml): string
    {
        $pcode = '990003564';
        if (preg_match('#<PCODE>\s*([^<]+)\s*</PCODE>#', $xml, $m)) {
            $pcode = trim($m[1]);
        }
        return '<CLIENT_INFO_OUT>
    <CLIENT_MAIN_INFO>
        <PCODE>' . htmlspecialchars($pcode, ENT_XML1) . '</PCODE>
        <PNAME>Адельшина Татьяна Александровна</PNAME>
        <PADDR>г. Москва, stub</PADDR>
        <PPHONE>+7(919)412-34-11</PPHONE>
        <PMAIL>patient@example.test</PMAIL>
        <BDATE>19880426</BDATE>
        <SNILS>112-233-445 95</SNILS>
        <PASPSER>4500</PASPSER>
        <PASPNUM>123456</PASPNUM>
        <TREATPLACE>ООО Пример</TREATPLACE>
    </CLIENT_MAIN_INFO>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>ok</SPCOMMENT>
</CLIENT_INFO_OUT>';
    }

    private static function clientAdd(): string
    {
        return '<CLIENT_ADD_OUT>
    <PCODE>990009999</PCODE>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>Пациент зарегистрирован</SPCOMMENT>
</CLIENT_ADD_OUT>';
    }

    private static function scheduleChange(int $filial): string
    {
        if ($filial > 0 && $filial !== 1) {
            return '<SCHEDULE_CHANGE_LIST_OUT>
  <SPRESULT>1</SPRESULT>
  <SPCOMMENT>Список изменений получен</SPCOMMENT>
</SCHEDULE_CHANGE_LIST_OUT>';
        }
        $pending = self::pending('schedule', $filial > 0 ? $filial : 1, ['100001', '100002', '100003', '100004']);
        $today = date('Ymd');
        $rows = '';
        if (in_array('100001', $pending, true)) {
            $rows .= '<SCHEDULE_CHANGE_INFO>
    <CHANGEID>100001</CHANGEID>
    <CHANGEOP>0</CHANGEOP>
    <SCHEDID>123</SCHEDID>
    <WORKDATE>' . $today . '</WORKDATE>
    <BHOUR>9</BHOUR>
    <BMIN>30</BMIN>
    <FHOUR>10</FHOUR>
    <FMIN>30</FMIN>
    <FILIAL>1</FILIAL>
    <FNAME>Клиника</FNAME>
    <DCODE>10000002</DCODE>
    <DNAME>Медицинский Иван Иванович</DNAME>
    <DEPNUM>16210</DEPNUM>
    <SCHEDIDENT>251</SCHEDIDENT>
    <PCODE>990003564</PCODE>
    <ANOTE>Плановый приём</ANOTE>
    <SCHID>10000002</SCHID>
  </SCHEDULE_CHANGE_INFO>';
        }
        if (in_array('100002', $pending, true)) {
            $rows .= '<SCHEDULE_CHANGE_INFO>
    <CHANGEID>100002</CHANGEID>
    <CHANGEOP>1</CHANGEOP>
    <SCHEDID>124</SCHEDID>
    <WORKDATE>' . $today . '</WORKDATE>
    <BHOUR>11</BHOUR>
    <BMIN>0</BMIN>
    <FHOUR>12</FHOUR>
    <FMIN>0</FMIN>
    <FILIAL>1</FILIAL>
    <DCODE>10000002</DCODE>
    <DNAME>Медицинский Иван Иванович</DNAME>
    <PCODE>990003564</PCODE>
    <CALLTYPE>1</CALLTYPE>
    <CLVISIT>1</CLVISIT>
    <TREATCODE>143434</TREATCODE>
    <TREATRESULTCODE>1</TREATRESULTCODE>
    <SCHID>10000002</SCHID>
    <AMOUNTCL_DISC>1500.50</AMOUNTCL_DISC>
  </SCHEDULE_CHANGE_INFO>';
        }
        if (in_array('100003', $pending, true)) {
            $rows .= '<SCHEDULE_CHANGE_INFO>
    <CHANGEID>100003</CHANGEID>
    <CHANGEOP>2</CHANGEOP>
    <EMID>999</EMID>
  </SCHEDULE_CHANGE_INFO>';
        }
        if (in_array('100004', $pending, true)) {
            $rows .= '<TREAT_CHANGE_INFO>
    <CHANGEID>100004</CHANGEID>
    <CHANGEOP>0</CHANGEOP>
    <TREATCODE>143434</TREATCODE>
    <TREATRESULTCODE>1</TREATRESULTCODE>
    <WORKDATE>' . $today . '</WORKDATE>
    <BHOUR>11</BHOUR>
    <BMIN>0</BMIN>
    <FHOUR>12</FHOUR>
    <FMIN>0</FMIN>
    <DCODE>10000002</DCODE>
    <PCODE>990003564</PCODE>
    <SCHID>10000002</SCHID>
    <AMOUNTCL_DISC>1500.50</AMOUNTCL_DISC>
    <DIAGNOSIS>K02.1</DIAGNOSIS>
    <PROTOCOL><p>Осмотр: кариес 16</p></PROTOCOL>
  </TREAT_CHANGE_INFO>';
        }
        return '<SCHEDULE_CHANGE_LIST_OUT>' . $rows . '
  <SPRESULT>1</SPRESULT>
  <SPCOMMENT>Список изменений получен</SPCOMMENT>
</SCHEDULE_CHANGE_LIST_OUT>';
    }

    private static function doctSchedule(int $filial): string
    {
        unset($filial);
        $today = date('Ymd');
        return '<DOCT_SCHEDULE_OUT>
    <DOCTSCHED>
        <SCHEDIDENT>251</SCHEDIDENT>
        <DCODE>10000002</DCODE>
        <DNAME>Медицинский Иван Иванович</DNAME>
        <DEPNUM>16210</DEPNUM>
        <FILIAL>1</FILIAL>
        <WDATE>' . $today . '</WDATE>
        <BEGHOUR>9</BEGHOUR>
        <BEGMIN>0</BEGMIN>
        <ENDHOUR>18</ENDHOUR>
        <ENDMIN>0</ENDMIN>
    </DOCTSCHED>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>ok</SPCOMMENT>
</DOCT_SCHEDULE_OUT>';
    }

    private static function scheduleSlots(): string
    {
        $today = date('Ymd');
        return '<SCHEDULE_OUT>
    <SCHED>
        <SCHEDIDENT>251</SCHEDIDENT>
        <DCODE>10000002</DCODE>
        <WORKDATE>' . $today . '</WORKDATE>
        <BHOUR>9</BHOUR>
        <BMIN>30</BMIN>
        <FHOUR>10</FHOUR>
        <FMIN>30</FMIN>
        <DEPNUM>16210</DEPNUM>
        <FREETYPE>1</FREETYPE>
    </SCHED>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>ok</SPCOMMENT>
</SCHEDULE_OUT>';
    }

    private static function reserve(string $xml): string
    {
        unset($xml);
        return '<SCHEDULE_REC_RESERVE_OUT>
    <SCHEDID>555001</SCHEDID>
    <SPRESULT>1</SPRESULT>
    <SPCOMMENT>Интервал зарезервирован</SPCOMMENT>
</SCHEDULE_REC_RESERVE_OUT>';
    }

    private static function accept(string $kind, string $xml, int $filial): string
    {
        $ids = [];
        if (preg_match_all('#<CHANGEID>\s*([^<]+)\s*</CHANGEID>#', $xml, $m)) {
            foreach ($m[1] as $id) {
                $ids[] = trim((string)$id);
            }
        }
        self::markAccepted($kind, $filial, $ids);
        $method = $kind === 'clients' ? 'CLIENTS_CHANGE_ACCEPT' : 'SCHEDULE_CHANGE_ACCEPT';
        return self::okOut($method, 'Изменения обработаны');
    }

    private static function okOut(string $method, string $comment): string
    {
        return '<' . $method . '_OUT><SPRESULT>1</SPRESULT><SPCOMMENT>'
            . htmlspecialchars($comment, ENT_XML1) . '</SPCOMMENT></' . $method . '_OUT>';
    }

    private static function fail(string $method, string $comment): string
    {
        return '<' . $method . '_OUT><SPRESULT>0</SPRESULT><SPCOMMENT>'
            . htmlspecialchars($comment, ENT_XML1) . '</SPCOMMENT></' . $method . '_OUT>';
    }

    private static function filialFromXml(string $xml): int
    {
        if (preg_match('#<MSH\.99>\s*(\d+)\s*</MSH\.99>#', $xml, $m)) {
            return (int)$m[1];
        }
        return 0;
    }

    /**
     * @param list<string> $seed
     * @return list<string>
     */
    private static function pending(string $kind, int $filial, array $seed): array
    {
        $accepted = self::accepted($kind, $filial);
        $out = [];
        foreach ($seed as $id) {
            if (!in_array($id, $accepted, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function accepted(string $kind, int $filial): array
    {
        $state = self::loadState();
        $key = $kind . ':' . $filial;
        $ids = $state[$key] ?? [];
        return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
    }

    /** @param list<string> $ids */
    private static function markAccepted(string $kind, int $filial, array $ids): void
    {
        $state = self::loadState();
        $key = $kind . ':' . $filial;
        $cur = isset($state[$key]) && is_array($state[$key]) ? $state[$key] : [];
        foreach ($ids as $id) {
            if ($id !== '' && !in_array($id, $cur, true)) {
                $cur[] = $id;
            }
        }
        $state[$key] = $cur;
        self::saveState($state);
    }

    /** @return array<string,mixed> */
    private static function loadState(): array
    {
        $path = self::statePath();
        if (!is_file($path)) {
            return [];
        }
        $raw = json_decode((string)file_get_contents($path), true);
        return is_array($raw) ? $raw : [];
    }

    /** @param array<string,mixed> $state */
    private static function saveState(array $state): void
    {
        $path = self::statePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private static function statePath(): string
    {
        return base_path('var/infodent-mock-state.json');
    }

    public static function resetState(): void
    {
        $path = self::statePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
