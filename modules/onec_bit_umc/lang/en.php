<?php
declare(strict_types=1);
return [
    'onec_bit_umc.module.name' => '1C: BIT.UMC (medical information system)',
    'onec_bit_umc.module.description' => 'Field map of the BIT.UMC 1C configuration for the 1C hub: patients, doctors, services, visits, payments, refunds. DRAFT.',
    'onec_bit_umc.module.summary' => 'Enable together with the 1C hub (onec) for a clinic that keeps its patients and cash in BIT.UMC. Draft: object and field names are not checked against a real base yet; compare with $metadata first and correct them in var/onec/overrides/onec_bit_umc.json. In the pseudonymized mode names, addresses and diagnoses are never requested.',
    'onec_bit_umc.module.offer' => '1C: BIT.UMC (medical)',
    'onec_bit_umc.module.pitch' => 'Patients, doctors, services, visits and payments from BIT.UMC',
];
