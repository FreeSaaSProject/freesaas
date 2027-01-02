<?php
declare(strict_types=1);
return [
    'onec_stoma.module.name' => '1C: Medicine. Dentistry',
    'onec_stoma.module.description' => 'Field map of 1C:Medicine. Dentistry for the 1C hub: patients, doctors, services and visits. Pull uses OData; push uses the official HTTP booking API. DRAFT.',
    'onec_stoma.module.summary' => 'Enable together with the 1C hub (onec) for a dental clinic that keeps patients and the appointment book in 1C:Medicine. Dentistry. Draft: OData names are not checked against a real base yet. Push stays off until the connection enables it; then clients and appointments go out through /hs/api/v1/.',
    'onec_stoma.module.offer' => '1C dentistry',
    'onec_stoma.module.pitch' => 'Patients, doctors, services and visits from 1C dentistry',
];
