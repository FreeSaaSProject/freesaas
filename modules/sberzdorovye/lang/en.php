<?php
declare(strict_types=1);

return [
    'sberzdorovye.module.name' => 'SberZdorovye (Partner API)',
    'sberzdorovye.module.description' => 'Online booking and pull JSON API for SberZdorovye (clinics, doctors, services, slots, tickets)',
    'sberzdorovye.module.summary' => 'Enable for clinics listed on SberZdorovye: token-authenticated pull endpoints for clinics, doctors, services, slots, and appointment create/cancel/status. Requires clients, booking, catalog, workweeks.',

    'sberzdorovye.perm.view' => 'SberZdorovye: view status and logs',
    'sberzdorovye.perm.edit' => 'SberZdorovye: preview feed and edit settings',

    'sberzdorovye.menu.group' => 'SberZdorovye',
    'sberzdorovye.menu.status' => 'SberZdorovye status',
    'sberzdorovye.menu.settings' => 'SberZdorovye settings',

    'sberzdorovye.title.status' => 'SberZdorovye Integration',
    'sberzdorovye.title.settings' => 'SberZdorovye Settings',

    'sberzdorovye.btn.preview_feed' => 'Preview feed',
    'sberzdorovye.btn.settings' => 'Settings',
    'sberzdorovye.btn.save' => 'Save',

    'sberzdorovye.mode.stub' => 'Stub (local dry-run)',
    'sberzdorovye.mode.live' => 'Live (Partner API)',

    'sberzdorovye.status.mode' => 'Mode',
    'sberzdorovye.status.doctors_bound' => 'Doctors bound',
    'sberzdorovye.status.services_bound' => 'Services mapped',
    'sberzdorovye.status.appointments' => 'Appointments via SberZdorovye',

    'sberzdorovye.section.doctors' => 'Bound specialists',
    'sberzdorovye.section.log' => 'Exchange log',
    'sberzdorovye.section.api' => 'Partner API token',
    'sberzdorovye.section.clinic' => 'Clinic',
    'sberzdorovye.section.export' => 'Schedule options',

    'sberzdorovye.col.doctor' => 'Specialist',
    'sberzdorovye.col.external_id' => 'Doctor ID',
    'sberzdorovye.col.specialty' => 'Specialty',
    'sberzdorovye.col.booking' => 'Online booking',
    'sberzdorovye.col.profile' => 'Profile',
    'sberzdorovye.col.time' => 'Time',
    'sberzdorovye.col.action' => 'Action',
    'sberzdorovye.col.status' => 'Status',
    'sberzdorovye.col.details' => 'Details',

    'sberzdorovye.empty.doctors' => 'No specialists bound yet. Configure the SberZdorovye section on a staff edit page.',
    'sberzdorovye.empty.log' => 'No exchange log entries yet.',

    'sberzdorovye.field.mode' => 'Mode',
    'sberzdorovye.field.api_token' => 'API token (X-Sberzdorovye-Token / Bearer)',
    'sberzdorovye.field.token_hint' => 'Leave blank to keep the current value.',
    'sberzdorovye.field.clinic_external_id' => 'Clinic external ID',
    'sberzdorovye.field.clinic_name' => 'Clinic name',
    'sberzdorovye.field.horizon_days' => 'Slot horizon (days)',
    'sberzdorovye.field.slot_step_min' => 'Slot step (minutes)',

    'sberzdorovye.user_edit.title' => 'SberZdorovye (Partner API)',
    'sberzdorovye.user_edit.booking_enabled' => 'Allow online booking via SberZdorovye',
    'sberzdorovye.user_edit.external_id' => 'Doctor ID in SberZdorovye',
    'sberzdorovye.user_edit.profile_url' => 'SberZdorovye profile URL',
    'sberzdorovye.user_edit.specialty' => 'Specialty',
    'sberzdorovye.user_edit.primary_product' => 'Primary consultation service',
    'sberzdorovye.user_edit.primary_product_none' => '— not selected —',

    'sberzdorovye.yes' => 'Yes',
    'sberzdorovye.no' => 'No',

    'sberzdorovye.flash.saved' => 'SberZdorovye settings saved.',
    'sberzdorovye.flash.preview_ok' => 'Feed previewed: {doctors} doctors, {services} services, {slots} slots.',
    'sberzdorovye.flash.service_saved' => 'Service mapping saved.',
    'sberzdorovye.err.action' => 'Unknown action.',
    'sberzdorovye.module.offer' => 'SberZdorovye',
    'sberzdorovye.module.pitch' => 'Doctor schedules and patient bookings from the platform',
];
