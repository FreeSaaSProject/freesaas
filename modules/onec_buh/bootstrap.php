<?php
declare(strict_types=1);

require_once base_path('modules/onec/lib/OnecConfigurations.php');
require_once base_path('modules/onec/lib/OnecValue.php');
require_once __DIR__ . '/lib/OnecBuhConfiguration.php';

OnecConfigurations::register(new OnecBuhConfiguration(), 'onec_buh');
