<?php

declare(strict_types=1);

/*
 * The permission catalogue (plan-WP-07 decision 32, R21): one row per action of spec/03 section 3, plus the extra
 * keys the build needs that are not a spec row. PermissionCatalogueSeeder reads only this file; PermissionCatalogueTest
 * checks it against `tests/Schema/spec03-permissions.json` (written by `python scripts/spec-permissions.py` from the
 * spec text: every spec row here exactly once, with the same letters).
 *
 * Each row:
 *   key                  dotted `module.object.verb` (the code module that owns the action; `foundation.users.lock`
 *                        keeps its step-1 name although spec/03 lists the action under M02)
 *   module               M01 to M16 (permissions.module), the spec/03 table the row comes from
 *   touches_health_data  permissions.touches_health_data: a content editor never holds such a permission (spec/02,
 *                        RL-10; the seeder and the test refuse it)
 *   spec_action          the Action cell of spec/03 exactly as written (permissions.description); null on an extra row
 *   letters              the 15 cells in the role order below, separated by one space, as written in spec/03 (a
 *                        trailing * points at the table's note). A, O, S and R grant the permission; N and - do not.
 *                        The record rule behind O, S and R is the module Policy's job, not the permission's.
 *   scope                for a row with O, S, R or *: the record rule the Policy must apply, in plain words
 *   reason               extra rows only: the decision that adds the key
 *
 * Role order of `letters`: PAT FAD DEP CG DOC DUT SUP HW PU OPS FIN CE ML ADM APR
 */

