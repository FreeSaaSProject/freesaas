<?php
declare(strict_types=1);

/**
 * Optional BIT.UMC entities and the patient card. Every entity here is `optional`: when 1C does not publish it or
 * refuses access, the hub skips it and the rest keeps working.
 */
final class OnecBitUmcExtensions
{
    private const ZERO = '00000000-0000-0000-0000-000000000000';
    private const PATIENT = ['entity' => 'patient', 'field' => 'patient_ref'];

    /** @var array<string,array<string,string>> */
    private static array $cabinetBranches = [];

    private static function i(string $src): array
    {
        return ['src' => $src, 'class' => 'internal', 'pseudo' => 'keep'];
    }

    private static function pub(string $src): array
    {
        return ['src' => $src, 'class' => 'public', 'pseudo' => 'keep'];
    }

    private static function fin(string $src): array
    {
        return ['src' => $src, 'class' => 'financial', 'pseudo' => 'keep'];
    }

    private static function pii(string $src): array
    {
        return ['src' => $src, 'class' => 'personal', 'pseudo' => 'drop'];
    }

    /** @return array<string,mixed> */
    public static function departments(): array
    {
        return ['set' => 'Catalog_Подразделения', 'key' => 'Ref_Key', 'fields' => ['branch_ref' => self::i('Филиал_Key')]];
    }

    /** @return array<string,mixed> */
    public static function positions(): array
    {
        return ['set' => 'Catalog_Должности', 'key' => 'Ref_Key', 'fields' => ['title' => self::pub('Description')]];
    }

    /** @return array<string,array<string,mixed>> */
    public static function patientLookups(): array
    {
        $contact = static fn (string $type, string $field): array => [
            'set' => 'InformationRegister_КонтактнаяИнформация', 'key' => 'Объект', 'order' => ['Вид_Key'],
            'identified_only' => true, 'allowed_only' => true,
            'filter' => [['field' => 'Тип', 'value' => $type]],
            'match' => 'patient_ref', 'match_type' => 'cast', 'match_cast_from' => 'card',
            'scan_when' => 'onec_bit_umc.scan_contacts', 'scan_pages' => 200,
            'fields' => [$field => self::pii('Представление'), 'kind' => self::i('Вид_Key'), 'primary' => self::i('ЗначениеПоУмолчанию')],
        ];
        $names = 'onec_bit_umc.patient_name_fallback';
        $docs = 'onec_bit_umc.patient_documents';
        $fallback = static fn (string $set, string $ref, array $fields, array $more = []): array => $more + [
            'set' => $set, 'key' => 'Ref_Key', 'identified_only' => true, 'allowed_only' => true, 'when_config' => $names,
            'match' => 'patient_ref', 'match_field' => $ref, 'match_type' => 'scan', 'scan_pages' => 50,
            'fields' => $fields + ['deletion_mark' => self::i('DeletionMark')],
        ];
        $sms = static fn (string $prefix): array => [
            'set' => 'InformationRegister_СообщенияSMS', 'key' => 'Получатель', 'order' => ['ДатаСоздания'],
            'identified_only' => true, 'allowed_only' => true, 'when_config' => $names,
            'filter' => [['field' => 'Текст', 'op' => 'startswith', 'value' => $prefix]],
            'match' => 'patient_ref', 'match_type' => 'scan', 'scan_pages' => 20,
            'fields' => ['text' => self::pii('Текст')],
        ];

        return [
            'card' => [
                'set' => 'Catalog_Клиенты', 'key' => 'Ref_Key', 'identified_only' => true, 'allowed_only' => true,
                'match' => 'patient_ref',
                'fields' => [
                    'name' => self::pii('Description'),
                    'birthday' => self::pii('ДатаРождения') + ['optional' => true],
                    'gender' => self::pii('Пол') + ['optional' => true],
                    'source_ref' => self::i('ИсточникИнформации_Key') + ['optional' => true],
                ],
            ],
            'phones' => $contact('Телефон', 'phone'),
            'emails' => $contact('АдресЭлектроннойПочты', 'email'),
            'contact_kinds' => [
                'set' => 'Catalog_ВидыКонтактнойИнформации', 'key' => 'Ref_Key', 'identified_only' => true,
                'fields' => ['code' => self::i('PredefinedDataName')],
            ],
            'sick_leave' => $fallback('Document_ЛистокНетрудоспособности', 'Клиент_Key', [
                'date' => self::i('Date'), 'surname' => self::pii('Фамилия'), 'firstname' => self::pii('Имя'),
                'patronymic' => self::pii('Отчество'), 'birthday' => self::pii('ДатаРождения'), 'gender' => self::pii('Пол'),
            ]),
            'tax_cert' => $fallback('Document_СправкаДляНалоговой', 'Клиент_Key', [
                'date' => self::i('Date'), 'name' => self::pii('Налогоплательщик'), 'birthday' => self::pii('ДатаРождения'),
            ], ['filter' => [['field' => 'ПациентЯвляетсяНалогоплательщиком', 'type' => 'bool', 'value' => 1]]]),
            'cert_owner' => $fallback('Catalog_Сертификаты', 'ВладелецКарты_Key', ['name' => self::pii('Description')]),
            'sms_full' => $sms('Уважаем'),
            'sms_greeting' => $sms('Здравствуйте'),
            'addresses' => $contact('Адрес', 'address') + ['when_config' => $docs],
            'passports' => [
                'set' => 'InformationRegister_ПаспортныеДанные', 'key' => 'ФизЛицо_Key', 'order' => ['Period'],
                'identified_only' => true, 'allowed_only' => true, 'when_config' => $docs,
                'match' => 'patient_ref', 'match_type' => 'scan', 'scan_pages' => 200,
                'fields' => [
                    'kind' => self::i('ДокументВид_Key'), 'serie' => self::pii('ДокументСерия'), 'number' => self::pii('ДокументНомер'),
                    'issued_at' => self::pii('ДокументДатаВыдачи'), 'issued_by' => self::pii('ДокументКемВыдан'),
                ],
            ],
            'passport_kinds' => [
                'set' => 'Catalog_ДокументыУдостоверяющиеЛичность', 'key' => 'Ref_Key', 'identified_only' => true, 'when_config' => $docs,
                'fields' => ['title' => self::pub('Description')],
            ],
        ];
    }

