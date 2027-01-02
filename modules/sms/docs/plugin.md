# SMS plugin (`type=sms`)

One aggregator = one module. `tables: []`. Hub owns `base_sms_sends`.

```php
SmsProviders::register('mysms', [
    'module' => 'sms_my',
    'label_key' => 'sms_my.module.name',
    'client_class' => 'MySmsClient',
    'unverified' => true,
    'hint_key' => 'sms_my.settings.hint',
    'fields' => [
        ['key' => 'login', 'type' => 'text', 'label_key' => 'sms_my.field.login'],
        ['key' => 'password', 'type' => 'password', 'label_key' => 'sms_my.field.password'],
    ],
]);
```

Client methods: `send`, `status`, `balance`. Do not implement a second cascade.
