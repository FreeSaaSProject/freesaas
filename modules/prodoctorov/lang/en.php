<?php
declare(strict_types=1);

return [
    'prodoctorov.module.name' => 'ProDoctorov',
    'prodoctorov.module.description' => 'ProDoctorov / MedFlex integration: doctor binding, widgets, and online booking',
    'prodoctorov.module.summary' => 'Enable for clinics integrated with ProDoctorov via MedFlex: schedule and service export, inbound online bookings into booking/calendar, staff profile binding, and storefront widgets/ratings.',

    'prodoctorov.perm.view' => 'View ProDoctorov integration',
    'prodoctorov.perm.edit' => 'Manage ProDoctorov integration',

    'prodoctorov.menu.group' => 'Integrations',
    'prodoctorov.menu.status' => 'ProDoctorov',
    'prodoctorov.menu.settings' => 'ProDoctorov Settings',

    'prodoctorov.cron.push_schedule' => 'ProDoctorov: push schedule to MedFlex',
    'prodoctorov.cron.sync_meta' => 'ProDoctorov: sync doctor ratings',

    'prodoctorov.title.status' => 'ProDoctorov Integration',
    'prodoctorov.title.settings' => 'ProDoctorov / MedFlex Settings',

    'prodoctorov.mode.stub' => 'Stub mode (local dry-run)',
    'prodoctorov.mode.live' => 'Live mode (MedFlex API)',

    'prodoctorov.status.mode' => 'Transport mode',
    'prodoctorov.status.doctors_bound' => 'Doctors with booking enabled',
    'prodoctorov.status.services_bound' => 'Services with booking enabled',
    'prodoctorov.status.appointments' => 'ProDoctorov bookings',
    'prodoctorov.status.readiness' => 'Online booking readiness',
    'prodoctorov.status.ready_ok' => 'Requirements met (>= 3 doctors and >= 30% of staff)',
    'prodoctorov.status.ready_warn' => 'Enable booking for at least 3 doctors and >= 30% of active staff (currently: {enabled} of {total}, {pct}%)',

    'prodoctorov.btn.ping' => 'Test connection',
    'prodoctorov.btn.push_schedule' => 'Push schedule',
    'prodoctorov.btn.push_services' => 'Push services',
    'prodoctorov.btn.sync_meta' => 'Sync ratings',
    'prodoctorov.btn.settings' => 'Settings',
    'prodoctorov.btn.save' => 'Save',

    'prodoctorov.section.doctors' => 'Bound specialists',
    'prodoctorov.section.services' => 'Bound services',
    'prodoctorov.section.log' => 'Sync log',
    'prodoctorov.section.widget' => 'Clinic profile & widget',
    'prodoctorov.section.api' => 'MedFlex API connection',
    'prodoctorov.section.export' => 'Schedule export options',

    'prodoctorov.col.doctor' => 'Specialist',
    'prodoctorov.col.external_id' => 'External ID',
    'prodoctorov.col.specialty' => 'Specialty',
    'prodoctorov.col.booking' => 'Online booking',
    'prodoctorov.col.rating' => 'Rating',
    'prodoctorov.col.profile' => 'Profile',
    'prodoctorov.col.service' => 'Service',
    'prodoctorov.col.action' => 'Action',
    'prodoctorov.col.status' => 'Status',
    'prodoctorov.col.details' => 'Details',
    'prodoctorov.col.time' => 'Time',

    'prodoctorov.yes' => 'Yes',
    'prodoctorov.no' => 'No',
    'prodoctorov.empty.doctors' => 'No specialists bound yet. Edit a staff member in Team to link their ProDoctorov profile.',
    'prodoctorov.empty.services' => 'No services mapped yet.',
    'prodoctorov.empty.log' => 'No sync log entries yet.',

    'prodoctorov.field.mode' => 'Transport mode',
    'prodoctorov.field.api_base_url' => 'MedFlex API base URL',
    'prodoctorov.field.mis_token' => 'MIS token (MedFlex)',
    'prodoctorov.field.clinic_token' => 'Clinic open token (optional)',
    'prodoctorov.field.webhook_secret' => 'Inbound webhook secret',
    'prodoctorov.field.clinic_external_id' => 'Clinic external ID',
    'prodoctorov.field.clinic_profile_url' => 'Clinic ProDoctorov URL',
    'prodoctorov.field.clinic_widget_html' => 'Official ProDoctorov widget HTML',
    'prodoctorov.field.horizon_days' => 'Schedule export horizon (days)',
    'prodoctorov.field.slot_step_min' => 'Slot step (minutes)',
    'prodoctorov.field.cron_enabled' => 'Enable scheduled Cron export',
    'prodoctorov.field.token_hint' => 'Leave blank to keep existing value.',

    'prodoctorov.user_edit.title' => 'ProDoctorov / MedFlex',
    'prodoctorov.user_edit.external_id' => 'Doctor ID in MedFlex',
    'prodoctorov.user_edit.profile_url' => 'ProDoctorov profile URL',
    'prodoctorov.user_edit.booking_enabled' => 'Enable ProDoctorov online booking',
    'prodoctorov.user_edit.specialty' => 'Specialty on ProDoctorov',
    'prodoctorov.user_edit.primary_product' => 'Primary consultation service',
    'prodoctorov.user_edit.primary_product_none' => '— none —',
    'prodoctorov.user_edit.age_min' => 'Min patient age',
    'prodoctorov.user_edit.age_max' => 'Max patient age (exclusive)',

    'prodoctorov.widget.reviews_link' => 'Reviews on ProDoctorov',
    'prodoctorov.widget.rating_label' => 'ProDoctorov rating',

    'prodoctorov.flash.saved' => 'ProDoctorov settings saved.',
    'prodoctorov.flash.ping_ok' => 'MedFlex connection OK ({mode}).',
    'prodoctorov.flash.schedule_ok' => 'Schedule pushed: {doctors} doctors, {slots} slots.',
    'prodoctorov.flash.services_ok' => 'Services pushed: {services} items.',
    'prodoctorov.flash.meta_ok' => 'Ratings updated: {updated} doctors.',
    'prodoctorov.flash.service_saved' => 'Service mapping saved.',
    'prodoctorov.err.action' => 'Unknown action.',
    'prodoctorov.err.sync' => 'Sync error: {msg}',
];