    /** @return array<string,array<string,mixed>> */
    public static function entities(): array
    {
        $full = ['type' => 'full', 'refresh_hours' => 24];
        $cat = static fn (string $sink, string $set, array $fields = [], array $more = []): array => $more + [
            'sink' => $sink, 'set' => $set, 'key' => 'Ref_Key', 'cursor' => $full, 'optional' => true,
            'fields' => $fields + ['title' => self::pub('Description'), 'deletion_mark' => self::i('DeletionMark')],
        ];
        $doc = ['date' => self::i('Date'), 'posted' => self::i('Posted'), 'deletion_mark' => self::i('DeletionMark')];
        $byDate = ['type' => 'datetime', 'field' => 'Date'];
        $hasCert = [['field' => 'Сертификат_Key', 'op' => 'ne', 'type' => 'guid', 'value' => self::ZERO]];

        return [
            'branch' => $cat('branch', 'Catalog_Филиалы', ['code' => self::i('Code')]),
            'unit' => $cat('unit', 'Catalog_КлассификаторЕдиницИзмерения'),
            'direction' => $cat('procedure_type', 'Catalog_КатегорииВыработки', ['is_folder' => self::i('IsFolder')]),
            'category' => $cat('category', 'Catalog_КатегорииВыработки', ['is_folder' => self::i('IsFolder'), 'parent' => self::i('Parent_Key')]),
            'cabinet' => [
                'sink' => 'cabinet', 'set' => 'Catalog_Оборудование', 'key' => 'Ref_Key', 'cursor' => $full, 'optional' => true,
                'fields' => [
                    'title' => self::pii('Description') + ['optin' => 'keep_staff_names'],
                    'code' => self::i('Code'),
                    'is_folder' => self::i('IsFolder'),
                    'parent' => self::i('Parent_Key'),
                    'department' => self::i('Подразделение_Key'),
                    'deletion_mark' => self::i('DeletionMark'),
                ],
                'lookups' => [
                    'departments' => self::departments(),
                    'rooms' => ['set' => 'Catalog_Оборудование', 'key' => 'Ref_Key', 'fields' => ['parent' => self::i('Parent_Key'), 'department' => self::i('Подразделение_Key')]],
                    'usage' => [
                        'set' => 'Document_УстановкаГрафиковРаботы', 'key' => 'Ref_Key', 'cursor_field' => 'Date', 'lookback_days' => 120,
                        'page_size' => 100, 'max_pages' => 10,
                        'fields' => ['branch_ref' => self::i('Филиал_Key'), 'room' => self::i('ГрафикиРаботы/Кабинет_Key')],
                    ],
                ],
            ],
            'source' => $cat('promo_source', 'Catalog_ИсточникиИнформации'),
            'warehouse' => $cat('stock', 'Catalog_Склады', [
                'code' => self::i('Code'), 'is_folder' => self::i('IsFolder'), 'branch_ref' => self::i('Филиал_Key'),
            ]) + ['requires_module' => ['stocks']],
            'ins_agree' => $cat('ins_agree', 'Catalog_СоглашенияСтрахования', [
                'number' => self::i('НомерДоговора'),
                'date_from' => self::i('ДатаНачала'),
                'date_to' => self::i('ДатаОкончания'),
            ]) + ['requires_module' => ['insurance']],
            'ins_kind' => $cat('ins_kind', 'Catalog_ВидыПолисов', [
                'kind_type' => self::i('Тип'),
                'agreement' => self::i('СоглашениеСтрахования_Key'),
                'has_limits' => self::i('ЛимитированноеНаправление'),
                'has_letters' => self::i('УчетОстаткаПоГарантийнымПисьмам'),
                'is_folder' => self::i('IsFolder'),
            ]) + ['requires_module' => ['insurance']],
            'ins_policy' => [
                'sink' => 'ins_policy', 'set' => 'Catalog_СтраховыеПолисы', 'key' => 'Ref_Key',
                'cursor' => $full, 'optional' => true, 'identified_only' => true, 'requires_module' => ['insurance'],
                'ensure_client' => self::PATIENT,
                'fields' => [
                    'patient_ref' => self::i('Owner_Key'),
                    'kind' => self::i('ВидПолиса_Key'),
                    'series' => self::pii('Серия'),
                    'number' => self::pii('Номер'),
                    'date_from' => self::i('СрокДействияНачало'),
                    'date_to' => self::i('СрокДействия'),
                    'invalid' => self::i('НеДействителен'),
                    'deletion_mark' => self::i('DeletionMark'),
                ],
            ],
            'ins_visit' => [
                'sink' => 'ins_visit', 'set' => 'Document_ОказаниеУслуг', 'key' => 'Ref_Key',
                'cursor' => $byDate + ['refresh_days' => 62], 'optional' => true, 'requires_module' => ['insurance'],
                'ensure_client' => self::PATIENT,
                'fields' => $doc + [
                    'operation' => self::i('ВидОперации'),
                    'amount' => self::fin('СуммаДокумента'),
                    'patient_ref' => self::i('Клиент_Key'),
                    'branch_ref' => self::i('Филиал_Key') + ['optional' => true],
                    'counterparty' => self::i('Контрагент_Key'),
                    'line_gap' => self::i('Работы/НеОплачиваетсяПолисом'),
                    'line_gap_sum' => self::fin('Работы/СуммаНеПоПолису'),
                    'payment_kind' => self::i('Оплата/ВидОплаты'),
                    'payment_amount' => self::fin('Оплата/Сумма'),
                ],
            ],
            'material' => [
                'sink' => 'service', 'set' => 'Catalog_Номенклатура', 'key' => 'Ref_Key', 'cursor' => $full, 'optional' => true,
                'requires_module' => ['norms'],
                'filter' => [['field' => 'ВидНоменклатуры', 'value' => 'Материал']],
                'fields' => [
                    'name' => self::pub('Description'),
                    'kind' => self::i('ВидНоменклатуры'),
                    'unit' => self::i('БазоваяЕдиницаИзмерения_Key'),
                    'is_folder' => self::i('IsFolder'),
                    'archived' => self::i('Архив'),
                    'deletion_mark' => self::i('DeletionMark'),
                ],
            ],
            'price' => [
                'sink' => 'price', 'set' => 'InformationRegister_ЦеныНоменклатуры_RecordType', 'key' => 'Номенклатура', 'optional' => true,
                'cursor' => ['type' => 'datetime', 'field' => 'Period', 'full_history' => true],
                'filter' => [[
                    'field' => 'Прейскурант', 'type' => 'cast', 'cast' => 'Catalog_Прейскуранты',
                    'from_config' => 'onec_bit_umc.price_list', 'from_lookup' => ['policy', 'price_list'],
                ]],
                'fields' => ['amount' => self::fin('Цена'), 'active' => self::i('Active')],
                'lookups' => ['policy' => ['set' => 'InformationRegister_УчетнаяПолитикаФилиалов', 'key' => 'Филиал_Key', 'fields' => ['price_list' => self::i('ОсновнойПрейскурант_Key')]]],
            ],
            'cost' => [
                'sink' => 'price', 'set' => 'Document_ПоступлениеТоваровУслуг', 'key' => 'Ref_Key', 'optional' => true,
                'requires_module' => ['norms'], 'page_size' => 200,
                'cursor' => $byDate + ['full_history' => true],
                'fields' => $doc + [
                    'line_item' => self::i('Товары/Номенклатура_Key'),
                    'line_price' => self::fin('Товары/Цена'),
                    'line_factor' => self::i('Товары/Коэффициент'),
                ],
            ],
            'norm' => [
                'sink' => 'norm', 'set' => 'InformationRegister_НормыРасходаМатериалов', 'key' => 'Номенклатура_Key', 'order' => ['Материал_Key'],
                'cursor' => $full, 'optional' => true,
                'fields' => ['material' => self::i('Материал_Key'), 'qty' => self::i('Норма')],
            ],
            'shift' => [
                'sink' => 'shift', 'set' => 'Document_УстановкаГрафиковРаботы', 'key' => 'Ref_Key', 'optional' => true, 'page_size' => 50,
                'cursor' => $byDate + ['lookback_days' => 90],
                'fields' => $doc + [
                    'branch_ref' => self::i('Филиал_Key'),
                    'line_staff' => self::i('ГрафикиРаботы/Сотрудник_Key'),
                    'line_day' => self::i('ГрафикиРаботы/Дата'),
                    'line_from' => self::i('ГрафикиРаботы/ВремяНачала'),
                    'line_to' => self::i('ГрафикиРаботы/ВремяОкончания'),
                    'line_kind' => self::i('ГрафикиРаботы/ВидВремени_Key'),
                ],
                'lookups' => ['kinds' => ['set' => 'Catalog_ВидыВремениГрафика', 'key' => 'Ref_Key', 'required' => true, 'fields' => ['working' => self::i('РабочееВремя')]]],
            ],
            'appointment' => [
                'sink' => 'appointment', 'set' => 'Document_Заявка', 'key' => 'Ref_Key', 'optional' => true,
                'cursor' => ['type' => 'datetime', 'field' => 'ДатаНачала', 'refresh_days' => 14, 'refresh_minutes' => 180],
                'ensure_client' => self::PATIENT,
                'fields' => [
                    'date' => self::i('Date'),
                    'date_start' => self::i('ДатаНачала'),
                    'date_end' => self::i('ДатаОкончания'),
                    'deletion_mark' => self::i('DeletionMark'),
                    'patient_ref' => self::i('Клиент_Key'),
                    'doctor_ref' => self::i('Сотрудник_Key'),
                    'branch_ref' => self::i('Филиал_Key'),
                    'state' => self::i('Состояние_Key'),
                    'line_service' => self::i('Работы/Номенклатура_Key'),
                    'comment' => self::pii('Примечание') + ['default' => false],
                ],
                'lookups' => ['states' => [
                    'set' => 'Catalog_ВидыСостоянийЗаявок', 'key' => 'Ref_Key', 'required' => true,
                    'fields' => ['title' => self::i('Description'), 'kind' => self::i('ТипСостояния'), 'code' => self::i('PredefinedDataName')],
                ]],
            ],
            'certificate' => [
                'sink' => 'certificate', 'set' => 'Catalog_Сертификаты', 'key' => 'Ref_Key', 'cursor' => $full, 'optional' => true,
                'filter' => [['field' => 'СуммаПродажи', 'op' => 'gt', 'type' => 'number', 'value' => 0]],
                'ensure_client' => self::PATIENT,
                'fields' => [
                    'kind' => self::i('ВидСертификата_Key'),
                    'patient_ref' => self::i('ВладелецКарты_Key'),
                    'amount' => self::fin('СуммаПродажи'),
                    'date_start' => self::i('ДатаНачалаДействия'),
                    'archived' => self::i('Архив'),
                    'deletion_mark' => self::i('DeletionMark'),
                    'name' => self::pii('Description') + ['default' => false],
                ],
                'lookups' => [
                    'kinds' => [
                        'set' => 'Catalog_ВидыСертификатов', 'key' => 'Ref_Key', 'required' => true,
                        'fields' => [
                            'title' => self::pub('Description'), 'type' => self::i('ТипСертификата'), 'nominal' => self::fin('Номинал'),
                            'service' => self::i('Номенклатура_Key'), 'term' => self::i('СрокДействия'), 'term_type' => self::i('СрокДействия_Type'),
                        ],
                    ],
                    'spent' => [
                        'set' => 'Document_ОказаниеУслуг_Оплата', 'key' => 'Сертификат_Key', 'order' => ['Ref_Key', 'LineNumber'], 'filter' => $hasCert,
                        'fields' => ['amount' => self::fin('Сумма')],
                    ],
                    'used' => [
                        'set' => 'Document_ОказаниеУслуг_Работы', 'key' => 'Сертификат_Key', 'order' => ['Ref_Key', 'LineNumber'], 'filter' => $hasCert,
                        'fields' => ['qty' => self::i('Количество')],
                    ],
                ],
            ],
            'accrual' => [
                'sink' => 'accrual', 'set' => 'Document_НачислениеЗарплаты', 'key' => 'Ref_Key', 'optional' => true, 'page_size' => 50,
                'cursor' => $byDate + ['lookback_days' => 62],
                'fields' => $doc + [
                    'period_end' => self::i('КонецПериода'),
                    'line_staff' => self::i('Начисления/Сотрудник_Key'),
                    'line_amount' => self::fin('Начисления/Результат'),
                    'line_period' => self::i('Начисления/ПериодНачисления'),
                    'deduct_staff' => self::i('Удержания/Сотрудник_Key'),
                    'deduct_amount' => self::fin('Удержания/Результат'),
                ],
            ],
            'expense' => [
                'sink' => 'cash_move', 'ledger' => 'out', 'set' => 'Document_ПлатежноеПоручениеИсходящее', 'key' => 'Ref_Key', 'optional' => true,
                'cursor' => $byDate + ['full_history' => true],
                'fields' => [
                    'date' => self::i('Date'), 'number' => self::i('Number'), 'posted' => self::i('Posted'),
                    'paid' => self::i('Оплачено'), 'paid_at' => self::i('ДатаОплаты'), 'deletion_mark' => self::i('DeletionMark'),
                    'amount' => self::fin('СуммаДокумента'), 'branch_ref' => self::i('Филиал_Key'),
                    'article_ref' => self::i('СтатьяДвиженияДенежныхСредств_Key'),
                    'comment' => ['src' => 'Комментарий', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
                    'counterparty' => ['src' => 'Контрагент_Key', 'class' => 'internal', 'pseudo' => 'drop', 'default' => false],
                ],
                'lookups' => ['articles' => ['set' => 'Catalog_СтатьиДвиженияДенежныхСредств', 'key' => 'Ref_Key', 'fields' => ['title' => self::pub('Description')]]],
            ],
            'call' => [
                'sink' => 'call', 'set' => 'Document_Событие', 'key' => 'Ref_Key', 'optional' => true,
                'cursor' => $byDate,
                'ensure_client' => self::PATIENT,
                'fields' => [
                    'date' => self::i('Date'),
                    'date_fact' => self::i('ДатаФакт'),
                    'deletion_mark' => self::i('DeletionMark'),
                    'kind' => self::i('ВидСобытия'),
                    'patient_ref' => self::i('Клиент_Key'),
                    'user_ref' => self::i('Ответственный_Key'),
                    'branch_ref' => self::i('Филиал_Key'),
                    'source_ref' => self::i('ИсточникИнформации_Key'),
                    'outcome' => self::i('ИсходЗвонка_Key'),
                    'success' => self::i('УспешностьЗвонка'),
                    'phone' => self::pii('НомерТелефона'),
                ],
                'lookups' => [
                    'users' => ['set' => 'Catalog_Пользователи', 'key' => 'Ref_Key', 'fields' => ['staff' => self::i('Сотрудник_Key')]],
                    'outcomes' => ['set' => 'Catalog_ИсходыЗвонка', 'key' => 'Ref_Key', 'fields' => ['talked' => self::i('ОбщениеСостоялось')]],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null
     */
    public static function patient(string $ref, array $f): ?array
    {
        $row = ['external_id' => $ref, 'enabled' => 1];
        $source = (string)($f['source_ref'] ?? '');
        if (empty($f['_identified'])) {
            return $source !== '' ? $row + ['promo_source_external_id' => $source] : $row;
        }
        $phone = self::contact($f, 'phones', 'phone', $ref);
        if ($phone === '') {
            return null;
        }
        $card = self::one($f, 'card', $ref);
        $row += ['phone' => $phone, 'keep_existing' => 1, 'subscribe' => 0];
        $who = self::identity($f, $ref, $card);
        $row += array_filter($who, static fn ($v): bool => $v !== null && $v !== '');
        $email = self::contact($f, 'emails', 'email', $ref);
        if ($email !== '' && strlen($email) <= 64) {
            $row['email'] = $email;
        }
        $docs = self::documents($f, $ref, (string)($who['birthday'] ?? ''));
        if ($docs !== []) {
            $row['documents'] = $docs;
        }
        $source = (string)($card['source_ref'] ?? '') ?: $source;
        if ($source !== '') {
            $row['promo_source_external_id'] = $source;
        }

        return $row;
    }

    /**
     * Name, birthday and gender of a patient: the client card first, then the optional fallback sources.
     *
     * @param array<string,mixed> $f
     * @param array<string,mixed> $card
     * @return array<string,mixed>
     */
    private static function identity(array $f, string $ref, array $card): array
    {
        $out = [
            'name' => trim((string)($card['name'] ?? '')),
            'birthday' => OnecValue::date($card['birthday'] ?? null),
            'gender' => OnecValue::gender($card['gender'] ?? null),
        ];
        $fio = $out['name'] !== '' ? self::splitFio($out['name']) : [];
        $sick = self::latest($f, 'sick_leave', $ref);
        if ($sick !== []) {
            $parts = [
                'surname' => trim((string)($sick['surname'] ?? '')),
                'pname' => trim((string)($sick['firstname'] ?? '')),
                'patronymic' => trim((string)($sick['patronymic'] ?? '')),
            ];
            if ($out['name'] === '' && $parts['surname'] !== '' && $parts['pname'] !== '') {
                $fio = $parts;
                $out['name'] = trim(implode(' ', $parts));
            }
            $out['birthday'] ??= OnecValue::date($sick['birthday'] ?? null);
            $out['gender'] ??= OnecValue::gender($sick['gender'] ?? null);
        }
        $tax = self::latest($f, 'tax_cert', $ref);
        if ($tax !== []) {
            $parts = self::splitFio((string)($tax['name'] ?? ''));
            if ($out['name'] === '' && $parts !== []) {
                $fio = $parts;
                $out['name'] = trim(implode(' ', $parts));
            }
            $out['birthday'] ??= OnecValue::date($tax['birthday'] ?? null);
        }
        if ($out['name'] === '') {
            foreach (self::rows($f, 'cert_owner', $ref) as $c) {
                if (!OnecValue::bool($c['deletion_mark'] ?? false)
                    && preg_match('/([А-ЯЁ][а-яё-]+ [А-ЯЁ][а-яё-]+ [А-ЯЁ][а-яё-]+(?:вич|вна|ична|ич))\s*$/u', (string)($c['name'] ?? ''), $m) === 1) {
                    $fio = self::splitFio($m[1]);
                    $out['name'] = $m[1];
                    break;
                }
            }
        }
        if ($out['name'] === '') {
            foreach (array_reverse(self::rows($f, 'sms_full', $ref)) as $m) {
                if (preg_match('/^Уважаем\p{L}*\s+([^!\n]{3,120})!/u', (string)($m['text'] ?? ''), $x) === 1) {
                    $parts = self::splitFio($x[1]);
                    if ($parts !== []) {
                        $fio = $parts;
                        $out['name'] = trim(implode(' ', $parts));
                        break;
                    }
                }
            }
        }
        if ($out['name'] === '') {
            foreach (array_reverse(self::rows($f, 'sms_greeting', $ref)) as $m) {
                if (preg_match('/^Здравствуйте,\s*([А-ЯЁ][а-яё-]+)(?:\s+([А-ЯЁ][а-яё-]+(?:\s+(?:оглы|кызы))?))?\s*!/u', (string)($m['text'] ?? ''), $x) === 1) {
                    $fio = ['surname' => '', 'pname' => $x[1], 'patronymic' => $x[2] ?? ''];
                    $out['name'] = trim($x[1] . ' ' . ($x[2] ?? ''));
                    break;
                }
            }
        }
        if ($out['gender'] === null && ($fio['patronymic'] ?? '') !== '') {
            $p = mb_strtolower($fio['patronymic']);
            $out['gender'] = preg_match('/(вич|ич|оглы)$/u', $p) === 1 ? 1 : (preg_match('/(вна|чна|кызы)$/u', $p) === 1 ? 0 : null);
        }

        return $out + $fio;
    }

    /** @return array{surname:string,pname:string,patronymic:string}|array{} */
    private static function splitFio(string $name): array
    {
        $w = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($w) < 2 || count($w) > 4) {
            return [];
        }
        foreach ($w as $x) {
            if (preg_match('/^\p{L}[\p{L}\'-]*$/u', $x) !== 1) {
                return [];
            }
        }
        return ['surname' => $w[0], 'pname' => $w[1], 'patronymic' => implode(' ', array_slice($w, 2))];
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    private static function latest(array $f, string $lookup, string $ref): array
    {
        $best = [];
        foreach (self::rows($f, $lookup, $ref) as $r) {
            if (OnecValue::bool($r['deletion_mark'] ?? false)) {
                continue;
            }
            if ($best === [] || (string)($r['date'] ?? '') >= (string)($best['date'] ?? '')) {
                $best = $r;
            }
        }
        return $best;
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,string>
     */
    private static function documents(array $f, string $ref, string $birthday): array
    {
        $out = [];
        foreach (self::rows($f, 'addresses', $ref) as $a) {
            $v = trim((string)($a['address'] ?? ''));
            $code = (string)(self::one($f, 'contact_kinds', (string)($a['kind'] ?? ''))['code'] ?? '');
            if ($v === '') {
                continue;
            }
            if ($code === 'АдресЮридический') {
                $out['address_passport'] = $v;
            } elseif ($code === 'АдресФактический' || ($code === 'АдресРегистрацииПоМестуПребывания' && !isset($out['address_fact']))) {
                $out['address_fact'] = $v;
            }
        }
        // Rows are ordered by period, so the last Russian passport wins.
        foreach (self::rows($f, 'passports', $ref) as $d) {
            $kind = mb_strtolower(trim((string)(self::one($f, 'passport_kinds', (string)($d['kind'] ?? ''))['title'] ?? '')));
            $serie = preg_replace('/\s+/', '', (string)($d['serie'] ?? '')) ?? '';
            $number = trim((string)($d['number'] ?? ''));
            if ($kind !== 'паспорт гражданина российской федерации' || preg_match('/^\d{4}$/', $serie) !== 1 || preg_match('/^\d{6}$/', $number) !== 1) {
                continue;
            }
            $out['passport_serie'] = $serie;
            $out['passport_number'] = $number;
            $out['passport_issued_by'] = trim((string)($d['issued_by'] ?? ''));
            $out['passport_issued_at'] = (string)OnecValue::date($d['issued_at'] ?? null);
            $out['passport_birthday'] = $birthday;
        }
        return array_filter($out, static fn (string $v): bool => $v !== '');
    }

    /** @param array<string,mixed> $f */
    private static function contact(array $f, string $lookup, string $field, string $ref): string
    {
        $best = '';
        $rank = -1;
        foreach (self::rows($f, $lookup, $ref) as $c) {
            $v = trim((string)($c[$field] ?? ''));
            $code = (string)(self::one($f, 'contact_kinds', (string)($c['kind'] ?? ''))['code'] ?? '');
            if ($field === 'phone') {
                $digits = preg_replace('/\D+/', '', $v) ?? '';
                if ($code === 'Факс' || strlen($digits) < 10 || strlen($digits) > 11) {
                    continue;
                }
            } elseif (filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $r = ($code === 'ТелефонСотовый' ? 2 : 0) + (OnecValue::bool($c['primary'] ?? false) ? 1 : 0);
            if ($r > $rank) {
                $rank = $r;
                $best = $v;
            }
        }
        return $best;
    }

    private static function refKey($v): string
    {
        $s = trim((string)$v);
        return $s === '' || $s === self::ZERO ? '' : $s;
    }

    /** @param array<string,mixed> $f */
    public static function departmentBranch(array $f, string $department): string
    {
        return $department === '' ? '' : (string)(self::one($f, 'departments', $department)['branch_ref'] ?? '');
    }

    /** @param array<string,mixed> $f */
    public static function positionTitle(array $f, string $position): string
    {
        $position = self::refKey($position);

        return $position === '' ? '' : trim((string)(self::one($f, 'positions', $position)['title'] ?? ''));
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null
     */
    public static function map(string $entity, string $ext, array $f): ?array
    {
        $deleted = OnecValue::bool($f['deletion_mark'] ?? false);
        $posted = OnecValue::bool($f['posted'] ?? false) && !$deleted;
        $title = trim((string)($f['title'] ?? ''));
        $folder = OnecValue::bool($f['is_folder'] ?? false);
        $L = [OnecBitUmcConfiguration::class, 'lines'];

        switch ($entity) {
            case 'branch':
            case 'source':
                return $title === '' ? null : ['external_id' => $ext, 'title' => $title, 'enabled' => $deleted ? 0 : 1];

            case 'unit':
                return $title === '' || $deleted ? null : ['external_id' => $ext, 'title' => $title];

            case 'direction':
                return $title === '' || $deleted || $folder ? null : ['external_id' => $ext, 'title' => $title, 'is_medical' => 1];

            case 'category':
                return $title === '' || $deleted ? null : ['external_id' => $ext, 'title' => $title, 'parent_external_id' => (string)($f['parent'] ?? '')];

            case 'warehouse':
                if ($folder || $deleted || $title === '') {
                    return null;
                }
                return [
                    'external_id' => $ext, 'title' => $title, 'code' => ltrim((string)($f['code'] ?? ''), '0'),
                    'branch_external_id' => (string)($f['branch_ref'] ?? ''),
                ];

            case 'ins_agree':
                return $title === '' || $deleted ? null : [
                    'external_id' => $ext, 'title' => $title,
                    'number' => trim((string)($f['number'] ?? '')),
                    'date_from' => OnecValue::date($f['date_from'] ?? null),
                    'date_to' => OnecValue::date($f['date_to'] ?? null),
                    'enabled' => 1,
                ];

            case 'ins_kind':
                return $title === '' || $deleted || $folder ? null : [
                    'external_id' => $ext, 'title' => $title,
                    'kind_type' => trim((string)($f['kind_type'] ?? '')),
                    'agreement_external_id' => self::refKey($f['agreement'] ?? ''),
                    'has_limits' => OnecValue::bool($f['has_limits'] ?? false) ? 1 : 0,
                    'has_letters' => OnecValue::bool($f['has_letters'] ?? false) ? 1 : 0,
                    'enabled' => 1,
                ];

            case 'ins_policy':
                $number = trim((string)($f['number'] ?? ''));
                $series = trim((string)($f['series'] ?? ''));
                if ($deleted) {
                    return null;
                }
                if ($number === '' && $series === '') {
                    $number = substr($ext, -8);
                }
                return [
                    'external_id' => $ext,
                    'kind_external_id' => self::refKey($f['kind'] ?? ''),
                    'client_external_id' => self::refKey($f['patient_ref'] ?? ''),
                    'series' => $series,
                    'number' => $number !== '' ? $number : $series,
                    'date_from' => OnecValue::date($f['date_from'] ?? null),
                    'date_to' => OnecValue::date($f['date_to'] ?? null),
                    'invalid' => OnecValue::bool($f['invalid'] ?? false) ? 1 : 0,
                    'enabled' => OnecValue::bool($f['invalid'] ?? false) ? 0 : 1,
                ];

            case 'ins_visit':
                if ((string)($f['operation'] ?? '') !== 'ПродажаКлиенту') {
                    return null;
                }
                $at = OnecValue::ts($f['date'] ?? null);
                if (!$posted || $deleted) {
                    return ['external_id' => $ext, 'cancelled' => 1, 'dt' => $at > 0 ? $at : 1, 'summ' => 0];
                }
                $counterparty = self::refKey($f['counterparty'] ?? '');
                $gap = false;
                $gapSum = 0.0;
                $flags = OnecBitUmcConfiguration::lines($f['line_gap'] ?? []);
                $sums = OnecBitUmcConfiguration::lines($f['line_gap_sum'] ?? []);
                foreach ($flags as $i => $flag) {
                    $lineSum = OnecValue::amount($sums[$i] ?? 0);
                    $gapSum += $lineSum;
                    if (OnecValue::bool($flag) || $lineSum > 0) {
                        $gap = true;
                    }
                }
                $company = 0.0;
                $kinds = OnecBitUmcConfiguration::lines($f['payment_kind'] ?? []);
                foreach (OnecBitUmcConfiguration::lines($f['payment_amount'] ?? []) as $i => $amount) {
                    if ((string)($kinds[$i] ?? '') === 'ЗаСчетФирмы') {
                        $company += OnecValue::amount($amount);
                    }
                }
                if ($counterparty === '' && !$gap && $company <= 0) {
                    return null;
                }
                if ($at < 1) {
                    return null;
                }
                return [
                    'external_id' => $ext, 'dt' => $at,
                    'summ' => round(OnecValue::amount($f['amount'] ?? 0), 2),
                    'pay_company' => round($company, 2),
                    'counterparty_key' => $counterparty,
                    'not_by_policy' => $gap ? 1 : 0,
                    'not_by_policy_sum' => round($gapSum, 2),
                    'client_external_id' => self::refKey($f['patient_ref'] ?? ''),
                    'branch_external_id' => self::refKey($f['branch_ref'] ?? ''),
                    'cancelled' => 0,
                ];

            case 'cabinet':
                if ($folder || $deleted) {
                    return null;
                }
                return [
                    'external_id' => $ext, 'title' => $title, 'code' => ltrim((string)($f['code'] ?? ''), '0'),
                    'branch_external_id' => self::cabinetBranch($f, $ext),
                ];

            case 'material':
                $name = trim((string)($f['name'] ?? ''));
                if ($name === '' || $folder || (string)($f['kind'] ?? '') !== 'Материал') {
                    return null;
                }
                return [
                    'external_id' => $ext, 'name' => $name, 'is_material' => 1,
                    'unit_external_id' => (string)($f['unit'] ?? ''),
                    'enabled' => $deleted || OnecValue::bool($f['archived'] ?? false) ? 0 : 1,
                ];

            case 'price':
                $price = OnecValue::amount($f['amount'] ?? 0);
                return $price > 0 && OnecValue::bool($f['active'] ?? true) ? ['external_id' => $ext, 'service_external_id' => $ext, 'price' => $price] : null;

            case 'cost':
                if (!$posted) {
                    return null;
                }
                $prices = $L($f['line_price'] ?? []);
                $factors = $L($f['line_factor'] ?? []);
                $rows = [];
                foreach ($L($f['line_item'] ?? []) as $n => $item) {
                    $factor = (float)($factors[$n] ?? 1) ?: 1.0;
                    $price = round(abs((float)($prices[$n] ?? 0)) / $factor, 4);
                    if ((string)$item !== '' && $price > 0) {
                        $rows[(string)$item] = ['external_id' => (string)$item, 'service_external_id' => (string)$item, 'price' => $price, 'material_only' => 1];
                    }
                }
                return $rows === [] ? null : ['_rows' => array_values($rows)];

            case 'norm':
                $material = (string)($f['material'] ?? '');
                $qty = (float)($f['qty'] ?? 0);
                return $material === '' || $qty <= 0 ? null : [
                    'external_id' => $ext . ':' . $material, 'service_external_id' => $ext, 'material_external_id' => $material, 'qty' => $qty,
                ];

            case 'shift':
                return $posted ? self::shifts($f) : null;

            case 'appointment':
                $start = OnecValue::ts($f['date_start'] ?? null);
                if ($start < 1) {
                    return null;
                }
                $state = self::one($f, 'states', (string)($f['state'] ?? ''));
                $service = '';
                foreach ($L($f['line_service'] ?? []) as $s) {
                    if ((string)$s !== '') {
                        $service = (string)$s;
                        break;
                    }
                }
                return [
                    'external_id' => $ext, 'dtstart' => $start, 'dtend' => OnecValue::ts($f['date_end'] ?? null),
                    'dt_create' => OnecValue::ts($f['date'] ?? null) ?: $start,
                    'status' => $deleted ? 'cancelled' : self::appointmentStatus($state),
                    'state_title' => trim((string)($state['title'] ?? '')),
                    'client_external_id' => (string)($f['patient_ref'] ?? ''),
                    'staff_external_id' => (string)($f['doctor_ref'] ?? ''),
                    'service_external_id' => $service,
                    'branch_external_id' => (string)($f['branch_ref'] ?? ''),
                ];

            case 'certificate':
                return $deleted ? null : self::certificate($ext, $f);

            case 'accrual':
                return $posted ? self::accruals($ext, $f) : null;

            case 'expense':
                if (!$posted || !OnecValue::bool($f['paid'] ?? false)) {
                    return null;
                }
                $at = OnecValue::ts($f['paid_at'] ?? null) ?: OnecValue::ts($f['date'] ?? null);
                $sum = OnecValue::amount($f['amount'] ?? 0);
                if ($at < 1 || $sum <= 0) {
                    return null;
                }
                $article = trim((string)(self::one($f, 'articles', (string)($f['article_ref'] ?? ''))['title'] ?? ''));
                return ['external_id' => $ext, 'summ' => round($sum, 2), 'dt' => $at, 'descr' => trim('1С ПП ' . (string)($f['number'] ?? '') . ' ' . $article)];

            case 'call':
                $kind = mb_strtolower((string)($f['kind'] ?? ''));
                $at = OnecValue::ts($f['date_fact'] ?? null) ?: OnecValue::ts($f['date'] ?? null);
                if ($deleted || $at < 1 || !str_contains($kind, 'звон')) {
                    return null;
                }
                $outcome = self::one($f, 'outcomes', (string)($f['outcome'] ?? ''));
                $result = '';
                if ($outcome !== [] && !OnecValue::bool($outcome['talked'] ?? true)) {
                    $result = 'no_answer';
                } elseif (OnecValue::bool($f['success'] ?? false)) {
                    $result = 'booked';
                }
                $source = (string)($f['source_ref'] ?? '');
                return [
                    'external_id' => $ext, 'dt' => $at, 'direction' => str_contains($kind, 'исход') ? 2 : 1, 'result' => $result,
                    'phone' => (string)($f['phone'] ?? ''),
                    'client_external_id' => (string)($f['patient_ref'] ?? ''),
                    'staff_external_id' => (string)(self::one($f, 'users', (string)($f['user_ref'] ?? ''))['staff'] ?? ''),
                    'branch_external_id' => (string)($f['branch_ref'] ?? ''),
                    'promo_source_external_id' => $source,
                    '_client' => $source !== '' ? ['source_ref' => $source] : [],
                ];
        }

        return null;
    }

    /** @param array<string,mixed> $state */
    private static function appointmentStatus(array $state): string
    {
        $kind = (string)($state['kind'] ?? '');
        $code = (string)($state['code'] ?? '');
        $title = mb_strtolower((string)($state['title'] ?? ''));
        if ($kind === 'Отменена' || $code === 'Отменена' || preg_match('/не\s+приш|не\s+состоял|неявк/u', $title) === 1) {
            return 'cancelled';
        }
        if ($kind === 'Выполнена' || in_array($code, ['Выполнена', 'Оплачена', 'Прием'], true)) {
            return 'done';
        }
        return 'planned';
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null
     */
    private static function shifts(array $f): ?array
    {
        $L = [OnecBitUmcConfiguration::class, 'lines'];
        $days = $L($f['line_day'] ?? []);
        $from = $L($f['line_from'] ?? []);
        $to = $L($f['line_to'] ?? []);
        $kinds = $L($f['line_kind'] ?? []);
        $since = (int)($f['_since'] ?? 0);
        $branch = (string)($f['branch_ref'] ?? '');
        $out = [];
        foreach ($L($f['line_staff'] ?? []) as $n => $staff) {
            $staff = (string)$staff;
            $day = OnecValue::date($days[$n] ?? null);
            if ($staff === '' || $day === null || (int)strtotime($day) < $since) {
                continue;
            }
            $key = $staff . ':' . $day;
            $out[$key] ??= ['external_id' => $key, 'staff_external_id' => $staff, 'branch_external_id' => $branch, 'cancelled' => 1, 'dtstart' => 0, 'dtend' => 0];
            if (!OnecValue::bool(self::one($f, 'kinds', (string)($kinds[$n] ?? ''))['working'] ?? false)) {
                continue;
            }
            $a = substr((string)($from[$n] ?? ''), 11, 8);
            $b = substr((string)($to[$n] ?? ''), 11, 8);
            if ($a === '' || $b === '') {
                continue;
            }
            $s = (int)strtotime($day . ' ' . $a);
            $e = (int)strtotime($day . ' ' . $b);
            if ($e <= $s) {
                continue;
            }
            $cur = $out[$key];
            $out[$key]['cancelled'] = 0;
            $out[$key]['dtstart'] = $cur['dtstart'] > 0 ? min($cur['dtstart'], $s) : $s;
            $out[$key]['dtend'] = max($cur['dtend'], $e);
        }
        return $out === [] ? null : ['_rows' => array_values($out)];
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null
     */
    private static function certificate(string $ext, array $f): ?array
    {
        $sale = OnecValue::amount($f['amount'] ?? 0);
        $kind = self::one($f, 'kinds', (string)($f['kind'] ?? ''));
        if ($sale <= 0 || $kind === []) {
            return null;
        }
        $created = OnecValue::ts($f['date_start'] ?? null);
        $term = (string)($kind['term'] ?? '');
        $expire = 0;
        if (str_contains((string)($kind['term_type'] ?? ''), 'Int') && (int)$term > 0 && $created > 0) {
            $expire = (int)strtotime('+' . (int)$term . ' months', $created);
        } elseif (str_contains($term, 'T')) {
            $expire = OnecValue::ts($term);
        }
        $nominal = OnecValue::amount($kind['nominal'] ?? 0);
        $row = [
            'external_id' => $ext, 'title' => trim((string)($kind['title'] ?? '')), 'sale_amount' => $sale,
            'dt_create' => $created, 'dt_expire' => $expire, 'archived' => OnecValue::bool($f['archived'] ?? false) ? 1 : 0,
            'client_external_id' => (string)($f['patient_ref'] ?? ''),
        ];
        if ((string)($kind['type'] ?? '') === 'НаУслуги') {
            $used = 0.0;
            foreach (self::rows($f, 'used', $ext) as $u) {
                $used += (float)($u['qty'] ?? 0);
            }
            $qty = (int)round($nominal);
            return $row + [
                'kind' => 'abon', 'face_value' => $sale, 'qty' => $qty, 'used_qty' => (int)round($used),
                'used_amount' => $qty > 0 ? round($sale * min(1.0, $used / $qty), 2) : 0,
                'service_external_id' => (string)($kind['service'] ?? ''),
            ];
        }
        $spent = 0.0;
        foreach (self::rows($f, 'spent', $ext) as $u) {
            $spent += OnecValue::amount($u['amount'] ?? 0);
        }
        return $row + ['kind' => 'money', 'face_value' => $nominal > 0 ? $nominal : $sale, 'used_amount' => round($spent, 2)];
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null
     */
    private static function accruals(string $ext, array $f): ?array
    {
        $L = [OnecBitUmcConfiguration::class, 'lines'];
        $at = OnecValue::ts($f['period_end'] ?? null) ?: OnecValue::ts($f['date'] ?? null);
        if ($at < 1) {
            return null;
        }
        $amounts = $L($f['line_amount'] ?? []);
        $periods = $L($f['line_period'] ?? []);
        $sum = [];
        $period = [];
        foreach ($L($f['line_staff'] ?? []) as $n => $staff) {
            $staff = (string)$staff;
            if ($staff === '') {
                continue;
            }
            $sum[$staff] = ($sum[$staff] ?? 0.0) + (float)($amounts[$n] ?? 0);
            $p = OnecValue::ts($periods[$n] ?? null);
            $period[$staff] ??= date('Y-m', $p > 0 ? $p : $at);
        }
        $deduct = $L($f['deduct_amount'] ?? []);
        foreach ($L($f['deduct_staff'] ?? []) as $n => $staff) {
            $staff = (string)$staff;
            if ($staff !== '') {
                $sum[$staff] = ($sum[$staff] ?? 0.0) - abs((float)($deduct[$n] ?? 0));
            }
        }
        $rows = [];
        foreach ($sum as $staff => $v) {
            $v = round($v, 2);
            if ($v == 0.0) {
                continue;
            }
            $rows[] = [
                'external_id' => $ext . ':' . $staff, 'staff_external_id' => (string)$staff, 'dt' => $at,
                'summ' => abs($v), 'direction' => $v < 0 ? -1 : 1, 'period' => $period[$staff] ?? date('Y-m', $at),
            ];
        }
        return $rows === [] ? null : ['_rows' => $rows];
    }

    /** Branch of a room: where schedules use it, else its department, else the branch of its folder's rooms. */
    private static function cabinetBranch(array $f, string $ext): string
    {
        $usage = (array)($f['_lookups']['usage'] ?? []);
        $rooms = (array)($f['_lookups']['rooms'] ?? []);
        $ck = count($usage) . ':' . count($rooms) . ':' . (string)array_key_first($usage);
        if (!isset(self::$cabinetBranches[$ck])) {
            $votes = [];
            foreach ($usage as $docs) {
                foreach ($docs as $d) {
                    $b = (string)($d['branch_ref'] ?? '');
                    if ($b === '') {
                        continue;
                    }
                    foreach (array_unique(array_map('strval', OnecBitUmcConfiguration::lines($d['room'] ?? []))) as $room) {
                        if ($room !== '') {
                            $votes[$room][$b] = ($votes[$room][$b] ?? 0) + 1;
                        }
                    }
                }
            }
            $map = [];
            foreach ($votes as $room => $v) {
                arsort($v);
                $map[(string)$room] = (string)array_key_first($v);
            }
            $folders = [];
            foreach ($rooms as $id => $list) {
                $r = $list[0];
                $b = $map[(string)$id] ?? self::departmentBranch($f, (string)($r['department'] ?? ''));
                $parent = (string)($r['parent'] ?? '');
                if ($b !== '' && $parent !== '') {
                    $folders[$parent][$b] = ($folders[$parent][$b] ?? 0) + 1;
                }
            }
            foreach ($folders as $id => $v) {
                arsort($v);
                $map['folder:' . $id] = (string)array_key_first($v);
            }
            self::$cabinetBranches = [$ck => $map];
        }
        $map = self::$cabinetBranches[$ck];
        return $map[$ext] ?? (self::departmentBranch($f, (string)($f['department'] ?? '')) ?: ($map['folder:' . (string)($f['parent'] ?? '')] ?? ''));
    }

    /**
     * @param array<string,mixed> $f
     * @return list<array<string,mixed>>
     */
    private static function rows(array $f, string $lookup, string $id): array
    {
        $r = $id !== '' ? ($f['_lookups'][$lookup][$id] ?? []) : [];
        return is_array($r) ? $r : [];
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    private static function one(array $f, string $lookup, string $id): array
    {
        return self::rows($f, $lookup, $id)[0] ?? [];
    }

    /**
     * @param array<string,list<array<string,mixed>>> $base
     * @return array<string,list<array<string,mixed>>>
     */
    public static function fixtures(array $base): array
    {
        $g = static fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
        $c = static fn (int $n, string $title, array $more = []): array => $more + ['Ref_Key' => $g($n), 'Description' => $title, 'DeletionMark' => false];
        foreach ($base['Catalog_Сотрудники'] as $i => $d) {
            $base['Catalog_Сотрудники'][$i]['Подразделение_Key'] = $g(611);
            if (empty($d['IsFolder'])) {
                $base['Catalog_Сотрудники'][$i]['Должность_Key'] = $g(701 + ($i % 2));
            }
        }
        foreach ($base['Catalog_Номенклатура'] as $i => $s) {
            $base['Catalog_Номенклатура'][$i]['КатегорияВыработки_Key'] = $g(621);
            $base['Catalog_Номенклатура'][$i]['БазоваяЕдиницаИзмерения_Key'] = $g(631);
        }
        foreach ($base['Document_ОказаниеУслуг'] as $i => $d) {
            $base['Document_ОказаниеУслуг'][$i]['Филиал_Key'] = $g(601);
        }
        $cards = $contacts = [];
        foreach ([1 => 'Тестов Тест Тестович', 2 => 'Образцова Анна Ивановна', 3 => 'Пробный Пётр Петрович', 4 => 'Записанный Иван Ильич'] as $n => $name) {
            $cards[] = ['Ref_Key' => $g($n), 'Description' => $name, 'ДатаРождения' => '1980-02-03T00:00:00', 'Пол' => $n === 2 ? 'Женский' : 'Мужской', 'ИсточникИнформации_Key' => $g(641)];
            $contacts[] = ['Объект' => $g($n), 'Тип' => 'Телефон', 'Вид_Key' => $g(651), 'ЗначениеПоУмолчанию' => true, 'Представление' => '+7 (999) 111-00-0' . $n];
            $contacts[] = ['Объект' => $g($n), 'Тип' => 'АдресЭлектроннойПочты', 'Вид_Key' => $g(652), 'ЗначениеПоУмолчанию' => true, 'Представление' => "p{$n}@example.invalid"];
            $contacts[] = ['Объект' => $g($n), 'Тип' => 'Адрес', 'Вид_Key' => $g(653), 'ЗначениеПоУмолчанию' => true, 'Представление' => 'г. Тестовск, ул. Примерная, д. ' . $n];
        }
        $time = static fn (string $hm): string => '0001-01-01T' . $hm . ':00';

        return $base + [
            'Catalog_Филиалы' => [$c(601, 'Клиника Центр', ['Code' => '000000001']), $c(602, 'Клиника Север', ['Code' => '000000002'])],
            'Catalog_Подразделения' => [['Ref_Key' => $g(611), 'Филиал_Key' => $g(601)]],
            'Catalog_Должности' => [$c(701, 'Врач-терапевт'), $c(702, 'Медицинская сестра')],
            'Catalog_КатегорииВыработки' => [$c(620, 'Терапия', ['IsFolder' => true, 'Parent_Key' => self::ZERO]), $c(621, 'Кардиология', ['IsFolder' => false, 'Parent_Key' => $g(620)])],
            'Catalog_КлассификаторЕдиницИзмерения' => [$c(631, 'шт')],
            'Catalog_ИсточникиИнформации' => [$c(641, 'Рекомендация')],
            'Catalog_Склады' => [$c(645, 'Основной склад', ['Code' => '000000001', 'IsFolder' => false, 'Филиал_Key' => $g(601)])],
            'Catalog_СоглашенияСтрахования' => [$c(801, 'ДМС клиника', ['НомерДоговора' => 'Д-1', 'ДатаНачала' => '2026-01-01T00:00:00', 'ДатаОкончания' => '2026-12-31T00:00:00'])],
            'Catalog_ВидыПолисов' => [$c(802, 'ДМС базовый', ['IsFolder' => false, 'Тип' => 'ДМС', 'СоглашениеСтрахования_Key' => $g(801), 'ЛимитированноеНаправление' => true, 'УчетОстаткаПоГарантийнымПисьмам' => false])],
            'Catalog_СтраховыеПолисы' => [[
                'Ref_Key' => $g(803), 'Description' => 'полис', 'DeletionMark' => false, 'Owner_Key' => $g(1),
                'ВидПолиса_Key' => $g(802), 'Серия' => 'АА', 'Номер' => '1001',
                'СрокДействияНачало' => '2026-01-01T00:00:00', 'СрокДействия' => '2026-12-31T00:00:00', 'НеДействителен' => false,
            ]],
            'Catalog_ВидыКонтактнойИнформации' => [['Ref_Key' => $g(651), 'PredefinedDataName' => 'ТелефонСотовый'], ['Ref_Key' => $g(652), 'PredefinedDataName' => 'АдресЭлектроннойПочтыДомашний'], ['Ref_Key' => $g(653), 'PredefinedDataName' => 'АдресЮридический']],
            'Document_ЛистокНетрудоспособности' => [[
                'Ref_Key' => $g(791), 'Date' => '2026-03-01T10:00:00', 'DeletionMark' => false, 'Клиент_Key' => $g(1),
                'Фамилия' => 'Тестов', 'Имя' => 'Тест', 'Отчество' => 'Тестович', 'ДатаРождения' => '1960-02-03T00:00:00', 'Пол' => 'Мужской',
            ]],
            'Document_СправкаДляНалоговой' => [[
                'Ref_Key' => $g(792), 'Date' => '2026-03-01T10:00:00', 'DeletionMark' => false, 'Клиент_Key' => $g(2),
                'Налогоплательщик' => 'Образцова Анна Ивановна', 'ДатаРождения' => '1975-04-05T00:00:00', 'ПациентЯвляетсяНалогоплательщиком' => true,
            ]],
            'InformationRegister_СообщенияSMS' => [
                ['Получатель' => $g(3), 'ДатаСоздания' => '2026-03-01T10:00:00', 'Текст' => 'Здравствуйте, Пётр Петрович! Напоминаем о записи.'],
                ['Получатель' => $g(4), 'ДатаСоздания' => '2026-03-01T10:00:00', 'Текст' => 'Уважаемый Записанный Иван Ильич! Вы записаны.'],
            ],
            'Catalog_ДокументыУдостоверяющиеЛичность' => [['Ref_Key' => $g(793), 'Description' => 'Паспорт гражданина Российской Федерации']],
            'InformationRegister_ПаспортныеДанные' => [[
                'Period' => '2026-01-01T00:00:00', 'ФизЛицо_Key' => $g(1), 'ДокументВид_Key' => $g(793), 'ДокументСерия' => '00 00',
                'ДокументНомер' => '000000', 'ДокументДатаВыдачи' => '2005-01-01T00:00:00', 'ДокументКемВыдан' => 'Тестовый отдел',
            ]],
            'Catalog_Клиенты' => $cards,
            'InformationRegister_КонтактнаяИнформация' => $contacts,
            'Catalog_Оборудование' => [$c(661, 'Кабинет 1', ['Code' => '000000011', 'IsFolder' => false, 'Parent_Key' => self::ZERO, 'Подразделение_Key' => $g(611)])],
            'InformationRegister_УчетнаяПолитикаФилиалов' => [['Филиал_Key' => $g(601), 'ОсновнойПрейскурант_Key' => $g(671)]],
            'InformationRegister_ЦеныНоменклатуры_RecordType' => [
                ['Period' => '2026-01-01T00:00:00', 'Active' => true, 'Прейскурант' => $g(671), 'Номенклатура' => $g(201), 'Цена' => 2000],
                ['Period' => '2026-04-01T00:00:00', 'Active' => true, 'Прейскурант' => $g(671), 'Номенклатура' => $g(201), 'Цена' => 2500],
                ['Period' => '2026-04-01T00:00:00', 'Active' => true, 'Прейскурант' => $g(672), 'Номенклатура' => $g(202), 'Цена' => 9999],
            ],
            'Document_ПоступлениеТоваровУслуг' => [[
                'Ref_Key' => $g(681), 'Date' => '2026-03-01T10:00:00', 'Posted' => true, 'DeletionMark' => false,
                'Товары' => [['Номенклатура_Key' => $g(204), 'Цена' => 12.5, 'Коэффициент' => 1]],
            ]],
            'InformationRegister_НормыРасходаМатериалов' => [['Номенклатура_Key' => $g(201), 'Материал_Key' => $g(204), 'Норма' => 2]],
            'Catalog_ВидыВремениГрафика' => [['Ref_Key' => $g(691), 'РабочееВремя' => true], ['Ref_Key' => $g(692), 'РабочееВремя' => false]],
            'Document_УстановкаГрафиковРаботы' => [[
                'Ref_Key' => $g(701), 'Date' => '2026-04-20T10:00:00', 'Posted' => true, 'DeletionMark' => false, 'Филиал_Key' => $g(601),
                'ГрафикиРаботы' => [
                    ['Сотрудник_Key' => $g(101), 'Кабинет_Key' => $g(661), 'Дата' => '2026-05-01T00:00:00', 'ВремяНачала' => $time('09:00'), 'ВремяОкончания' => $time('17:00'), 'ВидВремени_Key' => $g(691)],
                    ['Сотрудник_Key' => $g(101), 'Кабинет_Key' => $g(661), 'Дата' => '2026-05-01T00:00:00', 'ВремяНачала' => $time('13:00'), 'ВремяОкончания' => $time('14:00'), 'ВидВремени_Key' => $g(692)],
                    ['Сотрудник_Key' => $g(102), 'Кабинет_Key' => $g(661), 'Дата' => '2026-05-02T00:00:00', 'ВремяНачала' => $time('15:00'), 'ВремяОкончания' => $time('20:00'), 'ВидВремени_Key' => $g(691)],
                ],
            ]],
            'Catalog_ВидыСостоянийЗаявок' => [
                ['Ref_Key' => $g(711), 'Description' => 'Запланирована', 'ТипСостояния' => 'Выполняется', 'PredefinedDataName' => 'Запланирована'],
                ['Ref_Key' => $g(712), 'Description' => 'Не пришел', 'ТипСостояния' => 'Выполнена', 'PredefinedDataName' => ''],
            ],
            'Document_Заявка' => [
                ['Ref_Key' => $g(721), 'Date' => '2026-04-25T10:00:00', 'DeletionMark' => false, 'ДатаНачала' => '2026-05-07T10:00:00', 'ДатаОкончания' => '2026-05-07T10:30:00',
                    'Клиент_Key' => $g(4), 'Сотрудник_Key' => $g(101), 'Филиал_Key' => $g(601), 'Состояние_Key' => $g(711), 'Примечание' => 'вымышленное примечание',
                    'Работы' => [['Номенклатура_Key' => $g(201)]]],
                ['Ref_Key' => $g(722), 'Date' => '2026-04-26T10:00:00', 'DeletionMark' => false, 'ДатаНачала' => '2026-05-08T11:00:00', 'ДатаОкончания' => '2026-05-08T11:30:00',
                    'Клиент_Key' => $g(1), 'Сотрудник_Key' => $g(102), 'Филиал_Key' => $g(602), 'Состояние_Key' => $g(712), 'Работы' => []],
            ],
            'Catalog_ВидыСертификатов' => [
                ['Ref_Key' => $g(731), 'Description' => 'Подарочный сертификат', 'ТипСертификата' => 'НаОплату', 'Номинал' => 0, 'Номенклатура_Key' => self::ZERO, 'СрокДействия' => '12', 'СрокДействия_Type' => 'Edm.Int64'],
                ['Ref_Key' => $g(732), 'Description' => 'Курс из 5 процедур', 'ТипСертификата' => 'НаУслуги', 'Номинал' => 5, 'Номенклатура_Key' => $g(202), 'СрокДействия' => '0001-01-01T00:00:00', 'СрокДействия_Type' => 'Edm.DateTime'],
            ],
            'Catalog_Сертификаты' => [
                ['Ref_Key' => $g(741), 'Description' => 'Тестов Тест', 'DeletionMark' => false, 'Архив' => false, 'ВидСертификата_Key' => $g(731), 'ВладелецКарты_Key' => $g(1), 'СуммаПродажи' => 5000, 'ДатаНачалаДействия' => '2026-05-01T00:00:00'],
                ['Ref_Key' => $g(742), 'Description' => 'Образцова Анна', 'DeletionMark' => false, 'Архив' => false, 'ВидСертификата_Key' => $g(732), 'ВладелецКарты_Key' => $g(2), 'СуммаПродажи' => 10000, 'ДатаНачалаДействия' => '2026-05-02T00:00:00'],
            ],
            'Document_ОказаниеУслуг_Оплата' => [['Ref_Key' => $g(301), 'LineNumber' => '1', 'Сертификат_Key' => $g(741), 'Сумма' => 1500]],
            'Document_ОказаниеУслуг_Работы' => [['Ref_Key' => $g(302), 'LineNumber' => '1', 'Сертификат_Key' => $g(742), 'Количество' => 1]],
            'Document_НачислениеЗарплаты' => [[
                'Ref_Key' => $g(751), 'Date' => '2026-04-30T12:00:00', 'Posted' => true, 'DeletionMark' => false, 'КонецПериода' => '2026-04-30T00:00:00',
                'Начисления' => [
                    ['Сотрудник_Key' => $g(101), 'Результат' => 50000, 'ПериодНачисления' => '2026-04-01T00:00:00'],
                    ['Сотрудник_Key' => $g(101), 'Результат' => 10000, 'ПериодНачисления' => '2026-04-01T00:00:00'],
                ],
                'Удержания' => [],
            ]],
            'Catalog_СтатьиДвиженияДенежныхСредств' => [$c(795, 'Оплата поставщикам')],
            'Document_ПлатежноеПоручениеИсходящее' => [[
                'Ref_Key' => $g(796), 'Date' => '2026-05-04T12:00:00', 'Number' => 'Т-1', 'Posted' => true, 'DeletionMark' => false,
                'Оплачено' => true, 'ДатаОплаты' => '2026-05-04T12:00:00', 'СуммаДокумента' => 7000, 'Филиал_Key' => $g(601),
                'СтатьяДвиженияДенежныхСредств_Key' => $g(795), 'Комментарий' => 'вымышленный комментарий',
            ]],
            'Catalog_Пользователи' => [['Ref_Key' => $g(761), 'Сотрудник_Key' => $g(102)]],
            'Catalog_ИсходыЗвонка' => [['Ref_Key' => $g(771), 'ОбщениеСостоялось' => true]],
            'Document_Событие' => [[
                'Ref_Key' => $g(781), 'Date' => '2026-05-03T09:00:00', 'ДатаФакт' => '2026-05-03T09:00:00', 'DeletionMark' => false,
                'ВидСобытия' => 'ВходящийЗвонок', 'Клиент_Key' => $g(2), 'Ответственный_Key' => $g(761), 'Филиал_Key' => $g(601),
                'ИсточникИнформации_Key' => $g(641), 'ИсходЗвонка_Key' => $g(771), 'УспешностьЗвонка' => true, 'НомерТелефона' => '+7 (999) 111-00-02',
            ]],
        ];
    }
}