return [

    // M01 Foundation and security
    [
        'key' => 'foundation.menus.read_own', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'See own menus and permissions',
        'letters' => 'A A - A A A A A A A A A A A A',
        'scope' => null,
    ],
    [
        'key' => 'foundation.access_log.read_own', 'module' => 'M01', 'touches_health_data' => true,
        'spec_action' => 'See who opened my record (my access log)',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: the user\'s own record and the dependants of the user\'s family',
    ],
    [
        'key' => 'foundation.audit.read', 'module' => 'M01', 'touches_health_data' => true,
        'spec_action' => 'Read the audit log',
        'letters' => 'N N - N N N N N N N N N R A N',
        'scope' => 'ML R: a written reason, clinical entries',
    ],
    [
        'key' => 'foundation.roles.manage', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'Manage roles, permission sets, role assignment',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'foundation.emergency_access.open', 'module' => 'M01', 'touches_health_data' => true,
        'spec_action' => 'Open a record by emergency access (break-glass)',
        'letters' => 'N N - N N R* R* N N N N N N N N',
        'scope' => 'R*: duty doctor or duty supervisor of an active shift, a patient in an open consult, queue entry or danger alert of that shift, reason required, 30 minutes',
    ],
    [
        'key' => 'foundation.emergency_access.review', 'module' => 'M01', 'touches_health_data' => true,
        'spec_action' => 'Review emergency access entries',
        'letters' => 'N N - N N N N N N N N N A* A* N',
        'scope' => 'A*: never the person who opened the entry',
    ],
    [
        'key' => 'foundation.fraud.work', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'Work the fraud queue',
        'letters' => 'N N - N N N N N N A S N N A N',
        'scope' => 'FIN S: refund and coupon signals only',
    ],
    [
        'key' => 'foundation.backups.read_status', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'See deletion log, backup and restore status',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'foundation.service_status.read', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'See service status (uptime, queues)',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'foundation.sample_data.seed', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'Seed or reset sample data (server shell only: `sample:seed`, `sample:reset`)',
        'letters' => 'N N - N N N N N N N N N N A* N',
        'scope' => 'ADM A*: the artisan commands on the server shell only (local or testing, sample mode on); no HTTP route, job or button',
    ],
    [
        'key' => 'foundation.sample_data.read_status', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => 'See the read-only "Sample data" status page',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'foundation.consult_export.fhir', 'module' => 'M01', 'touches_health_data' => true,
        'spec_action' => 'Export one consult as FHIR-shaped bundle',
        'letters' => 'O O - S S S N N N N N N R N N',
        'scope' => 'O: own and own dependants\' consults; S: consults the doctor served or the caregiving scope allows; ML R: written reason',
    ],

    // M02 Accounts, family and consent
    [
        'key' => 'accounts.sign_up.self', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Self sign-up',
        'letters' => 'A A - A A* N N N N N N N N N N',
        'scope' => 'DOC A*: applicant registration; the account stays applicant until approved',
    ],
    [
        'key' => 'accounts.profile.edit_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Edit own profile',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own profile',
    ],
    [
        'key' => 'accounts.dependants.manage', 'module' => 'M02', 'touches_health_data' => true,
        'spec_action' => 'Create or edit a dependant profile',
        'letters' => 'O O - S N N N N N R N N N N N',
        'scope' => 'O: dependants of the own family; CG S: the caregiving scope; OPS R: written reason',
    ],
    [
        'key' => 'accounts.family_adults.manage', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Invite or remove a family adult',
        'letters' => 'O* O* - N N N N N N R N N N N N',
        'scope' => 'O*: the family holder invites and removes; a family adult may only leave; OPS R: written reason',
    ],
    [
        'key' => 'accounts.caregivers.link', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Link a caregiver and set the sharing scope',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: the user\'s own family',
    ],
    [
        'key' => 'accounts.acting_for.use', 'module' => 'M02', 'touches_health_data' => true,
        'spec_action' => 'Act for a patient ("acting for" bar)',
        'letters' => '- O - S N N N S* N N N N N N N',
        'scope' => 'FAD O: own family\'s dependants; CG S: the scope the patient chose; HW S*: only inside an active assist session',
    ],
    [
        'key' => 'accounts.assist.lookup_phone', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Check one exact phone number (yes/no + initials) and open an assist session by the patient\'s code',
        'letters' => 'N N - N N N N S* N N N N N N N',
        'scope' => 'HW S*: only inside an active assist session; no patient search, no list',
    ],
    [
        'key' => 'accounts.assist.register_patient', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Register a new patient for assisted care (patient\'s own code and ticks)',
        'letters' => 'N N - N N N N S* N N N N N N N',
        'scope' => 'HW S*: with the patient\'s own code and ticks',
    ],
    [
        'key' => 'accounts.doctor_consent.give_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Give the doctor onboarding consent (own voice, face, AI)',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own voice, face and AI consent',
    ],
    [
        'key' => 'accounts.ai_listening.withdraw', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Withdraw AI listening alone for own or dependant\'s consults (keep the service)',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own or own dependant\'s consults',
    ],
    [
        'key' => 'accounts.consent.manage_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Give or withdraw own consent',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own consent',
    ],
    [
        'key' => 'accounts.consent.give_for_dependant', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Give consent for a dependant (guardian)',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: dependants of the own family (guardian)',
    ],
    [
        'key' => 'accounts.consent_history.read', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Read a user\'s consent history',
        'letters' => 'O O - O O O O O O R N N N A N',
        'scope' => 'O: the user\'s own history; OPS R: written reason',
    ],
    [
        'key' => 'accounts.consent_texts.publish', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Publish a new consent text version',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'accounts.data_rights.request_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Make a data rights request (export, correct, delete)',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own data',
    ],
    [
        'key' => 'accounts.data_rights.process', 'module' => 'M02', 'touches_health_data' => true,
        'spec_action' => 'Process data rights requests',
        'letters' => 'N N - N S* N N N N A N N S* A N',
        'scope' => 'DOC and ML S*: correction requests about their own clinical notes, by amendment',
    ],
    [
        'key' => 'accounts.devices.manage_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'See own devices, sign a device out',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own devices',
    ],
    [
        'key' => 'foundation.users.lock', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Sign out another user\'s devices (lock account)',
        'letters' => 'N N - N N N N N N R N N N R N',
        'scope' => 'R: written reason; OPS only patient-side and partner accounts (plan-WP-07 R16)',
    ],
    [
        'key' => 'accounts.two_step.disable_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Turn own two-step login off',
        'letters' => 'O* O* - N* O* O* N N N N N N N N N',
        'scope' => 'O*: only when every role the user holds is in two_step.roles_may_disable (CR-05); CG N*',
    ],
    [
        'key' => 'accounts.phone.change_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Move own account to a new phone number',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own account',
    ],
    [
        'key' => 'accounts.phone_move.approve', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Approve a support-checked number move (old SIM lost)',
        'letters' => 'N N - N N N N N N R* N N N R N',
        'scope' => 'R*: a second person (OPS or ADM) confirms; written reason',
    ],
    [
        'key' => 'accounts.family_accounts.switch', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => 'Switch between family accounts on one phone',
        'letters' => 'O O - O N N N N N N N N N N N',
        'scope' => 'O: the family accounts on the user\'s own phone',
    ],

    // M03 Doctors and schedules
    [
        'key' => 'doctors.profiles.read_public', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'View a doctor\'s public profile and free slots',
        'letters' => 'A A - A A A A A A A A A A A A',
        'scope' => null,
    ],
    [
        'key' => 'doctors.application.submit_own', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Apply as a doctor, upload documents',
        'letters' => 'N N - N O N N N N N N N N N N',
        'scope' => 'O: the doctor\'s own application',
    ],
    [
        'key' => 'doctors.applications.decide', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Approve or reject a doctor (checklist + reason)',
        // OPS: an admin gives it to a chosen operations user on a copy of the role (plan-WP-11 decision 54, CR-11-11).
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'doctors.doctors.suspend', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Suspend or hide a doctor',
        'letters' => 'N N - N N N N N N R N N A A N',
        'scope' => 'OPS R: written reason',
    ],
    [
        'key' => 'doctors.credentials.upload_own', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Upload a credential renewal',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own credentials',
    ],
    [
        'key' => 'doctors.credentials.approve', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Approve a credential renewal',
        // OPS: an admin gives it to a chosen operations user on a copy of the role (plan-WP-11 decision 54, CR-11-11).
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'doctors.schedule.edit_own', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Edit own schedule, slot length, breaks, leave',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own schedule',
    ],
    [
        'key' => 'doctors.schedules.edit_any', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Edit another doctor\'s schedule',
        'letters' => 'N N - N N N N N N R N N N R N',
        'scope' => 'R: written reason',
    ],
    [
        'key' => 'doctors.roster.manage', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Manage the duty roster',
        'letters' => 'N N - N N N S N N A N N A A N',
        'scope' => 'SUP S: reassign within the own shift',
    ],
    [
        'key' => 'doctors.duty_status.set_own', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Set own duty status (on duty, short break, off)',
        'letters' => 'N N - N N O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own status, on the own shift',
    ],
    [
        'key' => 'doctors.shift_swaps.request_own', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Ask to swap an own duty shift, or take a request back',
        'letters' => 'N N - N N O O N N N N N N N N',
        'scope' => 'O: a shift the doctor is on',
    ],
    [
        'key' => 'doctors.specialities.manage', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'Manage departments and specialities',
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'doctors.bank_details.read', 'module' => 'M03', 'touches_health_data' => false,
        'spec_action' => 'See a doctor\'s bank and payout details',
        'letters' => 'N N - N O O O N N N A N N R N',
        'scope' => 'O: the doctor\'s own details; ADM R: written reason',
    ],

    // M04 Find and book
    [
        'key' => 'booking.doctors.search', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Search and filter doctors',
        'letters' => 'A A - A A A A A A A A A A A A',
        'scope' => null,
    ],
    [
        'key' => 'booking.danger_check.answer', 'module' => 'M04', 'touches_health_data' => true,
        'spec_action' => 'Answer the danger-sign check',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'booking.consults.book', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Book a scheduled consult',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'booking.queue.join', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Join the instant GP queue',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'booking.bookings.change', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Reschedule or cancel a booking (patient side)',
        'letters' => 'O O - S N N N S N R N N N N N',
        'scope' => 'O: own bookings; CG and HW S: the caregiving scope or the assist session; OPS R: written reason',
    ],
    [
        'key' => 'booking.intake.fill', 'module' => 'M04', 'touches_health_data' => true,
        'spec_action' => 'Fill the intake form, record a voice note',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'booking.intake.read', 'module' => 'M04', 'touches_health_data' => true,
        'spec_action' => 'Read the intake form and voice note',
        'letters' => 'O O - S S S R S N N N N R N N',
        'scope' => 'O: own; S: the consult the actor serves or the scope shared; SUP and ML R: written reason',
    ],
    [
        'key' => 'booking.referrals.create', 'module' => 'M04', 'touches_health_data' => true,
        'spec_action' => 'Refer or ask for a second opinion',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'booking.referrals.consent', 'module' => 'M04', 'touches_health_data' => true,
        'spec_action' => 'Consent to a referral',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own and own dependants',
    ],
    [
        'key' => 'booking.clinic_visits.book', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Book an in-person visit at a partner clinic',
        'letters' => 'O O - S N N N S S* N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session; PU S*: bookings at the own clinic only',
    ],
    [
        'key' => 'booking.no_shows.override', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Override a no-show result',
        'letters' => 'N N - N N N N N N R R N N N N',
        'scope' => 'R: written reason',
    ],
    [
        'key' => 'booking.doctor_emergency.act', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => 'Doctor emergency cancel, pass, reschedule',
        'letters' => 'N N - N R R R N N R N N N N N',
        'scope' => 'R: written reason',
    ],

    // M05 Calls
    [
        'key' => 'calls.consult_consent.give', 'module' => 'M05', 'touches_health_data' => false,
        'spec_action' => 'Give the per-consult consent',
        'letters' => 'O O - S* N N N S* N N N N N N N',
        'scope' => 'O: own and own dependants; CG S*: caregiver scope consult_on_behalf; HW S*: consent_proof code read back',
    ],
    [
        'key' => 'calls.spoken_consent.record', 'module' => 'M05', 'touches_health_data' => false,
        'spec_action' => 'Record the patient\'s spoken consent at call start',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'calls.call.end', 'module' => 'M05', 'touches_health_data' => false,
        'spec_action' => 'End the call (always allowed)',
        'letters' => 'O O - S S S N S N N N N N N N',
        'scope' => 'O: own calls; S: the call the actor is in',
    ],
    [
        'key' => 'calls.join_token.get', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Get a call join token',
        'letters' => 'O O - S S S N* S N N N N N N N',
        'scope' => 'O: own calls; S: the consult the actor serves or the scope allows; SUP N*: no silent joining',
    ],
    [
        'key' => 'calls.call.invite', 'module' => 'M05', 'touches_health_data' => false,
        'spec_action' => 'Invite another registered user into the call',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own calls',
    ],
    [
        'key' => 'calls.chat.use', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Chat and share files in the call',
        'letters' => 'O O - S S S N S N N N N N N N',
        'scope' => 'O: own calls; S: the call the actor is in',
    ],
    [
        'key' => 'calls.checklist.fill', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Fill the in-call checklist, record the drop outcome',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'calls.recordings.watch', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Watch a call recording (stream only)',
        'letters' => 'O* O* - N* S S R* N N R* N N R R N',
        'scope' => 'O*: within recordings.patient_replay_days; S: own consults; R*: purpose and reason, audio only for SUP and OPS',
    ],
    [
        'key' => 'calls.recordings.download', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Download a recording file',
        'letters' => 'N N - N N N N N N N N N N N N',
        'scope' => null,
    ],
    [
        'key' => 'calls.recording_requests.create', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Ask for a recording older than the replay window',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own and own dependants\' consults',
    ],
    [
        'key' => 'calls.recording_requests.approve', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Approve a recording request',
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'calls.recording_requests.deliver', 'module' => 'M05', 'touches_health_data' => true,
        'spec_action' => 'Deliver an approved recording request',
        'letters' => 'N N - N N N N N N A N N N N N',
        'scope' => null,
    ],
    [
        'key' => 'calls.quality.read', 'module' => 'M05', 'touches_health_data' => false,
        'spec_action' => 'See call quality numbers',
        'letters' => 'N N - N S S S N N A N N N A N',
        'scope' => 'S: own consults or the own shift',
    ],
    [
        'key' => 'calls.recording_mode.change', 'module' => 'M05', 'touches_health_data' => false,
        'spec_action' => 'Change the recording mode for a speciality, a consult type or both (CR-10)',
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
    ],

    // M06 Prescription
    [
        'key' => 'prescriptions.drafts.edit', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => 'Draft or edit a prescription (unsigned)',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'prescriptions.prescriptions.sign', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => 'Sign a prescription',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'prescriptions.prescriptions.amend', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => 'Amend a signed prescription (new version + reason)',
        'letters' => 'N N - N S* S* N N N N N N N N N',
        'scope' => 'S*: only the signing doctor',
    ],
    [
        'key' => 'prescriptions.prescriptions.cancel', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => 'Cancel a signed prescription (reason)',
        'letters' => 'N N - N S* S* N N N N N N R N N',
        'scope' => 'S*: only the signing doctor; ML R: written reason',
    ],
    [
        'key' => 'prescriptions.prescriptions.read', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => 'View a prescription',
        'letters' => 'O O - S S S R S S* N N N R N N',
        'scope' => 'O: own and own dependants; S: the consult served, the scope shared or the assist session; PU S*: only after the patient sent it to that pharmacy; SUP and ML R: written reason',
    ],
    [
        'key' => 'prescriptions.qr.verify', 'module' => 'M06', 'touches_health_data' => false,
        'spec_action' => 'Verify a prescription by QR (public page)',
        'letters' => 'A A - A A A A A A A A A A A A',
        'scope' => null,
    ],
    [
        'key' => 'prescriptions.prescriptions.send_to_pharmacy', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => 'Send a prescription to a pharmacy (consent tap)',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'prescriptions.medicines.search', 'module' => 'M06', 'touches_health_data' => false,
        'spec_action' => 'Search the medicine database',
        'letters' => 'N N - N A A A N N N N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'prescriptions.medicine_rules.edit', 'module' => 'M06', 'touches_health_data' => false,
        'spec_action' => 'Edit medicine rule data, import the medicine list',
        'letters' => 'N N - N N N N N N N N N A N* N',
        'scope' => 'ADM N*: only while holding the medical lead role',
    ],
    [
        'key' => 'prescriptions.templates.manage_own', 'module' => 'M06', 'touches_health_data' => false,
        'spec_action' => 'Keep own templates and favourites',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own templates',
    ],

    [
        'key' => 'prescriptions.consults.close_for_doctor', 'module' => 'M06', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Close a consult for a doctor who cannot sign (reason)',
        'letters' => 'N N - N N N R N N N N N R N N',
        'scope' => 'SUP and ML R: written reason, only a consult that has ended and that the doctor does not close',
        'reason' => 'plan-WP-17 decision 24: a doctor who cannot sign leaves a patient without an answer; nobody signs for another doctor',
    ],

    // M07 Health record vault
    [
        'key' => 'vault.items.upload', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Upload a report or image',
        'letters' => 'O O - S S S N S S* N N N N N N',
        'scope' => 'O: own and own dependants; S: the consult served, the scope or the assist session; PU S*: a lab\'s report for its own order',
    ],
    [
        'key' => 'vault.records.read', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'View a health record (vault, timeline, history)',
        'letters' => 'O O* - S S S R S N N N N R N N',
        'scope' => 'O: own; FAD O*: dependants of the own family; S: the consult served, the share or the scope; SUP and ML R: written reason',
    ],
    [
        'key' => 'vault.shares.create', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Share chosen items with a doctor, time-limited',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own and own dependants\' items',
    ],
    [
        'key' => 'vault.shares.revoke', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Revoke a share',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own shares',
    ],
    [
        'key' => 'vault.items.delete_own', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Delete an own upload (not signed clinical documents)',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: own uploads, never signed clinical documents',
    ],
    [
        'key' => 'vault.wellness.log', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Keep a wellness log',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own and own dependants; CG S: the caregiving scope',
    ],
    [
        'key' => 'vault.report_values.confirm', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Confirm values read from a report',
        'letters' => 'O O - N S S N N N N N N N N N',
        'scope' => 'O: own reports; S: the consult the doctor serves',
    ],
    [
        'key' => 'vault.critical_alerts.acknowledge', 'module' => 'M07', 'touches_health_data' => true,
        'spec_action' => 'Receive and acknowledge a critical value alert',
        'letters' => 'N N - N N S S N N N N N N N N',
        'scope' => 'S: the own shift',
    ],

    // M08 Payments
    [
        'key' => 'payments.checkout.pay', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Pay (sandbox)',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'payments.payments.read_own', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'See own payments, receipts, invoices, wallet',
        'letters' => 'O O - S O O O N N N N N N N N',
        'scope' => 'O: own; CG S: the caregiving scope',
    ],
    [
        'key' => 'payments.refunds.request', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Ask for a refund',
        'letters' => 'O O - S N N N N N R* N N N N N',
        'scope' => 'O: own; CG S: the caregiving scope; OPS R*: opens a refund request for a patient',
    ],
    [
        'key' => 'payments.refunds.issue', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Issue a manual refund',
        'letters' => 'N N - N N N N N N N R* N N R* N',
        'scope' => 'R*: written reason; above money.two_person_threshold_taka a second FIN or ADM user approves',
    ],
    [
        'key' => 'payments.reconciliation.run', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Reconcile gateway reports',
        'letters' => 'N N - N N N N N N N A N N A N',
        'scope' => null,
    ],
    [
        'key' => 'payments.payout_runs.create', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Create a payout run from APPROVED withdrawal requests only',
        'letters' => 'N N - N N N N N N N A N N N N',
        'scope' => null,
    ],
    [
        'key' => 'payments.payout_runs.approve', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Approve a payout run (second person)',
        'letters' => 'N N - N N N N N N N A* N N A N',
        'scope' => 'FIN A*: never the user who created the batch',
    ],
    [
        'key' => 'payments.payout_items.mark_paid', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Mark payout items paid (bank / MFS reference)',
        'letters' => 'N N - N N N N N N N A N N N N',
        'scope' => null,
    ],
    [
        'key' => 'payments.withdrawals.request', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Ask to withdraw earnings',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own earnings',
    ],
    [
        'key' => 'payments.withdrawals.decide', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Decide a withdrawal',
        'letters' => 'N N - N N N N N N N A N N N N',
        'scope' => null,
    ],
    [
        'key' => 'payments.balances.adjust', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Adjust a wallet or token balance by hand',
        'letters' => 'N N - N N N N N N N R* N N N N',
        'scope' => 'R*: written reason; above money.two_person_threshold_taka a second FIN or ADM user approves',
    ],
    [
        'key' => 'payments.fee_difference.decide', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Accept or decline a pass to a dearer doctor; pay the difference or keep it as a due (CR-08)',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own and own dependants; CG S: the caregiving scope',
    ],
    [
        'key' => 'payments.dues.pay_own', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'See and pay own open dues',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own and own dependants; CG S: the caregiving scope',
    ],
    [
        'key' => 'payments.dues.read', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'See the dues list',
        'letters' => 'N N - N N N N N N S A N N A A*',
        'scope' => 'OPS S: the own area; APR A*: without people (RL-12)',
    ],
    [
        'key' => 'payments.dues.waive', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Waive a patient due (reason required)',
        'letters' => 'N N - N N N N N N N R* N N R* N',
        'scope' => 'R*: written reason; above money.two_person_threshold_taka a second FIN or ADM user approves',
    ],
    [
        'key' => 'payments.ledger.read', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'See the ledger and money reports',
        'letters' => 'N N - N N N N N N N A N N A A*',
        'scope' => 'APR A*: without people (RL-12)',
    ],
    [
        'key' => 'payments.settings.change', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => 'Change money settings (fees, model, refund rules)',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
    ],

    // M09 Notifications, trust and support
    [
        'key' => 'support.notifications.read_own', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => 'Read own notification centre',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own notifications',
    ],
    [
        'key' => 'support.templates.edit', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => 'Edit message templates',
        'letters' => 'N N - N N N N N N N N A N A N',
        'scope' => null,
    ],
    [
        'key' => 'support.complaints.file', 'module' => 'M09', 'touches_health_data' => true,
        'spec_action' => 'File a complaint',
        'letters' => 'O O - O O O O O O N N N N N N',
        'scope' => 'O: the user\'s own complaints',
    ],
    [
        'key' => 'support.complaints.handle', 'module' => 'M09', 'touches_health_data' => true,
        'spec_action' => 'Handle a complaint',
        'letters' => 'N N - N N N S N N A N N S* A N',
        'scope' => 'SUP S: the own shift; ML S*: complaints tagged clinical',
    ],
    [
        'key' => 'support.chat.use', 'module' => 'M09', 'touches_health_data' => true,
        'spec_action' => 'Use support chat, ask for a call-back',
        'letters' => 'O O - O O O O O O N N N N N N',
        'scope' => 'O: the user\'s own chats',
    ],
    [
        'key' => 'support.chat.answer', 'module' => 'M09', 'touches_health_data' => true,
        'spec_action' => 'Answer support chats',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'support.ratings.give', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => 'Give a rating or consult feedback',
        'letters' => 'O O - N S S N N N N N N N N N',
        'scope' => 'O: own consults; S: the consult the doctor served',
    ],
    [
        'key' => 'support.reviews.moderate', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => 'Moderate reviews',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'support.helplines.edit', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => 'Edit helplines and hospital lists',
        'letters' => 'N N - N N N N N N A N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'support.call_tasks.work', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => 'Work customer-care call tasks',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],

    // M10 Doctor portal
    [
        'key' => 'doctor_portal.queue.read_own', 'module' => 'M10', 'touches_health_data' => true,
        'spec_action' => 'See own queue',
        'letters' => 'N N - N O S S* N N N N N N N N',
        'scope' => 'O: the doctor\'s own queue; DUT S: the own shift; SUP S*: the whole shift queue, clinical detail only by opening the consult with a reason',
    ],
    [
        'key' => 'doctor_portal.offers.respond', 'module' => 'M10', 'touches_health_data' => false,
        'spec_action' => 'Accept or decline an instant offer made to me',
        'letters' => 'N N - N N S* N N N N N N N N N',
        'scope' => 'DUT S*: only the doctor the server offered the patient to',
    ],
    [
        'key' => 'doctor_portal.queue.assign', 'module' => 'M10', 'touches_health_data' => false,
        'spec_action' => 'Assign a queue entry by hand (manual assign)',
        'letters' => 'N N - N N N R N N N N N N N N',
        'scope' => 'SUP R: written reason',
    ],
    [
        'key' => 'doctor_portal.chat_cases.claim', 'module' => 'M10', 'touches_health_data' => true,
        'spec_action' => 'Claim a duty-queue doctor-reviewed chat case',
        'letters' => 'N N - N N S N N N N N N N N N',
        'scope' => 'DUT S: the own shift\'s duty queue',
    ],
    [
        'key' => 'doctor_portal.patient_history.read', 'module' => 'M10', 'touches_health_data' => true,
        'spec_action' => 'See patient history for the consult',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        // plan-WP-19 decision 9: the notes are written by the doctor of the consult alone.
        'key' => 'doctor_portal.notes.write', 'module' => 'M10', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Write and correct the notes of an own consult',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
        'reason' => 'plan-WP-19 decision 9: notes are written and corrected by the doctor of the consult; reading a history is another right',
    ],
    [
        // plan-WP-19 decision 10.
        'key' => 'doctor_portal.templates.manage_own', 'module' => 'M10', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Keep own templates and favourite medicines',
        'letters' => 'N N - N O O N N N N N N N N N',
        'scope' => 'O: the doctor\'s own templates and favourites',
        'reason' => 'plan-WP-19 decision 10: a template holds medicines, doses and advice, never a patient',
    ],
    [
        'key' => 'doctor_portal.consults.close', 'module' => 'M10', 'touches_health_data' => true,
        'spec_action' => 'Close a consult (after sign or "no prescription")',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'doctor_portal.earnings.read_own', 'module' => 'M10', 'touches_health_data' => false,
        'spec_action' => 'See own earnings and payouts',
        'letters' => 'N N - N O O O N N N A N N N N',
        'scope' => 'O: the doctor\'s own earnings',
    ],
    [
        'key' => 'doctor_portal.performance.read', 'module' => 'M10', 'touches_health_data' => false,
        'spec_action' => 'See doctor performance',
        'letters' => 'N N - N O O O N N N N N A A A',
        'scope' => 'O: the doctor\'s own numbers',
    ],
    [
        'key' => 'doctor_portal.chats.answer', 'module' => 'M10', 'touches_health_data' => true,
        'spec_action' => 'Answer doctor-reviewed chats',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the chats assigned to the doctor',
    ],
    [
        'key' => 'doctor_portal.videos.publish_own', 'module' => 'M10', 'touches_health_data' => false,
        'spec_action' => 'Publish own health videos (upload, edit, withdraw own; CR-11)',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own videos',
    ],

    // M11 Admin and settings
    [
        'key' => 'admin.dashboard.read', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => 'See the admin dashboard',
        'letters' => 'N N - N N N N N N S S N S A A',
        'scope' => 'OPS, FIN and ML S: tiles of their own area; ML de-identified',
    ],
    [
        'key' => 'admin.settings.edit', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => 'Edit business settings',
        'letters' => 'N N - N N N N N N N N N S* A N',
        'scope' => 'ML S*: clinical keys only (settings.edit_clinical, settings.edit_medical_lead)',
    ],
    [
        'key' => 'admin.clinical_rules.manage', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => 'Manage medicine rule data and the danger-sign list',
        'letters' => 'N N - N N N N N N N N N A N* N',
        'scope' => 'ADM N*: only while holding the medical lead role',
    ],
    [
        'key' => 'admin.areas.manage', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => 'Manage coverage areas',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'admin.quality_review.run', 'module' => 'M11', 'touches_health_data' => true,
        'spec_action' => 'Run a quality review of sampled consults',
        'letters' => 'N N - N N N N N N N N N A N N',
        'scope' => null,
    ],
    [
        'key' => 'admin.web_pages.edit', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => 'Edit website pages and blog',
        'letters' => 'N N - N N N N N N N N A N A N',
        'scope' => null,
    ],
    [
        'key' => 'admin.reports.run', 'module' => 'M11', 'touches_health_data' => true,
        'spec_action' => 'Run reports and exports',
        'letters' => 'N N - N N N N N N S S N S A A*',
        'scope' => 'OPS, FIN and ML S: reports of their own area, ML de-identified; APR A*: aggregate reports, no patient-level health data',
    ],
    [
        'key' => 'admin.brand.set', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => 'Set brand (name, Bangla display name, logo, colour tokens; step-up, CR-12)',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'admin.incidents.report', 'module' => 'M11', 'touches_health_data' => true,
        'spec_action' => 'Report a clinical incident',
        'letters' => 'N N - N A A A A A A N N A A N',
        'scope' => null,
    ],
    [
        'key' => 'admin.incidents.investigate', 'module' => 'M11', 'touches_health_data' => true,
        'spec_action' => 'Investigate and close an incident',
        'letters' => 'N N - N N N S N N N N N A A N',
        'scope' => 'SUP S: the own shift',
    ],

    // M12 The two AIs
    [
        'key' => 'ai.consult_aids.read', 'module' => 'M12', 'touches_health_data' => true,
        'spec_action' => 'See AI brief, live transcript, drafts, doctor prompts',
        'letters' => 'N N - N S S N N N N N N R N N',
        'scope' => 'S: the consult the doctor serves; ML R: written reason',
    ],
    [
        'key' => 'ai.drafts.edit', 'module' => 'M12', 'touches_health_data' => true,
        'spec_action' => 'Accept or edit AI drafts',
        'letters' => 'N N - N S S N N N N N N N N N',
        'scope' => 'S: the consult the doctor serves',
    ],
    [
        'key' => 'ai.draft_diffs.read', 'module' => 'M12', 'touches_health_data' => true,
        'spec_action' => 'See what the doctor changed in AI drafts',
        'letters' => 'N N - N O O N N N N N N A N N',
        'scope' => 'O: the doctor\'s own drafts',
    ],
    [
        'key' => 'ai.helper.use', 'module' => 'M12', 'touches_health_data' => true,
        'spec_action' => 'Use the patient helper',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own and own dependants; CG S: the caregiving scope',
    ],
    [
        'key' => 'ai.helper.send_to_doctor', 'module' => 'M12', 'touches_health_data' => true,
        'spec_action' => 'Send a helper chat to the duty doctor',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own and own dependants; CG S: the caregiving scope',
    ],
    [
        'key' => 'ai.switches.change', 'module' => 'M12', 'touches_health_data' => false,
        'spec_action' => 'Change AI switches and vendor',
        'letters' => 'N N - N N N N N N N N N S* A N',
        'scope' => 'ML S*: clinical capability switches and rule text; vendor and cost switches are ADM',
    ],
    [
        'key' => 'ai.usage.read', 'module' => 'M12', 'touches_health_data' => false,
        'spec_action' => 'See AI usage and cost',
        'letters' => 'N N - N N N N N N N S N A A N',
        'scope' => 'FIN S: cost only',
    ],
    [
        'key' => 'ai.evaluation.run', 'module' => 'M12', 'touches_health_data' => true,
        'spec_action' => 'Run the AI evaluation set',
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
    ],

    // M13 Services
    [
        'key' => 'services.orders.place', 'module' => 'M13', 'touches_health_data' => true,
        'spec_action' => 'Order lab collection, medicine, nursing',
        'letters' => 'O O - S N N N S N N N N N N N',
        'scope' => 'O: own and own dependants; CG and HW S: the caregiving scope or the assist session',
    ],
    [
        'key' => 'services.partner_orders.manage', 'module' => 'M13', 'touches_health_data' => true,
        'spec_action' => 'See and update orders of own partner',
        'letters' => 'N N - N N N N N S N N N N N N',
        'scope' => 'PU S: orders of the own partner',
    ],
    [
        'key' => 'services.lab_reports.upload', 'module' => 'M13', 'touches_health_data' => true,
        'spec_action' => 'Upload a lab report for an order',
        'letters' => 'N N - N N N N N S N N N N N N',
        'scope' => 'PU S: orders of the own partner',
    ],
    [
        'key' => 'services.partners.manage', 'module' => 'M13', 'touches_health_data' => false,
        'spec_action' => 'Manage partners and partner users',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'services.orders.track', 'module' => 'M13', 'touches_health_data' => true,
        'spec_action' => 'Track all orders',
        'letters' => 'N N - N N N N N N A S N N A N',
        'scope' => 'FIN S: money fields only',
    ],
    [
        'key' => 'services.packages.buy', 'module' => 'M13', 'touches_health_data' => false,
        'spec_action' => 'Buy a package or plan',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own and own dependants; CG S: the caregiving scope',
    ],
    [
        'key' => 'services.packages.manage', 'module' => 'M13', 'touches_health_data' => false,
        'spec_action' => 'Manage packages and plans',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
    ],
    [
        'key' => 'services.insurance_claims.file', 'module' => 'M13', 'touches_health_data' => true,
        'spec_action' => 'File an insurance claim (sample)',
        'letters' => 'O O - N N N N N S* N N N N N N',
        'scope' => 'O: own and own dependants; PU S*: the partner insurer of that claim',
    ],

    // M14 Bionic perks
    [
        'key' => 'perks.bionic_link.create', 'module' => 'M14', 'touches_health_data' => false,
        'spec_action' => 'Link a Bionic customer account (consent)',
        'letters' => 'O O - N N N N N N N N N N N N',
        'scope' => 'O: the user\'s own account',
    ],
    [
        'key' => 'perks.rewards.use', 'module' => 'M14', 'touches_health_data' => false,
        'spec_action' => 'Use coupon, reward tokens, wallet at checkout',
        'letters' => 'O O - S N N N N N N N N N N N',
        'scope' => 'O: own; CG S: the caregiving scope',
    ],
    [
        'key' => 'perks.token_ledger.read', 'module' => 'M14', 'touches_health_data' => false,
        'spec_action' => 'See own reward token ledger',
        'letters' => 'O O - N N N N N N N A N N A N',
        'scope' => 'O: the user\'s own ledger',
    ],
    [
        'key' => 'perks.loyalty.read', 'module' => 'M14', 'touches_health_data' => false,
        'spec_action' => 'See own loyalty tier and discount',
        'letters' => 'O O - N N N N N N N A N N A N',
        'scope' => 'O: the user\'s own tier',
    ],
    [
        'key' => 'perks.settings.manage', 'module' => 'M14', 'touches_health_data' => false,
        'spec_action' => 'Manage perk tiers, coupons, invite rewards, token value, earn rules, loyalty tiers, customer types (step-up for token value, earn rules and tiers, CR-09)',
        'letters' => 'N N - N N N N N N N S N N A N',
        'scope' => 'FIN S: view only',
    ],
    [
        'key' => 'perks.shop.read_health_data', 'module' => 'M14', 'touches_health_data' => true,
        'spec_action' => 'Shop side reads any health data',
        'letters' => 'N N - N N N N N N N N N N N N',
        'scope' => null,
    ],

    // M15 Website and apps
    [
        'key' => 'web.public.read', 'module' => 'M15', 'touches_health_data' => false,
        'spec_action' => 'Read public website, blog, legal pages',
        'letters' => 'A A - A A A A A A A A A A A A',
        'scope' => null,
    ],
    [
        'key' => 'web.pages.edit', 'module' => 'M15', 'touches_health_data' => false,
        'spec_action' => 'Edit pages, blog, legal drafts',
        'letters' => 'N N - N N N N N N N N A N A N',
        'scope' => null,
    ],
    [
        'key' => 'web.sign_in.patient', 'module' => 'M15', 'touches_health_data' => false,
        'spec_action' => 'Sign in to the patient app or patient web',
        'letters' => 'A A - A N N N N N N N N N N N',
        'scope' => null,
    ],
    [
        'key' => 'web.sign_in.doctor_app', 'module' => 'M15', 'touches_health_data' => false,
        'spec_action' => 'Sign in to the doctor app',
        'letters' => 'N N - N A A A N N N N N N N N',
        'scope' => null,
    ],
    [
        'key' => 'web.sign_in.console', 'module' => 'M15', 'touches_health_data' => false,
        'spec_action' => 'Sign in to the doctor console',
        'letters' => 'N N - N A A A N N N N N A N N',
        'scope' => null,
    ],
    [
        'key' => 'web.sign_in.admin', 'module' => 'M15', 'touches_health_data' => false,
        'spec_action' => 'Sign in to the admin panel',
        'letters' => 'N N - N N N N S* S* A A A A A A',
        'scope' => 'HW S*: the Health worker menu only; PU S*: the Partner menu only',
    ],

    // M16 Health videos (CR-11)
    [
        'key' => 'education.videos.watch', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Watch health videos (patient app, patient web)',
        'letters' => 'A A - A N N N N N N N N N N N',
        'scope' => null,
    ],
    [
        'key' => 'education.videos.report', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Report a video',
        'letters' => 'O O - O N N N N N N N N N N N',
        'scope' => 'O: reports the user files',
    ],
    [
        'key' => 'education.videos.manage_own', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Upload, edit and withdraw own videos',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the doctor\'s own videos',
    ],
    [
        'key' => 'education.company_videos.upload', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Upload company videos (publish at once)',
        'letters' => 'N N - N N N N N N N N A A A N',
        'scope' => null,
    ],
    [
        'key' => 'education.doctor_videos.decide', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Approve or reject doctor videos',
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => 'never the doctor\'s own videos',
    ],
    [
        'key' => 'education.videos.moderate', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Unpublish any video, handle reports',
        'letters' => 'N N - N N N N N N N N S* A A N',
        'scope' => 'CE S*: company videos only',
    ],
    [
        'key' => 'education.topics.manage', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'Manage topics and video settings',
        'letters' => 'N N - N N N N N N N N A* A* A N',
        'scope' => 'CE A*: topics only; ML A*: videos.disclaimer_text only',
    ],
    [
        'key' => 'education.reports.read', 'module' => 'M16', 'touches_health_data' => false,
        'spec_action' => 'See video reports and play numbers',
        'letters' => 'N N - N O O O N N N N A A A A',
        'scope' => 'O: the doctor\'s own videos',
    ],

    // Extra keys (not spec/03 rows). The four settings edit keys: plan-WP-05 decision 17 maps each setting's Who cell
    // to one of them (setting_definitions.edit_permission); granted as spec/03 M11 says (Edit business settings: ADM
    // all, ML the clinical keys; Edit website pages: CE with ADM). Admin holds the medical lead role today (CR-02).
    [
        'key' => 'settings.edit', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Edit a setting whose Who cell in spec/08 is ADM only',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
        'reason' => 'plan-WP-05 decision 17, plan-WP-07 decision 32',
    ],
    [
        'key' => 'settings.edit_clinical', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Edit a clinical setting that the medical lead and the admin may both edit',
        'letters' => 'N N - N N N N N N N N N A A N',
        'scope' => null,
        'reason' => 'plan-WP-05 decision 17, plan-WP-07 decision 32 (spec/03 M11 note: ML S* = clinical keys only)',
    ],
    [
        'key' => 'settings.edit_medical_lead', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Edit a setting that only the medical lead may edit',
        'letters' => 'N N - N N N N N N N N N A N N',
        'scope' => null,
        'reason' => 'plan-WP-05 decision 17, plan-WP-07 decision 32 (ADM edits these only while holding ML, CR-02)',
    ],
    [
        'key' => 'settings.edit_content', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Edit a content setting that the content editor and the admin may both edit',
        'letters' => 'N N - N N N N N N N N A N A N',
        'scope' => null,
        'reason' => 'plan-WP-05 decision 17, plan-WP-07 decision 32 (spec/03 M11 Edit website pages: CE A, ADM A)',
    ],
    // plan-WP-09 decision 34: three read keys the admin screens need, none touching health data. Their ADM cell grants,
    // so all three are in ADM's fixed set (decision 29).
    [
        'key' => 'admin.settings.read_money', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Read the money settings (values and their schedule), without editing them',
        'letters' => 'N N - N N N N N N N A N N A N',
        'scope' => null,
        'reason' => 'plan-WP-09 decision 34 (spec/05 settings endpoints: "FIN (read money keys)")',
    ],
    [
        'key' => 'admin.settings.read_history', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Read the change history of settings',
        'letters' => 'N N - N N N N N N N N N N A A',
        'scope' => null,
        'reason' => 'plan-WP-09 decision 34 (spec/08 section 1: history visible only to ADM and the approver)',
    ],
    [
        'key' => 'admin.clinical_rules.read', 'module' => 'M11', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Read the clinical rule data (medicine rules, danger signs, critical values, helplines, hospitals)',
        'letters' => 'N N - N N N N N N A N A A A N',
        'scope' => null,
        'reason' => 'plan-WP-09 decision 34 (spec/08 section 3.2: who reads the rule data)',
    ],
    [
        'key' => 'foundation.users.unlock', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Unlock an account another user locked (the lock reversed)',
        'letters' => 'N N - N N N N N N N N N N R N',
        'scope' => 'R: written reason',
        'reason' => 'plan-WP-07 decision 30: unlock is the lock Action reversed, ADM only',
    ],
    [
        'key' => 'foundation.second_step.reset', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => null, 'description' => "Reset another user's lost second step (staff and doctors)",
        'letters' => 'N N - N N N N N N N N N N R N',
        'scope' => 'R: written reason; never on oneself; a second ADM approves when the target holds ADM',
        'reason' => 'plan-WP-07 decision 16 and R1 (ResetSecondStep)',
    ],
    [
        'key' => 'accounts.security.manage_own', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Manage own sign-in security: PIN, authenticator, recovery codes, step-up',
        'letters' => 'O O - O O O O O O O O O O O O',
        'scope' => 'O: the user\'s own account',
        'reason' => 'plan-WP-07 decisions 13 to 15, 25 and the security pages (WB-27, DC-30, staff security page)',
    ],
    [
        'key' => 'accounts.patient_lookup', 'module' => 'M02', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Look up a patient account by its exact phone number (AD-09), with a written reason',
        'letters' => 'N N - N N N N N N R N N N R N',
        'scope' => 'R: exact phone only, a written reason before the result shows; patient accounts only, no clinical data',
        'reason' => 'plan-WP-08 decisions 36 and 40 (review R15): its own key, not foundation.users.lock',
    ],
    [
        'key' => 'foundation.legal_holds.manage', 'module' => 'M01', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Place or release a legal hold on a person or a consult',
        'letters' => 'N N - N N N N N N N N N N R N',
        'scope' => 'R: written reason and a fresh step-up; every release is told to every active admin',
        'reason' => 'plan-WP-08 decisions 34 and 40 (spec/03 9.1, spec/05 /admin/legal-holds)',
    ],
    [
        'key' => 'accounts.deletion.accept', 'module' => 'M02', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Accept a deletion request (the person is switched off until the date), or undo the accept',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
        'reason' => 'CR-28 and plan-WP-08 decision 40: operations prepare a deletion, an admin accepts it, with a fresh step-up',
    ],
    [
        'key' => 'accounts.consent_log.read', 'module' => 'M02', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Read the consent history of another person (AD-57, the consent log)',
        'letters' => 'N N - N N N N N N R N N N A N',
        'scope' => 'R: a written reason before a person or a row shows',
        'reason' => 'plan-WP-08 decision 28: accounts.consent_history.read is also held for the own history, and its holders saw a menu item that refused them',
    ],
    [
        'key' => 'booking.bookings.read_office', 'module' => 'M04', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Read the office list of bookings: name, phone, times, state and price (AD-15)',
        'letters' => 'N N - N N N N N N A A N N N N',
        'scope' => null,
        'reason' => 'plan-WP-12 decision 46: no row of spec/03 opens the office list; it shows no form, no voice note and no ticked sign',
    ],
    // plan-WP-15: the message texts and the message log.
    [
        'key' => 'support.templates.publish', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Publish a message text, or go back to an older one',
        'letters' => 'N N - N N N N N N N N N N A N',
        'scope' => null,
        'reason' => 'plan-WP-15 decision 19 (settings table of spec/08): a content editor writes, an admin publishes, with a fresh step-up',
    ],
    [
        'key' => 'support.message_log.read', 'module' => 'M09', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Read the message log: time, channel, text key, masked number, state and reason',
        'letters' => 'N N - N N N N N N A N N N A N',
        'scope' => null,
        'reason' => 'plan-WP-15 decision 18: its own key; it never shows the text of a message',
    ],
    [
        'key' => 'support.complaints.answer_own', 'module' => 'M09', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Answer a question of ours about the own work',
        'letters' => 'N N - N O O N N N N N N N N N',
        'scope' => 'O: the questions put to this doctor; the complaint behind one is never shown',
        'reason' => 'plan-WP-15 decisions 29 and 42: the doctor is asked before anything is decided about their work',
    ],
    [
        'key' => 'payments.payout_account.change_own', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Change the own account that earnings are paid to',
        'letters' => 'N N - N O O O N N N N N N N N',
        'scope' => 'O: the own account, with the PIN and the second step; the next payout waits payouts.bank_change_cooloff_hours',
        'reason' => 'plan-WP-13 decision 46: doctors.bank_details.read only shows it, and nobody else may change it',
    ],
    [
        'key' => 'payments.held_payments.decide', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Release or refuse a payment that the bank or we hold back',
        'letters' => 'N N - N N N N N N N R N N R N',
        'scope' => 'R: a written reason and a fresh PIN, never a payment of the own family; a large one needs a second person',
        'reason' => 'plan-WP-13 decision 46: to let a held payment count is not the same right as to give money back',
    ],
    [
        'key' => 'payments.payout_holds.lift', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Stop the payouts of a doctor, or let them go on',
        'letters' => 'N N - N N N N N N N R N N R N',
        'scope' => 'R: a written reason and a fresh PIN, never the own payouts',
        'reason' => 'plan-WP-13 decision 46: no row of spec/03 stops the payouts of one doctor',
    ],
    [
        'key' => 'payments.payout_items.agree_not_paid', 'module' => 'M08', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Agree that a payout did not arrive or came back',
        'letters' => 'N N - N N N N N N N R N N R N',
        'scope' => 'R: as the second person only, with a fresh PIN, never the own payout and never what one asked for oneself',
        'reason' => 'plan-WP-13 decision 44: an admin may be the second person of finance, but marks nothing as paid',
    ],
    [
        'key' => 'foundation.retention.release', 'module' => 'M01', 'touches_health_data' => false,
        'spec_action' => null, 'description' => 'Let a nightly deletion go on that the brake stopped',
        'letters' => 'N N - N N N N N N N N N N R N',
        'scope' => 'R: a written reason and a fresh PIN; exactly the rows that run had counted',
        'reason' => 'plan-WP-25, departure of 31 Dec: foundation.backups.read_status only looks, and what is deleted never comes back',
    ],
    [
        'key' => 'admin.reports.export', 'module' => 'M11', 'touches_health_data' => true,
        'spec_action' => null, 'description' => 'Take a report away as a file',
        'letters' => 'N N - N N N N N N S S N S A A*',
        'scope' => 'as admin.reports.run, which it needs too: the file holds what the page shows this person, never more',
        'reason' => 'plan-WP-24 decision 11: a file leaves the house, so it can be taken from a role that may still look',
    ],
];
