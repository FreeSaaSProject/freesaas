<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AlfaSmsClient.php';

SmsProviders::register('alfasms', [
    'module' => 'sms_alfasms',
    'label_key' => 'sms_alfasms.module.name',
    'client_class' => 'AlfaSmsClient',
    'unverified' => true,
    'hint_key' => 'sms_alfasms.settings.hint',
    'fields' => [
        ['key' => 'api_key', 'type' => 'password', 'label_key' => 'sms_alfasms.field.api_key', 'max' => 120],
        ['key' => 'email', 'type' => 'text', 'label_key' => 'sms_alfasms.field.email', 'max' => 120],
        ['key' => 'password', 'type' => 'password', 'label_key' => 'sms_alfasms.field.password', 'max' => 120],
        ['key' => 'sender', 'type' => 'text', 'label_key' => 'sms_alfasms.field.sender', 'max' => 11],
    ],
]);
