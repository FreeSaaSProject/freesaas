<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ProstorSmsClient.php';

SmsProviders::register('prostor', [
    'module' => 'sms_prostor',
    'label_key' => 'sms_prostor.module.name',
    'client_class' => 'ProstorSmsClient',
    'unverified' => true,
    'hint_key' => 'sms_prostor.settings.hint',
    'fields' => [
        ['key' => 'login', 'type' => 'text', 'label_key' => 'sms_prostor.field.login', 'max' => 80],
        ['key' => 'password', 'type' => 'password', 'label_key' => 'sms_prostor.field.password', 'max' => 120],
        ['key' => 'sender', 'type' => 'text', 'label_key' => 'sms_prostor.field.sender', 'max' => 11],
    ],
]);
