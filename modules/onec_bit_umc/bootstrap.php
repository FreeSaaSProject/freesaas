<?php
declare(strict_types=1);

require_once base_path('modules/onec/lib/OnecConfigurations.php');
require_once base_path('modules/onec/lib/OnecValue.php');
require_once base_path('modules/onec/lib/OnecWriteTransport.php');
require_once base_path('modules/onec/lib/OnecWritable.php');
require_once __DIR__ . '/lib/OnecBitUmcExtensions.php';
require_once __DIR__ . '/lib/OnecBitUmcConfiguration.php';

OnecConfigurations::register(new OnecBitUmcConfiguration(), 'onec_bit_umc');
