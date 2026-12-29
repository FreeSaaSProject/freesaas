<?php
declare(strict_types=1);

return [
    'napopravku.module.name' => 'NaPopravku (RTA API)',
    'napopravku.module.description' => 'Online booking, schedule, doctor and service sync with NaPopravku via RTA API',
    'napopravku.module.summary' => 'Enable for clinics listed on NaPopravku: push clinics/doctors/services and 30-day slots (every 10 min) and poll inbound appointments via RTA API. Requires clients, booking, catalog, workweeks.',

    'napopravku.perm.view' => 'NaPopravku: view status and sync logs',
    'napopravku.perm.edit' => 'NaPopravku: run sync and edit settings',

    'napopravku.menu.group' => 'NaPopravku',
    'napopravku.menu.status' => 'NaPopravku status',
    'napopravku.menu.settings' => 'NaPopravku settings',

    'napopravku.title.status' => 'NaPopravku Integration (RTA API)',
    'napopravku.title.settings' => 'NaPopravku Settings',

    'napopravku.cron.poll_appointments' => 'NaPopravku: poll inbound appointments',
    'napopravku.cron.push_schedule' => 'NaPopravku: push free slots',
    'napopravku.cron.push_catalog' => 'NaPopravku: push clinics, doctors and services',

    'napopravku.btn.ping' => 'Test connection',
    'napopravku.btn.push_catalog' => 'Push catalog',
    'napopravku.btn.push_schedule' => 'Push slots',
    'napopravku.btn.poll_appointments' => 'Poll appointments',
    'napopravku.btn.settings' => 'Settings',
    'napopravku.btn.save' => 'Save',

    'napopravku.mode.stub' => 'Stub (local dry-run, no outbound HTTP)',
    'napopravku.mode.live' => 'Live (RTA API)',

    'napopravku.status.mode' => 'Mode',
    'napopravku.status.doctors_bound' => 'Doctors bound',
    'napopravku.status.services_bound' => 'Services mapped',
    'napopravku.status.appointments' => 'Appointments via NaPopravku',

    'napopravku.section.doctors' => 'Bound specialists',
    'napopravku.section.log' => 'Sync log',
    'napopravku.section.api' => 'RTA API connection',
    'napopravku.section.clinic' => 'Clinic',
    'napopravku.section.export' => 'Export options',

    'napopravku.col.doctor' => 'Specialist',
    'napopravku.col.external_id' => 'MIS / RTA ID',
    'napopravku.col.specialty' => 'Specialty',
    'napopravku.col.booking' => 'Online booking',
    'napopravku.col.profile' => 'Profile',
    'napopravku.col.time' => 'Time',
    'napopravku.col.action' => 'Action',
    'napopravku.col.status' => 'Status',
    'napopravku.col.details' => 'Details',

    'napopravku.empty.doctors' => 'No specialists bound yet. Configure the NaPopravku section on a staff edit page.',
    'napopravku.empty.log' => 'No sync log entries yet.',

    'napopravku.field.mode' => 'Mode',
    'napopravku.field.api_base_url' => 'RTA API base URL',
    'napopravku.field.api_token' => 'RTA API Bearer token',
    'napopravku.field.token_hint' => 'Leave blank to keep the current value.',
    'napopravku.field.clinic_external_id' => 'Clinic external ID (mis_clinic_id)',
    'napopravku.field.clinic_name' => 'Clinic name',
    'napopravku.field.horizon_days' => 'Slot export horizon (days)',
    'napopravku.field.slot_step_min' => 'Slot step (minutes)',
    'napopravku.field.cron_enabled' => 'Enable Cron auto-sync',

    'napopravku.user_edit.title' => 'NaPopravku (RTA API)',
    'napopravku.user_edit.booking_enabled' => 'Allow online booking via NaPopravku',
    'napopravku.user_edit.external_id' => 'Doctor ID (mis_doctor_id)',
    'napopravku.user_edit.profile_url' => 'NaPopravku profile URL',
    'napopravku.user_edit.specialty' => 'Specialty',
    'napopravku.user_edit.primary_product' => 'Primary consultation service',
    'napopravku.user_edit.primary_product_none' => '— not selected —',

    'napopravku.yes' => 'Yes',
    'napopravku.no' => 'No',

    'napopravku.flash.saved' => 'NaPopravku settings saved.',
    'napopravku.flash.ping_ok' => 'Connection tested (mode: {mode}).',
    'napopravku.flash.catalog_ok' => 'Catalog pushed: {doctors} doctors, {services} services.',
    'napopravku.flash.schedule_ok' => 'Slots pushed: {doctors} doctors, {slots} slots.',
    'napopravku.flash.poll_ok' => 'Appointments polled: {fetched} fetched, {created} created.',
    'napopravku.flash.service_saved' => 'Service mapping saved.',
    'napopravku.err.sync' => 'Sync error: {msg}',
    'napopravku.err.action' => 'Unknown action.',
    'napopravku.module.offer' => 'NaPopravku',
    'napopravku.module.pitch' => 'Doctor schedules and patient bookings from the platform',
];
