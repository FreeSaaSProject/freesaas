<?php
declare(strict_types=1);
return [
    'onec_bit_umc.module.name' => '1C: BIT.UMC (medical information system)',
    'onec_bit_umc.module.description' => 'Field map of the BIT.UMC 1C configuration for the 1C hub: patients, doctors, services and prices, visits, payments, refunds, branches, schedules, appointments, certificates, payroll. DRAFT.',
    'onec_bit_umc.module.summary' => 'Enable together with the 1C hub (onec) for a clinic that keeps its patients and cash in BIT.UMC. Draft: object names were checked against $metadata of BIT.UMC KORP 2.1.25; totals still need reconciling with 1C reports. In the pseudonymized mode a patient is only a reference from a document; names, phones and comments are never requested. The identified mode needs the published Clients catalog and the contact information register. Optional objects that 1C does not expose are skipped.',
    'onec_bit_umc.module.offer' => '1C: BIT.UMC (medical)',
    'onec_bit_umc.module.pitch' => 'Patients, doctors, services, visits and payments from BIT.UMC',
    'onec_bit_umc.change.branch_cash.title' => '1C: payments and expenses by branch',
    'onec_bit_umc.change.branch_cash.benefit' => 'Patient payments and outgoing bank payments from 1C land on the branch account, and expenses show in the ledger.',
    'onec_bit_umc.change.real_map.title' => 'BIT.UMC: map checked against a clinic base',
    'onec_bit_umc.change.real_map.benefit' => 'Pull reads staff, nomenclature, service sales and appointments. Write-back creates an appointment in 1C.',
    'onec_bit_umc.change.header_sum.title' => 'BIT.UMC: visit sum from the document header',
    'onec_bit_umc.change.header_sum.benefit' => 'The visit journal stores the document sum. A refund with no cash or card line uses the header sum.',
    'onec_bit_umc.change.pay_kinds.title' => 'BIT.UMC: payment kinds kept apart from cash',
    'onec_bit_umc.change.pay_kinds.benefit' => 'Cash and card stay in the ledger. Certificate and company payments are counted separately.',
    'onec_bit_umc.change.warehouses.title' => 'BIT.UMC: warehouses from the catalogue',
    'onec_bit_umc.change.warehouses.benefit' => 'Warehouse cards are loaded from 1C. Stock balances from warehouse documents are not posted yet.',
    'onec_bit_umc.change.insurance.title' => 'BIT.UMC: policies and insurance visits',
    'onec_bit_umc.change.insurance.benefit' => 'Policy kinds, agreements and policies load from 1C. A visit with an insurance counterparty goes to a separate journal.',
    'onec_bit_umc.change.staff_positions.title' => 'BIT.UMC: staff positions',
    'onec_bit_umc.change.staff_positions.benefit' => 'The staff list shows the 1C job title when the employee has one.',
];
