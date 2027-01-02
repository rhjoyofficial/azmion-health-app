# Trace of the web part: every requirement, where it is built, which test proves it

Written by `python scripts/trace-web.py` from the files; do not change it by hand. The words come from `requirements.md`, the lines from `trace-WP-26.txt`. What to do about the gaps stands in `plan-WP-26.md`, part 1.

| Kind | Built | Half | Missing | Phone apps | To be measured | Decision only | All |
|---|---|---|---|---|---|---|---|
| Functional | 149 | 8 | 11 | 6 | 0 | 0 | 174 |
| Business rules | 14 | 0 | 0 | 0 | 0 | 0 | 14 |
| Non-functional | 6 | 2 | 0 | 0 | 4 | 0 | 12 |
| Change requests | 36 | 1 | 0 | 2 | 2 | 3 | 44 |

Web screens of spec/06: 147, with a page 141, without one 6: WB-12 Partner clinics and hospitals, AD-50 Packages and plans, AD-51 Insurance claims, AD-54 Bionic links, AD-59 System health and backups, AD-60 Sample data status.

## Missing

| Id | Weight | What | What is there and what is not |
|---|---|---|---|
| FR-BKG-10 | C | book an in-person follow-up at a partner clinic | Table only. Goes with the clinics of WP-22 |
| FR-VLT-06 | C | read printed prescriptions by OCR into the vault (AI) | Table and switch only (20c) |
| FR-PAY-09 | C | direct bKash / Nagad gateways | bKash and Nagad work inside SSLCommerz; a direct line is not built |
| FR-AID-03 | S | show doctor-only prompts during the call, behind a switch | Table and switch only (20c). The switch is off by default |
| FR-SVC-04 | S | book home nursing / physio | A partner of this kind can be entered; nobody can order from one |
| FR-SVC-05 | S | list partner clinics and hospitals | No list for patients, no public page WB-12 |
| FR-SVC-06 | S | sell health packages | Tables only |
| FR-SVC-07 | S | sell family and corporate plans | Tables only |
| FR-SVC-08 | C | record hospital cashback / insurance claims (partner insurer, sample) | Table only |
| FR-BNC-01 | M | link a patient to a (sample) Bionic / Bor de Guna customer by phone with consent | The code reads a link, nothing can make one (14d, postponed 31 Dec: the shop has no feeds) |
| FR-BNC-06 | M | sort customers into customer types (setting) and give reward tokens on shop purchases, kept in the one token ... | The token book stands (FR-PAY-12). Kinds of customers and tokens for purchases in the shop are 14d |

## Only half

| Id | Weight | What | What is there and what is not |
|---|---|---|---|
| FR-FND-07 | S | monitor uptime of web, API, call server and AI service | The checks exist, nobody is told: no probe every minute, no alarm, no page AD-59, no watcher outside. Only the backups tell the admins |
| FR-FND-13 | M | expose one versioned REST API with an OpenAPI description for the apps | Every address that stands is described. The doors the apps need for calls, prescriptions, checkout and the day of the doctor are not built: first job of WP-27 |
| FR-CALL-12 | M | show the AI/recording indicator only when the indicator switch is on (default off) | The sign "AI is listening" is not drawn on any page of a call: switched on, `ai.indicator` changes nothing. Off is the default, and "This call is recorded" is always shown, as the spec wants |
| FR-ADM-02 | M | edit every business setting in section 8 without code, logged | Every setting can be changed, but some change nothing: see "Settings that nothing reads" |
| FR-AID-02 | M | listen silently to the call (D1) and keep a live transcript | The text comes from the sealed pieces of the recording, minutes later. A live text is 20c |
| FR-AID-08 | M | run on a swappable AI vendor, including a self-hosted option | Only the practice AI stands behind the contract. No second vendor and no own machine has been tried (20c; the key is Joy's, K3) |
| FR-BNC-02 | M | apply perk tiers (settings) | The steps of the shop and their discount stand. Without the link no patient can be on one |
| FR-WEB-06 | S | work in a low-data mode (smaller images, audio-first) | Pages and pictures are light. A call in low-data mode does not begin without the camera: nothing reads `low_data.video_off_by_default` |
| NFR-01 | - | Security: OWASP ASVS level 2 practices; server-side authorisation on every record; secrets only in .env (Joy ... | Parts are proven package by package. One look over the whole, with the list of ASVS level 2: part 26d |
| NFR-05 | - | Availability: design for 99.5% (measured only after deployment); every service has a health endpoint | Every service has a check; who watches it is FR-FND-07 |
| CR-22 | - | Doctors may upload documents as PDF from day one, besides JPG and PNG. PDFs with active content or encryption ... | The virus scanner is being built (wp/25s-scanner) |

## Signs found in the code itself

- **Tables whose model nothing uses:** AiLivePrompt (FR-AID-03), BionicCustomer (FR-BNC-01), CustomerType (FR-BNC-06), CorporateAccount (no id), EntitlementUsage (no id), InsuranceClaim (FR-SVC-08), Package (FR-SVC-06), PackagePurchase (no id), Plan (FR-SVC-07), PlanMember (no id), PlanSubscription (no id).
- **Settings that nothing reads:** `ai.live_batch_ms`, `ai.prompt_min_gap_seconds`, `api.v1_sunset_days`, `consult.types`, `low_data.video_off_by_default`, `notifications.lock_screen_detail`, `payments.gateway_fee_on_refund`, `support.first_reply_hours`, `vault.ocr`, `ai.indicator`, `doctor.live_prompts`, `doctor.live_transcript`. An admin can change them and nothing happens.
- **Rows of the personal data map that are not implemented:** package_purchases.person_id, plan_members.person_id, plan_subscriptions.holder_user_id, insurance_claims.person_id, entitlement_usages.person_id, bionic_links.user_id.
- **Addresses for the phone apps:** the contract describes 209. Of those spec/05 names for patients and doctors these are not there yet: Foundation and security 2 of 6; Accounts, family and consent 3 of 48; Doctors and schedules 6 of 14; Find and book 1 of 17; Calls 18 of 18; Prescription 17 of 17; Health record vault 13 of 22; Payments (sandbox) 6 of 17; Notifications, trust and support 2 of 15; Doctor portal 21 of 26; Admin and settings 2 of 2; The two AIs 8 of 14; Services (sample partners) 14 of 17; Bionic perks (sample shop) 3 of 8. A page of the web does not need them (WP-27).

## Foundation

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-FND-01 | M | have one role-and-permission model used by every app and API | built | Core/Auth/BasePolicy, Foundation/Actions/UpdateRolePermissions | RouteCoverageTest, Foundation/PermissionCatalogueTest, Foundation/PermissionGateTest | 57 |
| FR-FND-02 | M | write an audit log entry for every create/change/delete of health, ... | built | Core/Audit/AuditLogger | Core/Audit/AuditLoggerTest, Core/Audit/AuditTrailActionsTest, Admin/Audit/AuditIndexTest | 15 |
| FR-FND-03 | M | encrypt data in transit (HTTPS/WSS/SRTP) and sensitive fields and ... | built | Core/Crypto/BlindIndex, Core/Files/EnvelopeCipher | tests/Unit/Core/Files/EnvelopeCipherTest, Core/Files/SealedFilesTest, Foundation/SessionEncryptDefaultTest | 10 |
| FR-FND-04 | M | turn two-step login ON by default for every user of every role; only ... | built | Foundation/Actions/EnableTwoStep, Foundation/Actions/DisableTwoStep | Foundation/TwoStepTest, Foundation/TwoStepRoleGuardTest | 18 |
| FR-FND-05 | M | rate-limit logins, OTP sends, forms and public APIs | built | Core/Http/RateLimits | Foundation/RateLimitTest, Foundation/CodesPerDayTest, Foundation/CodeRequestTest | 49 |
| FR-FND-06 | M | back up the database and files on a schedule and prove a restore | built | Foundation/Backups/Replay, infra/local/backup/try.sh | Foundation/Backups/RestoreCheckTest, Foundation/Backups/RestoreDoorTest, Foundation/Backups/ReplayTest | 41 |
| FR-FND-07 | S | monitor uptime of web, API, call server and AI service | **half** | Core/Health/HealthReport, Foundation/Jobs/WatchBackupsJob | Health/HealthChecksTest, Health/HealthEndpointTest, Foundation/Backups/WatchBackupsTest | 31 |
| FR-FND-08 | M | keep records in FHIR-shaped structures (patient, encounter, ... | built | Accounts/Support/Export/FhirShape | Accounts/ExportFilesTest, Accounts/ExportTest, Vault/VaultExportTest | 37 |
| FR-FND-09 | M | delete data automatically when its retention setting expires, with a ... | built | Core/DataRights/Retention/RetentionNight | Core/DataRights/Retention/RetentionNightTest, Core/DataRights/Retention/RetentionRulesTest, Core/DataRights/HealthRecord/HealthRecordEndsTest | 38 |
| FR-FND-10 | M | keep all data and files movable to a Bangladesh server by ... | built | Core/Files/FileStore, Core/Files/Bucket | Core/Files/FileStoreTest, Core/Files/BucketStoreTest | 29 |
| FR-FND-11 | M | run in a sample data mode that seeds and resets the full test data set | built | Core/Sample/SampleData | Core/Sample/SampleCommandsTest, Core/Sample/SampleModeTest, Sample/SampleDataTest | 38 |
| FR-FND-12 | S | detect fraud signals: many accounts per device, repeated refunds, ... | built | Foundation/Jobs/FraudScanJob, Foundation/Fraud/DeviceLogins | Foundation/Fraud/FraudRulesTest, Foundation/Fraud/FraudPageTest | 28 |
| FR-FND-13 | M | expose one versioned REST API with an OpenAPI description for the apps | **half** | openapi/openapi.yaml | Health/OpenApiContractTest, Accounts/AccountsOpenApiTest, Foundation/SignInOpenApiTest | 17 |
| FR-FND-14 | M | give an emergency access path that opens a record only with a written ... | built | DoctorPortal/Actions/Emergency/OpenEmergencyAccess, Admin/Actions/Emergency/ReviewEmergencyAccess | DoctorPortal/EmergencyAccessTest, DoctorPortal/EmergencyRoutesTest, Admin/EmergencyReviewTest | 33 |
| FR-FND-15 | M | in sample data mode, create one ready test login for EVERY role in ... | built | database/sample/LoginsSample | Sample/SampleDataTest, Foundation/SignInFlowMatrixTest | 38 |

## Accounts, family, consent

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-ACC-01 | M | let a patient sign up with phone number and one-time code (in testing ... | built | Accounts/Actions/RegisterPatient, Foundation/Actions/RequestCode | Accounts/RegisterPatientTest, Foundation/CodeVerifyTest, Foundation/MessageLogRouteTest | 41 |
| FR-ACC-02 | M | hold a patient profile: name, birth date, sex, district/upazila, ... | built | Accounts/Actions/Profile/UpdateProfile, Accounts/Actions/Profile/SaveIdentity | Accounts/ProfileTest, Accounts/IdentityTest, Accounts/AllergyConditionTest | 43 |
| FR-ACC-03 | M | allow dependant profiles inside an account and linked adult accounts ... | built | Accounts/Actions/Family/AddDependant, Accounts/Actions/Access/SetSharing | Accounts/DependantTest, Accounts/SharingTest, Accounts/PersonAccessMatrixTest | 84 |
| FR-ACC-04 | M | let a caregiver act for a patient with an "acting for" bar always ... | built | Accounts/Actions/Caregivers/InviteCaregiver, kit/navigation/bars.tsx | Accounts/CaregiverLinkTest, Accounts/ActingForAuditTest, kit/navigation/parts.test.tsx | 48 |
| FR-ACC-05 | M | treat a person under the "own account age" (setting, default 16, ... | built | Accounts/Actions/Moves/StartOwnAccountMove | Accounts/OwnAccountMoveTest, Accounts/OwnAccountStartTest, Calls/GateTest | 57 |
| FR-ACC-06 | M | take sign-up consent in at most TWO ticks (DR-02): tick 1 required = ... | built | Accounts/Actions/RecordConsentTicks | Accounts/ConsentReachTest, Accounts/RecordConsentTest, Accounts/OptionalConsentTest | 44 |
| FR-ACC-07 | M | take a consent for each consultation (BMDC 5.4), recorded with the ... | built | Accounts/Actions/Consent/GiveConsultConsent | Calls/GateTest, Booking/BookConsultStatementsTest, Calls/SpokenConsentTest | 24 |
| FR-ACC-08 | M | ask for consent again when a consent text changes, at the next login | built | Accounts/Actions/Consent/PublishConsentText, Accounts/Actions/Consent/RenewConsent | Accounts/ReConsentTest, Accounts/ConsentGateRoutesTest, Accounts/DependantReConsentTest | 39 |
| FR-ACC-09 | M | switch every screen between Bangla and English | built | kit/i18n/messages.ts | Ui/TranslationsTest, Ui/LocaleTest, Ui/LangPlaceholdersTest | 17 |
| FR-ACC-10 | M | give privacy controls: who sees what in family and with doctors | built | Accounts/Actions/Access/HideItem | Accounts/HiddenItemTest, Vault/HiddenValueTest, Prescriptions/HiddenConsultTest | 36 |
| FR-ACC-11 | M | give data rights: download my data, ask for correction, ask for ... | built | Accounts/Actions/DataRights/MakeDataRequest, Accounts/Actions/DataRights/EraseAccount | Accounts/ExportTest, Accounts/CorrectionTest, Accounts/ErasureTest | 66 |
| FR-ACC-12 | M | lock the patient app AND the doctor app with a PIN or fingerprint / ... | **app** | Foundation/Actions/SetPin | Foundation/PinTest | 12 |
| FR-ACC-13 | M | list the devices logged in; a new device needs code + PIN | built | Foundation/Actions/StartDeviceSession, Foundation/Actions/RevokeDeviceSession | Foundation/DeviceSessionTest, Foundation/TokenTest | 21 |
| FR-ACC-14 | M | move an account safely to a new phone number | built | Accounts/Actions/StartPhoneChange, Accounts/Actions/Moves/StartSupportNumberMove | Accounts/PhoneChangeTest, Accounts/SupportNumberMoveTest, Accounts/NumberMoveWaitTest | 43 |
| FR-ACC-15 | M | log every consent given or withdrawn | built | Accounts/Actions/Consent/RecordConsent | Accounts/ConsentLogTest, Accounts/WithdrawConsentTest | 24 |
| FR-ACC-16 | M | let a family group hold several adults, each with their OWN login, ... | built | Accounts/Actions/Family/InviteFamilyAdult | Accounts/FamilyGroupTest, Accounts/HolderTransferTest, Accounts/FamilyLeaveTest | 37 |
| FR-ACC-17 | S | show a profile completeness percentage from the fields filled; under ... | built | Accounts/Actions/Profile/ComputeCompleteness | Accounts/ProfileTest, kit/accounts/completeness-bar.test.tsx | 28 |
| FR-ACC-18 | M | let a patient (or the family adult for a dependant) withdraw AI ... | built | Accounts/Actions/Consent/SetAiListening | Accounts/AiListeningTest, AI/TakenBackTest, AI/ConsentGateTest | 27 |

## Doctors

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-DOC-01 | M | let a doctor register with BMDC number, degrees, speciality, documents | built | Doctors/Actions/Application/SubmitApplication | Doctors/Apply/SubmitApplicationTest, Doctors/Journeys/ApplyJourneyTest | 13 |
| FR-DOC-02 | M | approve or reject doctors with a checklist and reason | built | Doctors/Actions/Review/DecideApplication | Doctors/Review/DecideApplicationTest, Doctors/Review/SecondApproverTest | 29 |
| FR-DOC-03 | M | store credential expiry dates and warn before expiry; block when ... | built | Doctors/Actions/Review/ExpireCredentials, Doctors/Actions/Review/WarnCredentials | Doctors/Review/ExpiryTest, Doctors/Review/CredentialDatesTest | 19 |
| FR-DOC-04 | M | let a doctor set weekly schedules, slot length, breaks, leave | built | Doctors/Actions/Schedule/SaveWeeklyPlan | Doctors/SaveWeeklyPlanTest, Doctors/ScheduleExceptionsTest, Doctors/ReconcileSlotsTest | 46 |
| FR-DOC-05 | M | run a duty roster with shifts, duty doctors and a supervisor | built | Doctors/Actions/Roster/PublishShift | Doctors/RosterTest, Doctors/DutyRolesTest, Booking/Duty/BoardTest | 35 |
| FR-DOC-06 | M | manage departments and specialities | built | Doctors/Actions/Catalogue/SaveSpeciality | Doctors/Catalogue/CatalogueTest, Doctors/SpecialitySeatTest | 24 |
| FR-DOC-07 | M | show on every doctor profile: name, qualification, BMDC no., ... | built | Core/Directory/PublicDoctorDirectory | Web/SiteDoctorsTest, Doctors/Directory/PublicDoctorsTest, Calls/CallPageTest | 42 |
| FR-DOC-08 | S | let a doctor be told "credential due" and upload renewals | built | Doctors/Actions/Application/UploadCredential, Doctors/Actions/Review/DecideCredential | Doctors/Review/RenewalTest, Doctors/Apply/OwnCredentialsTest | 21 |

## Find and book

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-BKG-01 | M | list doctors with search and filters (speciality, language, fee, ... | built | Core/Directory/PublicDoctorDirectory | Booking/Danger/FindDoctorTest, Doctors/Directory/DoctorDirectoryTest, Web/SiteDoctorInputTest | 39 |
| FR-BKG-02 | M | book a scheduled consult in a free slot; a slot is never double-booked | built | Booking/Actions/Booking/BookConsult | Booking/BookConsultTest, Schema/Concurrency/Wp12BookingRaceTest | 40 |
| FR-BKG-03 | M | run an instant GP queue to the first free duty doctor, showing the ... | built | Booking/Actions/Queue/RunQueue | Booking/Queue/RunQueueTest, Booking/Queue/AcceptOfferTest, Booking/Queue/DoctorNowOfferTest | 29 |
| FR-BKG-04 | M | show honest availability: only bookable when a doctor is really on ... | built | Doctors/Actions/Roster/SetDutyStatus, Booking/Actions/Queue/ReadQueue | Doctors/DutyStatusTest, Doctors/RecomputeBookabilityTest, Booking/Queue/JoinQueueTest | 37 |
| FR-BKG-05 | M | let patients reschedule and cancel under settings rules | built | Booking/Actions/Booking/MoveBooking, Booking/Actions/Booking/CancelBooking | Booking/Change/MoveBookingTest, Booking/Change/CancelBookingTest | 36 |
| FR-BKG-06 | M | remind before the consult (push, SMS log, in-app) | built | Support/Reminders/BookingReminders | Support/BookingRemindersTest, Support/PlannedRemindersTest | 34 |
| FR-BKG-07 | M | collect a pre-visit symptom form | built | Booking/Actions/Intake/SaveIntake | Booking/Intake/SaveIntakeTest, Booking/Intake/ReadIntakeTest | 20 |
| FR-BKG-08 | M | accept a Bangla voice note at intake (record + play; AI summary in ... | built | Booking/Actions/Intake/SaveVoiceNote, AI/Work/VoiceNoteWork | Booking/Intake/VoiceNoteTest, AI/BriefTest | 31 |
| FR-BKG-09 | S | support referral and second opinion between doctors with the ... | built | Booking/Actions/Referrals/ProposeReferral | Booking/Referrals/ProposeReferralTest, Booking/Referrals/BookReferralTest, Booking/Referrals/DoctorReferralFormTest | 25 |
| FR-BKG-10 | C | book an in-person follow-up at a partner clinic | **missing** | - | - | - |
| FR-BKG-11 | M | show a danger-sign check at the start of booking; emergency number + ... | built | Booking/Actions/Danger/CheckDangerSigns, Support/Actions/EmergencyHelp | Booking/Danger/DangerCheckTest, Booking/Danger/EmergencyPageTest, Web/EmergencyPageTest | 42 |
| FR-BKG-12 | M | apply no-show rules for patient and doctor from settings | built | Booking/Actions/NoShow/CheckNoShows | Booking/NoShow/CheckNoShowsTest, Booking/NoShow/NoShowMoneyTest | 21 |
| FR-BKG-13 | M | label each consult: first, follow-up, BMDC follow-up | built | Booking/Support/BookingLabel | Booking/BookingRulesTest, Booking/Mine/MyBookingsPageTest | 33 |
| FR-BKG-14 | S | let a health worker book and join for a patient as an assisted consult | built | Booking/Actions/Assist/OpenAssistSession, Booking/Actions/Assist/RegisterAndHelp | Booking/Assist/BookBesideTest, Booking/Assist/PayBesideTest, Calls/HelperInCallTest | 35 |

## Calls

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-CALL-01 | M | hold video consults between patient and doctor on app and browser ... | built | Calls/Actions/Room/AskToken, Calls/Actions/Room/StartCall | Calls/GateTest, Calls/TokenTest, tests/site/call-journeys.mjs | 40 |
| FR-CALL-02 | M | hold audio-only consults | built | Calls/Actions/Room/AskToken | Calls/GateTest, pages/patient/calls/call.test.tsx | 21 |
| FR-CALL-03 | M | fall back to audio automatically when the network is weak | built | kit/call/network.ts | kit/call/network.test.ts, kit/call/room-store.test.ts | 51 |
| FR-CALL-04 | M | reconnect automatically after a drop; if the doctor drops, hold the ... | built | Calls/Actions/Room/CallAgain, Calls/Actions/Room/AnswerEnough | Calls/EveryEndTest, Calls/PresenceTest | 47 |
| FR-CALL-05 | M | ring the phone for an incoming call even when the app is closed | **app** | Calls/Actions/Room/RingAgain | Calls/RingTest | 10 |
| FR-CALL-06 | M | share and view documents during the call | built | Calls/Actions/Papers/SendPaper | Calls/PapersTest, kit/call/papers.test.tsx | 32 |
| FR-CALL-07 | M | text chat during the call, saved to the consult | built | Calls/Actions/Chat/WriteMessage | Calls/ChatTest, kit/call/chat.test.tsx | 30 |
| FR-CALL-08 | M | let invited people join only as registered users with a code (no link ... | built | Calls/Actions/Invite/InviteToCall, Calls/Actions/Invite/JoinByCode | Calls/InviteTest, Calls/TakenOverTest | 26 |
| FR-CALL-09 | M | record the FULL call, start to end, securely on our own server ... | built | Calls/Actions/Recording/SealPiece, Calls/Actions/Rules/SetRecordingRule | Calls/SealTest, Calls/RecordingRuleTest, Calls/WatchTest | 44 |
| FR-CALL-10 | S | measure call quality (bitrate, drops) per consult | built | Calls/Actions/Numbers/KeepMinute, Calls/Actions/Numbers/SumUpNumbers | Calls/NumbersTest, Calls/OfficeConsultsTest | 19 |
| FR-CALL-11 | M | show an in-call checklist to the doctor: say name and degree, confirm ... | built | Calls/Actions/Room/TickPoint | Prescriptions/SignPrescriptionTest, pages/console/calls/call.test.tsx | 23 |
| FR-CALL-12 | M | show the AI/recording indicator only when the indicator switch is on ... | **half** | Web/Http/Controllers/Api/AppConfigController | Admin/AppConfigTest | 8 |

## Prescription

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-RX-01 | M | build an e-prescription: diagnosis, medicines (name in CAPITALS, ... | built | Prescriptions/Actions/Drafts/SaveDraft | Prescriptions/SaveDraftTest, Prescriptions/WritingPageTest, tests/site/rx-journeys.mjs | 28 |
| FR-RX-02 | M | refuse to sign without a diagnosis | built | Prescriptions/Actions/SignPrescription | Prescriptions/SignPrescriptionTest | 17 |
| FR-RX-03 | M | apply medicine rules from versioned rule data: list O any mode, A ... | built | Prescriptions/Checks/CheckPrescription | Prescriptions/RuleCheckTest, Prescriptions/NeverRemoteTest, Prescriptions/NamesOfTheLawTest | 25 |
| FR-RX-04 | M | search a medicine database (sample list now, one import replaces it) | built | Prescriptions/Actions/Medicines/SearchMedicines, Prescriptions/Actions/Medicines/LoadMedicineList | Prescriptions/MedicineListTest | 8 |
| FR-RX-05 | S | warn on interaction and allergy against the patient's record | built | Prescriptions/Checks/CheckPrescription | Prescriptions/PairCheckTest, Prescriptions/AllergyCheckTest | 14 |
| FR-RX-06 | M | sign from the doctor's logged-in session (no extra PIN, DR-11); on a ... | built | Prescriptions/Actions/SignPrescription | Prescriptions/SignPrescriptionTest, Prescriptions/QrPageTest | 33 |
| FR-RX-07 | M | produce a prescription PDF with doctor name, BMDC no., contact | built | Prescriptions/Actions/Paper/MakePaper | Prescriptions/PrescriptionPdfTest, Prescriptions/PrescriptionPageTest | 32 |
| FR-RX-08 | M | amend or cancel a signed prescription only with a reason, keeping ... | built | Prescriptions/Actions/StartChange, Prescriptions/Actions/CancelPrescription | Prescriptions/EndPrescriptionTest, Prescriptions/OfficeCancelTest | 16 |
| FR-RX-09 | M | order lab tests from the prescription | built | Services/Actions/PlaceLabOrder | Services/LabOrderTest | 14 |
| FR-RX-10 | M | create medicine reminders from the prescription | built | Prescriptions/Actions/Patient/ChangeReminder | Prescriptions/MedicineRemindersTest | 10 |
| FR-RX-11 | M | schedule follow-ups from the prescription | built | Prescriptions/Support/PatientRows | Prescriptions/PrescriptionAccessTest, pages/patient/prescriptions/show.test.tsx | 17 |
| FR-RX-12 | M | allow a free report follow-up window after a consult (days = setting) | built | Prescriptions/Actions/Patient/SendReport, Prescriptions/Actions/AnswerReport | Prescriptions/SendReportTest | 15 |
| FR-RX-13 | M | let the patient choose any pharmacy and consent before a prescription ... | built | Accounts/Actions/Consent/GivePharmacyConsent, Services/Actions/SendToPharmacy | Services/PharmacyOrderTest | 13 |
| FR-RX-14 | M | keep the prescription flexible and light for busy doctors: only the ... | built | Prescriptions/Documents/PrescriptionPage | Prescriptions/PrescriptionPageTest, Prescriptions/DosePlanTest | 29 |

## Health record

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-VLT-01 | M | upload reports and images any time with no size worry for the user: a ... | built | Vault/Actions/Uploads/OpenUpload, Vault/Actions/Uploads/AddUploadPage | Vault/UploadFlowTest, Vault/UploadLimitsTest | 43 |
| FR-VLT-02 | M | keep a per-person vault of reports, prescriptions, consult notes | built | Vault/Actions/Items/ListVaultItems | Vault/VaultItemTest, Vault/VaultAccessMatrixTest | 42 |
| FR-VLT-03 | M | show a health timeline | built | Vault/Actions/Timeline/ReadTimeline | Vault/TimelineTest, Vault/TimelineScopeTest | 11 |
| FR-VLT-04 | M | share chosen items with a doctor, time-limited | built | Vault/Actions/Shares/ShareItemsWithDoctor | Vault/DoctorShareTest, Vault/ShareWindowTest | 31 |
| FR-VLT-05 | S | show recent items offline on the phone | **app** | - | - | - |
| FR-VLT-06 | C | read printed prescriptions by OCR into the vault (AI) | **missing** | - | - | - |
| FR-VLT-07 | C | track report values over time with the report's own normal range | built | Vault/Actions/Values/ListValues | Vault/ObservationTest, Vault/ValuesPagesTest | 30 |
| FR-VLT-08 | C | keep a wellness log (weight, BP, sugar) | built | Vault/Actions/Values/RecordObservations | Vault/ObservationTest, Vault/ObservationTypeRuleTest | 17 |
| FR-VLT-09 | S | alert a duty doctor when an uploaded value is in a danger range ... | built | Vault/Actions/Alerts/RaiseCriticalAlert, Vault/Actions/Alerts/EscalateAlert | Vault/RaiseAlertTest, Vault/EscalationTest, Vault/AlertOutcomeTest | 40 |

## Payments

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-PAY-01 | M | take payment through SSLCommerz sandbox (cards, bKash, Nagad inside ... | built | Payments/Actions/Checkout/StartPayment, Payments/Actions/Checkout/SettlePayment | Payments/Checkout/StartPaymentTest, Payments/Settle/SettlePaymentTest, Payments/Gateway/SslCommerzAskTest | 75 |
| FR-PAY-02 | M | support both money models by setting: platform collects and pays ... | built | Payments/Support/PriceLines | Payments/PostingsTest, Payments/MoneyStoriesTest | 7 |
| FR-PAY-03 | M | refund automatically when the rules say so, to the original method by ... | built | Payments/Actions/Refunds/SendRefund | Payments/Refunds/SendRefundTest, Payments/Refunds/RefundStoriesTest, Booking/NoShow/NoShowMoneyTest | 25 |
| FR-PAY-04 | M | keep a wallet / credit balance in whole taka; refunds of fee ... | built | Payments/Actions/Wallet/AdjustWallet | Payments/Wallet/WalletPagesTest, Payments/Pages/ToWalletTest | 25 |
| FR-PAY-05 | M | issue invoices and receipts | built | Payments/Actions/Papers/IssuePaper | Payments/Papers/IssuePaperTest, Payments/Papers/RenderPaperTest | 32 |
| FR-PAY-06 | M | reconcile gateway reports against payments | built | Payments/Actions/Bank/CompareBatch, Payments/Actions/Bank/SolveDifference | Payments/Night/NightCompareTest, Payments/Doctor/BankFileTest | 39 |
| FR-PAY-07 | M | calculate and record doctor payouts | built | Payments/Actions/Payouts/MakeBatch | Payments/Doctor/PayoutBatchTest, Payments/Doctor/PayoutStoriesTest | 20 |
| FR-PAY-08 | M | store all money as integer WHOLE TAKA with a ledger (no poisha, no ... | built | Core/Money/Money, Core/Ledger/LedgerPoster | tests/Unit/Core/Money/MoneyTest, Core/Ledger/PostingRulesTest, Core/Ledger/DatabaseEnforcementTest | 36 |
| FR-PAY-09 | C | direct bKash / Nagad gateways | **missing** | - | - | - |
| FR-PAY-10 | M | let a doctor withdraw earnings only when the available balance ... | built | Payments/Actions/Withdrawals/AskWithdrawal | Payments/Doctor/WithdrawalTest | 15 |
| FR-PAY-11 | M | settle a fee difference when a consult is passed to a doctor with a ... | built | Payments/Support/PassMoneyDesk | Payments/Dues/PassMoneyTest, Booking/DoctorOut/PassWithMoneyTest | 42 |
| FR-PAY-12 | M | run reward tokens across the whole service on one token ledger ... | built | Perks/Actions/SaveEarnRule, Perks/Actions/FillCredits | Perks/ConsultCreditTest, Perks/EarnRuleOfficeTest, Perks/PayWithDiscountDoorsTest | 23 |

## Messages, trust, support

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-NTF-01 | M | send push notifications (FCM) | **app** | Core/Notify/Notifier | Core/Notify/NotifierTest | 8 |
| FR-NTF-02 | M | keep a notification centre in app and web | built | Support/Actions/Notices/ListNotices | Support/NoticeCentreTest, Support/NoticeBellTest | 18 |
| FR-NTF-03 | M | send messages from editable templates (push, SMS log, email log) | built | Support/Actions/Texts/PublishText | Support/MessageTextsTest, Support/TemplateRulesTest | 41 |
| FR-NTF-04 | M | take complaints / grievances with tracking to closure (BMDC 7.5) | built | Support/Actions/Complaints/FileComplaint, Support/Actions/Complaints/MoveComplaint | Support/Complaints/ComplaintStepsTest, Support/Complaints/ComplaintClockTest | 16 |
| FR-NTF-05 | M | offer support chat and a call-back request | built | Support/Actions/Chat/WriteMessage, Support/Actions/Chat/AskCallBack | Support/Chat/ChatTest, Support/Chat/CallBackTest | 16 |
| FR-NTF-06 | M | after a consult is closed, let the patient give a rating + comment ... | built | Support/Actions/Reviews/GiveReview, Support/Actions/Reviews/PublishReview | Support/Reviews/ReviewModerationTest, Support/Reviews/OwnReviewTest | 26 |
| FR-NTF-07 | M | show emergency helplines (list = setting) | built | Support/Actions/EmergencyHelp | Support/HelplineEntriesTest, Web/EmergencyPageTest | 8 |
| FR-NTF-08 | M | show the nearest hospitals by upazila (list = setting) | built | Support/Actions/EmergencyHelp | Support/HospitalEntriesTest, Web/EmergencyPageTest | 9 |

## Doctor portal

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-DPT-01 | M | show the doctor's queue: today, instant, follow-ups | built | DoctorPortal/Actions/Day/ReadMyDay | DoctorPortal/MyDayTest, pages/console/home.test.tsx | 10 |
| FR-DPT-02 | M | show the patient's history for the consult (only what the doctor may ... | built | DoctorPortal/Actions/History/ReadPatientHistory | DoctorPortal/HistoryTest | 27 |
| FR-DPT-03 | M | hold a post-call workspace: notes, prescription, follow-up, sign | built | DoctorPortal/Actions/Work/ShowWorkspace, DoctorPortal/Actions/Notes/SaveNote | DoctorPortal/WorkPageTest, DoctorPortal/NotesTest | 24 |
| FR-DPT-04 | M | keep templates and favourite medicines / advice | built | DoctorPortal/Actions/Templates/SaveTemplate | DoctorPortal/TemplatesTest | 10 |
| FR-DPT-05 | M | show earnings and payouts | built | Payments/Support/OwnEarnings | Payments/Doctor/EarningsPageTest, Payments/Doctor/DoctorEarningsApiTest | 17 |
| FR-DPT-06 | S | show the doctor's own performance (consults, times, ratings if on) | built | DoctorPortal/Actions/Numbers/ReadNumbers | DoctorPortal/NumbersTest | 5 |
| FR-DPT-07 | M | answer doctor-reviewed chats in an inbox | built | DoctorPortal/Actions/Chats/AnswerChat | DoctorPortal/ChatsTest, DoctorPortal/ChatsRaceTest | 13 |
| FR-DPT-08 | M | work in a phone browser for queue, chat and signing (the doctor app ... | built | pages/console/work/consult.tsx, pages/console/duty/index.tsx | pages/console/work/work.browser.test.tsx, pages/console/work/consult.test.tsx | 12 |
| FR-DPT-09 | M | let a doctor in an emergency cancel, pass to another available ... | built | Booking/Actions/DoctorOut/ActForDoctor, Booking/Actions/DoctorOut/AnswerPass | Booking/DoctorOut/ActForDoctorTest, Booking/DoctorOut/AnswerPassTest, Support/Tasks/CareCallTest | 38 |

## Admin

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-ADM-01 | M | show an admin dashboard (consults, revenue, queue health, complaints) | built | Admin/Metrics/ReadStaffHome, Admin/Metrics/DailyMetrics | Admin/StaffHomeTest, Admin/DailyMetricsTest | 19 |
| FR-ADM-02 | M | edit every business setting in section 8 without code, logged | **half** | Core/Settings/SettingsService | Core/Settings/SettingCatalogueTest, Core/Settings/SettingsReadInCodeTest, Admin/AdminSettingsRoutesTest | 46 |
| FR-ADM-03 | M | manage medicine rule data and the danger-sign list as versioned data ... | built | Core/RuleSets/RuleSetService | Core/RuleSets/RuleSetServiceTest, Support/DangerSignEntriesTest, Prescriptions/MedicineRuleEntriesTest | 32 |
| FR-ADM-04 | M | manage coverage areas (division, district, upazila) | built | Admin/Actions/SetCoverage | Admin/AreasCoverageTest, Admin/AreasImportTest | 30 |
| FR-ADM-05 | M | handle recording requests (older than 7 days) as a tracked manual ... | built | Admin/Actions/Recordings/RecordingRequests | Admin/RecordingRequestTest | 4 |
| FR-ADM-06 | S | run quality review of sampled consults (medical lead) | built | Admin/Actions/Quality/DrawSample, Admin/Actions/Quality/FinishReview | Admin/QualityReviewTest | 7 |
| FR-ADM-07 | M | edit website pages and blog (CMS) | built | Admin/Actions/PublishCmsVersion | Admin/CmsVersionsTest, Admin/CmsScheduleTest, Web/SiteCmsPagesTest | 40 |
| FR-ADM-08 | M | report and export (CSV/XLSX) on consults, money, doctors, complaints | built | Admin/Reports/OrderReport | Admin/ReportPageTest, Admin/ReportFileTest, Payments/MoneyReportsTest | 37 |
| FR-ADM-09 | M | set brand from settings: product name (default "Dorodi"), Bangla ... | built | Core/Ui/BrandTheme, Admin/Actions/SaveBrand | Admin/BrandSaveTest, Ui/BrandStyleTest, Notify/BrandInTextsTest | 29 |
| FR-ADM-10 | M | keep a clinical incident log: report, investigate, close | built | Admin/Actions/Incidents/MoveIncident | Admin/IncidentStepsTest, Admin/ReportIncidentTest, Admin/IncidentAlarmTest | 30 |

## AI of the doctor

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-AID-01 | M | give the doctor a pre-visit AI brief from the form, voice note and ... | built | AI/Actions/Brief/ShowBrief | AI/BriefTest, AI/BriefAfterPassTest | 21 |
| FR-AID-02 | M | listen silently to the call (D1) and keep a live transcript | **half** | AI/Actions/Transcript/HearPiece | AI/TranscriptTest, AI/DoctorSaidTest | 40 |
| FR-AID-03 | S | show doctor-only prompts during the call, behind a switch | **missing** | - | - | - |
| FR-AID-04 | M | draft a SOAP note and a prescription after the call; the doctor edits ... | built | AI/Actions/Drafts/StartDrafts, AI/Actions/Drafts/DecideItem | AI/DraftTest, AI/WorkAiTest, AI/NothingForThePatientTest | 46 |
| FR-AID-05 | M | draft a Bangla care plan for the doctor to approve | built | AI/Work/ConsultDraftWork | AI/DraftTest, AI/WorkAiTest | 45 |
| FR-AID-06 | M | show AI confidence and the source line for each draft item | built | AI/Actions/Drafts/ShowDrafts | AI/DraftTest, AI/DoctorSaidTest, pages/console/work/parts/ai-part.test.tsx | 60 |
| FR-AID-07 | M | track what the doctor changed in AI drafts | built | AI/Actions/Changes/CountChanges | AI/ChangesTest | 6 |
| FR-AID-08 | M | run on a swappable AI vendor, including a self-hosted option | **half** | services/ai/app/adapters/contracts.py | AI/AiServiceContainerTest, AI/AiOfficeTest | 12 |

## AI of the patient

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-AIP-01 | M | answer general health information as a chat, labelled AI | built | AI/Actions/Helper/SendHelperMessage | AI/Helper/HelperAnswerTest, AI/Helper/HelperPageTest | 20 |
| FR-AIP-02 | M | help find the right type of doctor by open criteria (never "better ... | built | AI/Work/TopicWork | AI/Helper/HelperAnswerTest, AI/Helper/HelperSwitchesTest | 21 |
| FR-AIP-03 | S | read back the patient's own report values with the report's range, ... | built | Vault/Reads/OwnReportValues | AI/Helper/ReadValueTest | 13 |
| FR-AIP-04 | M | explain in general what a medicine on the patient's own prescription ... | built | AI/Actions/Helper/ShowMedicines | AI/Helper/ExplainMedicineTest, Prescriptions/MedicineRemindersTest | 23 |
| FR-AIP-05 | M | sort every chat into normal / beyond normal / danger; danger shows ... | built | AI/Work/TriageWork | AI/Helper/DangerFirstTest | 13 |
| FR-AIP-06 | M | send a chat to a duty doctor in one tap; the doctor replies in own ... | built | AI/Actions/Helper/SendTalkToDoctor | AI/Helper/SendTalkTest, DoctorPortal/PaidChatTest | 30 |
| FR-AIP-07 | M | have one on/off switch per AI capability, defaults per P9 | built | AI/Actions/ShowAiOffice | AI/Helper/HelperSwitchesTest, AI/AiOfficeTest | 14 |

## Services

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-SVC-01 | M | book home lab sample collection with a partner lab | built | Services/Actions/PlaceLabOrder | Services/LabOrderTest, Services/LabOrderDoorsTest | 20 |
| FR-SVC-02 | M | deliver lab reports into the vault | built | Vault/Actions/Reports/KeepLabReport | Services/LabReportDoorTest | 14 |
| FR-SVC-03 | M | order medicines from a partner pharmacy with the patient's consent | built | Services/Actions/SendToPharmacy, Services/Actions/Partner/OfferPrice | Services/PharmacyOrderTest, Services/SilentPartnerTest | 23 |
| FR-SVC-04 | S | book home nursing / physio | **missing** | - | - | - |
| FR-SVC-05 | S | list partner clinics and hospitals | **missing** | - | - | - |
| FR-SVC-06 | S | sell health packages | **missing** | - | - | - |
| FR-SVC-07 | S | sell family and corporate plans | **missing** | - | - | - |
| FR-SVC-08 | C | record hospital cashback / insurance claims (partner insurer, sample) | **missing** | - | - | - |
| FR-SVC-09 | M | manage partners and their users | built | Services/Actions/Office/SavePartner, Services/Actions/Office/AddPartnerUser | Services/OfficePartnersTest, Services/PartnerSeesOnlyOwnTest | 25 |
| FR-SVC-10 | M | track lab and pharmacy orders in admin | built | Services/Actions/Office/StopOrder | Services/OfficeOrdersTest | 18 |

## Perks

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-BNC-01 | M | link a patient to a (sample) Bionic / Bor de Guna customer by phone ... | **missing** | - | - | - |
| FR-BNC-02 | M | apply perk tiers (settings) | **half** | Perks/Support/Steps, Perks/Actions/SaveStep | Perks/DiscountPriceTest, Perks/StepTermsTest | 25 |
| FR-BNC-03 | M | keep data one way: perks flow in, health data never flows out | built | Perks/Support/Steps | tests/Architecture/RulesTest | 24 |
| FR-BNC-04 | M | run coupons and promo codes | built | Perks/Actions/SaveCoupon | Perks/CouponOfficeTest, Perks/CouponGuessTest, Schema/Concurrency/Wp14PerksRaceTest | 36 |
| FR-BNC-05 | S | run invite rewards: the inviter is rewarded only after the invited ... | built | Perks/Actions/PayInvites, Perks/Actions/RedeemInvite | Perks/PayInvitesTest | 9 |
| FR-BNC-06 | M | sort customers into customer types (setting) and give reward tokens ... | **missing** | - | - | - |

## Health videos

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-EDU-01 | M | give patients a Health videos area (patient app and patient web): ... | built | Education/Actions/Watch/ReadVideos | Education/PatientVideosContractTest, Education/VideosApiTest, pages/patient/videos/videos.test.tsx | 33 |
| FR-EDU-02 | M | let a doctor publish own health videos from the doctor app or console ... | built | Education/Actions/Own/SubmitVideo | Education/SubmitVideoTest, Education/MyVideosTest | 41 |
| FR-EDU-03 | M | let admin publish videos from the admin panel and review doctor ... | built | Education/Actions/Review/AnswerReview | Education/VideoReviewTest, Education/VideoLibraryTest | 44 |
| FR-EDU-04 | M | show the publisher on every video (doctor name + BMDC no., or the ... | built | Education/Actions/Watch/PlayVideo | Education/PatientVideosContractTest, Web/SiteVideosTest | 50 |
| FR-EDU-05 | S | let admin unpublish a video and let patients report one; reports ... | built | Education/Actions/Reports/ReportVideo, Education/Actions/Staff/UnpublishVideo | Education/VideoReportTest | 15 |
| FR-EDU-06 | S | store videos on our own storage with size and length limits ... | built | Education/Actions/Upload/TakePiece | Education/FilmUploadTest, Education/FilmCutterTest | 67 |

## Website and apps

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| FR-WEB-01 | M | show a public website (services, doctors, how it works, FAQ) from the ... | built | Web/Http/Controllers/HomeController | Web/SiteHomeTest, Web/SiteCmsPagesTest, Web/SiteHardeningTest | 31 |
| FR-WEB-02 | S | publish a health blog | built | Web/Http/Controllers/BlogController | Web/SiteBlogTest | 17 |
| FR-WEB-03 | M | show legal pages with placeholder texts marked draft | built | Admin/Actions/SetLegalDraft | Web/SiteLegalTest, Admin/CmsLegalDraftTest | 27 |
| FR-WEB-04 | M | let patients book and take calls on the website | built | pages/patient/home.tsx | tests/site/call-journeys.mjs, Booking/BookConsultTest | 41 |
| FR-WEB-05 | M | deliver the patient app for Android AND iOS from the same Flutter ... | **app** | - | - | - |
| FR-WEB-06 | S | work in a low-data mode (smaller images, audio-first) | **half** | Core/Ui/UiPreferences | Web/SitePageBytesTest, tests/site/page-journeys.mjs | 36 |
| FR-WEB-07 | M | follow easy-use design: large text option, plain Bangla, few steps | built | kit/navigation/preferences.tsx | kit/layouts/layouts.browser.test.tsx, Ui/UiPreferencesTest | 11 |
| FR-WEB-08 | M | deliver a SEPARATE doctor app for Android AND iOS (CR-01) (queue, ... | **app** | - | - | - |

## Business rules

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| BR-01 | - | AI listening consent = registration only; no per-call AI prompt ... | built | Calls/Actions/Room/OpenGate | Calls/GateTest, AI/ConsentGateTest | 16 |
| BR-02 | - | AI never prescribes or counsels on its own; anything patient-specific ... | built | AI/Actions/Helper/SendHelperMessage | AI/NothingForThePatientTest, AI/Helper/RefusalTest, AI/Helper/HelperTextsTest | 8 |
| BR-03 | - | A doctor must be registered, approved and in date to be bookable | built | Doctors/Actions/Review/RecomputeBookability | Doctors/RecomputeBookabilityTest, Doctors/Directory/LockedDoctorNotListedTest | 12 |
| BR-04 | - | Prescription needs a diagnosis; drug names in capitals; medicine list ... | built | Prescriptions/Checks/CheckPrescription | Prescriptions/SignPrescriptionTest, Prescriptions/RuleCheckTest, Prescriptions/PrescriptionPageTest | 40 |
| BR-05 | - | Patient may use any pharmacy; consent before a prescription goes to ... | built | Accounts/Actions/Consent/GivePharmacyConsent | Services/PharmacyOrderTest | 13 |
| BR-06 | - | Child (under the own-account age, default 16) only with an identified ... | built | Calls/Actions/Room/OpenGate | Calls/GateTest, Booking/BookConsultTest | 35 |
| BR-07 | - | Recordings kept 5 years then auto-deleted; patient replay 7 days; ... | built | Calls/Actions/Recording/DeleteOldRecording | Calls/DeleteOldRecordingsTest, Calls/WatchTest, Admin/RecordingRequestTest | 21 |
| BR-08 | - | Every price, fee, platform %, shift rate, refund and no-show rule, ... | built | Core/Settings/SettingsService | Core/Settings/SettingCatalogueTest, Perks/StepTermsTest | 29 |
| BR-09 | - | Health data never feeds marketing; no ad pixels in apps or patient ... | built | Core/Http/PagePolicy | Core/Http/SecurityHeadersTest, tests/site/site-journeys.mjs | 18 |
| BR-10 | - | Danger signs always show emergency help first | built | Booking/Actions/Danger/CheckDangerSigns | Booking/Danger/DangerCheckTest, AI/Helper/DangerFirstTest | 40 |
| BR-11 | - | Every money amount in integer whole taka (BDT, no poisha), rounded ... | built | Core/Money/Money | tests/Unit/Core/Money/MoneyTest, Payments/MoneyStoriesTest | 24 |
| BR-12 | - | Dates DD/MM/YYYY, time Asia/Dhaka; digits Latin by default | built | Core/Time/DhakaTime | tests/Unit/Core/Time/DhakaTimeTest, tests/Unit/Core/Time/DateFormatTest, Core/Database/AsksInUtcTest | 22 |
| BR-13 | - | Signed prescriptions are never edited, only amended/cancelled with a ... | built | Prescriptions/Actions/StartChange | Prescriptions/EndPrescriptionTest, Schema/PrescriptionSigningSchemaTest | 35 |
| BR-14 | - | Services only within the coverage area (Bangladesh territory) | built | Admin/Actions/CheckCoverage | Admin/AreasCoverageTest, Booking/BookingRulesTest | 36 |

## Non-functional requirements

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| NFR-01 | - | Security: OWASP ASVS level 2 practices; server-side authorisation on ... | **half** | Core/Http/PagePolicy | RouteCoverageTest, Foundation/SessionRulesTest, Calls/HookTest | 27 |
| NFR-02 | - | Privacy: health data = sensitive (Data Protection Act 2026); purpose ... | built | Core/Audit/AccessLogger, database/data/person-data-map | Core/DataRights/PersonDataMapTest, Accounts/AccessLogPageTest, Services/PartnerSeesOnlyOwnTest | 38 |
| NFR-03 | - | Performance: API p95 under 500 ms and page interactive under 3 s on a ... | **measure** | tests/site/page-journeys.mjs | tests/site/page-journeys.mjs | 35 |
| NFR-04 | - | Calls: call joins in under 5 s; audio holds at 32 kbps; reconnect ... | **measure** | tests/site/call-journeys.mjs | tests/site/call-journeys.mjs | 16 |
| NFR-05 | - | Availability: design for 99.5% (measured only after deployment); ... | **half** | Core/Health/HealthReport | Health/HealthEndpointTest | 17 |
| NFR-06 | - | Devices: Android 10+ phones (API 29) with 3 GB RAM (DR-24; Flutter ... | **measure** | tests/site/site-journeys.mjs | tests/site/site-journeys.mjs | 3 |
| NFR-07 | - | Language: Bangla and English everywhere; Bangla fonts render ... | built | kit/i18n/messages.ts | Ui/TranslationsTest, Prescriptions/PaperContainerTest, Payments/Papers/PdfContainerTest | 17 |
| NFR-08 | - | Accessibility: WCAG 2.2 AA contrast and touch targets 44 px; text ... | built | kit/test/every-look.tsx | kit/layouts/layouts.browser.test.tsx, pages/vault.browser.test.tsx, kit/theme/tokens.test.ts | 33 |
| NFR-09 | - | Audit: audit log and consent log cannot be edited by any role | built | Core/Audit/AuditSealer | Core/Audit/AppendOnlyTest, Core/Audit/AuditSealTest | 15 |
| NFR-10 | - | Scalability: stateless app servers, queues for slow work, storage ... | **measure** | sdlc/0001-health-app-build/spec/01-architecture.md | Booking/Load/BookingLoadTest, Notify/Load/ReminderPeakTest, Payments/Load/SettleLoadTest | 3 |
| NFR-11 | - | Maintainability: layered code, global components reused, tests on ... | built | tests/Architecture/RulesTest | tests/Architecture/RulesTest, tests/Architecture/PolicyScopeTest | 29 |
| NFR-12 | - | Testability: every FR has an automated test or a scripted manual ... | built | scripts/trace-web.py | RouteCoverageTest, Sample/SampleDataTest | 30 |

## Change requests

| Id | Weight | What | State | Where | Proved by | Cases |
|---|---|---|---|---|---|---|
| CR-01 | - | Build iPhone (iOS) versions of BOTH apps now, not later: a Mac and an ... | **app** | - | - | - |
| CR-02 | - | No named medical lead now (Dr. Newton dropped from the project for ... | **rule** | - | - | - |
| CR-03 | - | The doctor app gets the same app lock as the patient app (PIN or ... | **app** | - | - | - |
| CR-04 | - | Invite reward paid only after the friend's first paid purchase, not ... | built | Perks/Actions/PayInvites | Perks/PayInvitesTest | 9 |
| CR-05 | - | Two-step: only patients, family adults, doctors and duty doctors may ... | built | Foundation/Actions/DisableTwoStep | Foundation/TwoStepRoleGuardTest | 7 |
| CR-06 | - | Medicine explainer ships ON (test build) within his D4 limits: ... | built | AI/Actions/Helper/ShowMedicines | AI/Helper/ExplainMedicineTest | 13 |
| CR-07 | - | A patient may withdraw AI listening alone and keep the service; D1 ... | built | Accounts/Actions/Consent/SetAiListening | Accounts/AiListeningTest, AI/TakenBackTest | 21 |
| CR-08 | - | Pass to another doctor: lower fee = difference into the app wallet; ... | built | Payments/Support/PassMoneyDesk | Payments/Dues/PassMoneyTest, Booking/DoctorOut/PassWithMoneyTest | 42 |
| CR-09 | - | Reward tokens across the whole service: value set by admin (default ... | built | Perks/Actions/SaveEarnRule | Perks/EarnRuleOfficeTest, Perks/DiscountPriceTest | 26 |
| CR-10 | - | Video recording is the default for every speciality; admin can change ... | built | Calls/Actions/Rules/SetRecordingRule | Calls/RecordingRuleTest | 2 |
| CR-11 | - | NEW module Health videos: patients watch general health and lifestyle ... | built | Education/Actions/Watch/ReadVideos | Education/PatientVideosContractTest | 19 |
| CR-12 | - | Brand fully from settings (name, colours, logo change everywhere at ... | built | Core/Ui/BrandTheme | Ui/BrandStyleTest, Admin/AppConfigTest | 14 |
| CR-13 | - | Build order: website first, then the patient app, then the doctor app ... | **rule** | - | - | - |
| CR-14 | - | Prescription: timing pictograms (medicine, clock, meal) under each ... | built | Prescriptions/Documents/PrescriptionPage | Prescriptions/PrescriptionPageTest | 13 |
| CR-15 | - | (1) Site map: new Figma page "11 Site Map", organised like the BDG ... | built | kit/navigation/sidebar.tsx | kit/navigation/sidebar.test.tsx | 17 |
| CR-16 | - | Product name is Dorodi and in Bangla দরদী (Joy, chat 13 Dec: "দরদী in ... | built | Core/Ui/BrandTheme | Ui/BrandStyleTest, Notify/BrandInTextsTest | 15 |
| CR-17 | - | Working domain is dorodi.azmion.com until a domain of Dorodi's own is ... | **rule** | - | - | - |
| CR-18 | - | A web session has an absolute lifetime besides its idle limit: staff ... | built | Core/Auth/Contracts/SessionTimeouts | Foundation/SessionRulesTest | 16 |
| CR-19 | - | Some health videos are public: a per-video flag (default off, set by ... | built | Education/Actions/Staff/SwitchWebsite | Education/PublicSwitchTest, Web/SiteVideosTest | 36 |
| CR-20 | - | The home page shows "Get the app" buttons now, each labelled "Coming ... | built | pages/website/home.tsx | Web/StoreAddressTest, Web/SiteHomeTest | 20 |
| CR-21 | - | Blog posts have topics (an admin-managed list in Bangla and English, ... | built | Admin/Actions/SetCmsEntryTopics | Admin/CmsTopicTest, Web/SiteBlogTest | 52 |
| CR-22 | - | Doctors may upload documents as PDF from day one, besides JPG and ... | **half** | Doctors/Actions/Application/UploadCredential | Doctors/Apply/CredentialUploadTest, tests/Unit/Core/Files/PdfHostileFilesTest | 39 |
| CR-23 | - | Documents required before a doctor is approved: BMDC registration, a ... | built | Doctors/Actions/Review/SaveDocumentType | Doctors/Review/DocumentTypesTest, Doctors/Apply/SubmitApplicationTest | 21 |
| CR-24 | - | Duty shift swaps in the system: a doctor asks, operations, the ... | built | Doctors/Actions/Roster/Swap/DecideShiftSwap | Doctors/ShiftSwapTest, Doctors/Journeys/ShiftJourneyTest | 35 |
| CR-25 | - | The 30-day reapply wait and the 180-day wipe of a rejected doctor ... | built | Doctors/Actions/Review/SetApplicationRetention | Doctors/Review/ApplicationRetentionTest, Doctors/Erase/PruneApplicationsTest | 29 |
| CR-26 | - | A doctor's fee request works as an offer with counter-offers (like ... | built | Payments/Actions/Fees/ProposeFee | Payments/Fees/FeeOfferTest, Doctors/Journeys/FeeOfferJourneyTest | 29 |
| CR-27 | - | A departed doctor's name and registration number are kept 5 years ... | built | Doctors/Actions/Review/EraseDoctorApplication | Doctors/Erase/LeftDoctorDataTest | 11 |
| CR-28 | - | Deleting an account takes two steps. The request reaches our staff; ... | built | Accounts/Actions/DataRights/AcceptDeletion, Accounts/Actions/DataRights/RunDeletion | Accounts/DeletionAcceptTest, Accounts/DeletionDueTest, Accounts/KeepAccountTest | 84 |
| CR-29 | - | Sharing a paper from the vault with a doctor does not ask for the PIN ... | built | Vault/Actions/Shares/ShareItemsWithDoctor | Vault/ShareFormTest | 15 |
| CR-30 | - | A PDF report in a patient's vault is kept twice: as page pictures ... | built | Vault/Actions/Uploads/AddOriginalPdf | Vault/OriginalPdfTest | 18 |
| CR-31 | - | The public health videos of CR-19 get a page of their own on the ... | built | Web/Http/Controllers/VideoListController | Web/SiteVideosTest, pages/website/videos.test.tsx | 47 |
| CR-32 | - | A doctor may open their own uploaded PDF document again only for a ... | built | Doctors/Support/OwnDocumentWindow | Doctors/OwnDocumentWindowTest, Doctors/OwnSeatGoesWhileSwapOpenTest | 7 |
| CR-33 | - | When a patient lost their old number, the account moves to the new ... | built | Accounts/Actions/Moves/ApproveSupportNumberMove | Accounts/NumberMoveWaitTest, Accounts/NumberMoveWayBackTest | 34 |
| CR-34 | - | Photos and PDFs for the health records are sent through our own ... | built | Vault/Actions/Uploads/AddUploadPage | Vault/UploadFlowTest, Vault/UploadTooLargeTest | 35 |
| CR-35 | - | Staff never receive the original PDF of a doctor's document. They see ... | built | Doctors/Actions/Review/LinkCredentialFile | Doctors/Review/CredentialViewTest, Doctors/CredentialFileAnswerTest | 18 |
| CR-36 | - | A patient may cancel a booked consult in the last 6 hours before it. ... | built | Booking/Actions/Booking/CancelBooking | Booking/Change/CancelBookingTest | 22 |
| CR-37 | - | A patient who has paid and leaves the instant line gets everything ... | built | Booking/Support/RefundRule | Booking/Queue/LeaveAndPayTest | 11 |
| CR-38 | - | A health video may be up to 2,000 MB (was 500 MB; setting). The ... | built | Education/Jobs/CleanVideoFilesJob | Education/CleanVideoFilesTest, Education/FilmUploadTest | 64 |
| CR-39 | - | Doctors do not advertise in health videos, neither their chamber nor ... | built | Education/Actions/Own/SubmitVideo | Education/SubmitVideoTest | 12 |
| CR-40 | - | No real patients in health videos at the beginning. This is looked at ... | built | Education/Actions/Staff/MarkShownPerson | Education/ShownPersonTest, Education/MarkShownPersonTest | 21 |
| CR-41 | - | Health videos, changes to the accepted spec: the film goes through ... | built | Education/Actions/Upload/TakePiece | Education/FilmUploadTest, Education/FilmCutterTest, Education/CountViewsTest | 75 |
| CR-42 | - | Booking, changes to the accepted spec: the fourteen points CR-12-01 ... | built | Booking/Actions/Booking/MoveBooking | Booking/Change/MoveBookingTest, Booking/Danger/DangerPrivacyTest | 17 |
| CR-43 | - | Dorodi has its own names: dorodi.app is the primary domain, ... | **measure** | - | - | - |
| CR-44 | - | The business details of Dorodi follow its trade licence. Business ... | **measure** | database/data/settings-catalogue | Web/ContactPageTest, Payments/Papers/IssuePaperTest | 28 |

## Notes

- FR-FND-03: The wire is shown on the real server: part 26f
- FR-FND-06: A copy on a second machine does not exist yet (owner)
- FR-FND-09: Rules that come due after 2031 stand in the list "not yet"
- FR-FND-10: Tried with one store only; the move itself belongs to the deploy
- FR-FND-12: The rule on devices sees the app only, not the website
- FR-ACC-12: The PIN of the account stands; the lock of the app on a phone comes with WP-28 and WP-33
- FR-ACC-16: The quick switch between accounts on one phone comes with WP-28
- FR-CALL-03: Not yet seen on a real weak line: part 26c
- FR-CALL-05: On the web: a bell in the open page and an SMS after 30 seconds. A closed app rings with WP-30
- FR-CALL-09: The whole chain with a real recorder on the real server: part 26c
- FR-RX-04: The new list is loaded by a command on the server, not on a page
- FR-VLT-05: Offline on the phone: WP-31
- FR-NTF-01: No push without a phone app: WP-28 to WP-31. Until then SMS, mail and the page
- FR-DPT-08: Shown at 360 px on a PC; a real phone: part 26c, step for Joy
- FR-SVC-02: Shut outside sample mode until the medical lead signs the wording
- FR-SVC-10: What we owe a partner is counted; paying it out is not built (plan-WP-22, 22)
- FR-BNC-03: True because nothing goes out at all; asked again when 14d is built
- FR-WEB-04: The one walk from the sign-up to the receipt in one piece is new: journey J1
- FR-WEB-05: WP-27 to WP-32
- FR-WEB-08: WP-33 to WP-36
- NFR-03: Measured for the public site only. Signed-in pages and the API under load: part 26e
- NFR-04: Time to join measured on a loaded PC; 32 kbps and the way back after a break: part 26c
- NFR-06: All walks run in Chromium only. Firefox and WebKit: part 26b; iPhone: step for Joy
- NFR-10: Three single loads exist, run by hand. The mixed load: part 26e
- NFR-12: This list
- CR-01: WP-27 to WP-36
- CR-02: No named medical lead; the role stays
- CR-03: WP-33
- CR-13: Website first: this package closes it
- CR-15: The site map itself is a page in Figma
- CR-17: Replaced by CR-43
- CR-43: The names point to the server at the release (infra/server/runbooks/release.md)
- CR-44: The real address goes into the settings at the release

## Web screens

| Screen | What | Page |
|---|---|---|
| WB-01 | Home landing | resources/js/pages/website/home.tsx |
| WB-02 | Services | resources/js/pages/website/services.tsx |
| WB-03 | How it works | resources/js/pages/website/cms-page.tsx |
| WB-04 | Doctors (public directory) | resources/js/pages/patient/booking/doctors.tsx |
| WB-05 | Doctor public profile | resources/js/pages/website/doctor.tsx |
| WB-06 | FAQ | resources/js/pages/website/faq.tsx |
| WB-07 | Blog list | resources/js/pages/website/blog.tsx |
| WB-08 | Blog post | resources/js/pages/website/post.tsx |
| WB-09 | Legal page | resources/js/pages/website/legal-page.tsx |
| WB-10 | For doctors | resources/js/pages/website/cms-page.tsx |
| WB-11 | Emergency help page | resources/js/pages/patient/booking/emergency.tsx |
| WB-12 | Partner clinics and hospitals | **missing**: with FR-SVC-05 |
| WB-13 | Contact and complaint (public) | resources/js/pages/website/contact.tsx |
| WB-14 | Sign in / sign up | resources/js/pages/patient/auth/sign-in.tsx |
| WB-15 | Sign-up consent (web) | resources/js/pages/patient/auth/sign-up-consent.tsx |
| WB-16 | Second step (web) | resources/js/pages/patient/auth/second-step.tsx |
| WB-17 | Patient web home | resources/js/pages/patient/home.tsx |
| WB-18 | Book: danger check | resources/js/pages/patient/booking/start.tsx |
| WB-19 | Book: slot, form, consent and pay | resources/js/pages/patient/booking/times.tsx |
| WB-20 | Payment result (web) | resources/js/pages/patient/payments/show.tsx |
| WB-21 | Instant queue (web) | resources/js/pages/patient/instant/wait.tsx |
| WB-22 | My consults and detail (web) | resources/js/pages/patient/booking/list.tsx |
| WB-23 | Browser pre-call check | resources/js/pages/patient/calls/call.tsx |
| WB-24 | Web video call | resources/js/pages/patient/calls/call.tsx |
| WB-25 | Vault (web) | resources/js/pages/patient/vault/index.tsx |
| WB-26 | Prescription (web) | resources/js/pages/patient/prescriptions/show.tsx |
| WB-27 | Account, family and settings (web) | resources/js/pages/patient/account/caregivers.tsx |
| WB-28 | Notifications (web) | resources/js/pages/shared/notices/patient.tsx |
| WB-29 | Not found and maintenance | resources/js/pages/website/error.tsx |
| WB-30 | Health videos (patient web) | resources/js/pages/patient/videos/index.tsx |
| WB-31 | Video page (patient web) | resources/js/pages/patient/videos/show.tsx |
| WB-32 | Pass to a dearer doctor (patient web) | resources/js/pages/patient/booking/new-doctor.tsx |
| DC-01 | Sign in and second step | resources/js/pages/console/auth/second-step.tsx |
| DC-02 | Doctor registration (web) | resources/js/pages/console/application/form.tsx |
| DC-03 | Application status | resources/js/pages/console/application/status.tsx |
| DC-04 | Dashboard and queue | resources/js/pages/console/home.tsx |
| DC-05 | Consult pre-brief | resources/js/pages/console/bookings/parts/ai-part.tsx |
| DC-06 | Live consultation workspace | resources/js/pages/console/calls/call.tsx |
| DC-07 | Service answer dialog | resources/js/kit/call/doctor-part.tsx |
| DC-08 | Post-call workspace and prescription builder | resources/js/pages/console/work/consult.tsx |
| DC-09 | Medicine search and rule panel | resources/js/pages/console/consults/prescription.tsx |
| DC-10 | Sign dialog and A4 preview | resources/js/pages/console/consults/prescription.tsx |
| DC-11 | Amend or cancel prescription | resources/js/pages/console/consults/own-paper.tsx |
| DC-12 | Close without prescription | resources/js/pages/console/consults/prescription.tsx |
| DC-13 | Patient history and emergency access | resources/js/pages/console/emergency/ask.tsx |
| DC-14 | Doctor-reviewed chats | resources/js/pages/console/chats/index.tsx |
| DC-15 | Follow-up reports | resources/js/pages/console/reports/index.tsx |
| DC-16 | Critical value alerts | resources/js/pages/console/critical-alerts/index.tsx |
| DC-17 | Schedule and leave | resources/js/pages/console/schedule/index.tsx |
| DC-18 | My roster | resources/js/pages/console/shifts/index.tsx |
| DC-19 | Shift board (duty supervisor) | resources/js/pages/console/duty/board.tsx |
| DC-20 | Clinical incident entry | resources/js/pages/console/incidents/new.tsx |
| DC-21 | Emergency action on a booked consult | resources/js/pages/admin/bookings/cannot-come.tsx |
| DC-22 | Templates and favourites | resources/js/pages/console/templates/index.tsx |
| DC-23 | Earnings and withdrawal | resources/js/pages/console/earnings/index.tsx |
| DC-24 | Payout statements | resources/js/pages/console/earnings/index.tsx |
| DC-25 | Performance | resources/js/pages/console/performance/index.tsx |
| DC-26 | Credentials | resources/js/pages/console/credentials/index.tsx |
| DC-27 | Recording replay (own consult) | resources/js/pages/console/recordings/show.tsx |
| DC-28 | Referral | resources/js/pages/console/work/parts/refer.tsx |
| DC-29 | Notifications | resources/js/pages/shared/notices/console.tsx |
| DC-30 | Settings | resources/js/pages/admin/settings/security.tsx |
| DC-31 | Phone layout set (360 wide) | resources/js/pages/console/work/consult.tsx |
| DC-32 | Session expired dialog | resources/js/kit/auth/session-timeout-dialog.tsx |
| DC-33 | My videos | resources/js/pages/console/videos/index.tsx |
| DC-34 | Upload or edit a video | resources/js/pages/console/videos/edit.tsx |
| AD-01 | Staff sign in and second step | resources/js/pages/admin/auth/second-step.tsx |
| AD-02 | Session timeout dialog | resources/js/kit/auth/session-timeout-dialog.tsx |
| AD-03 | Role home and role switch | resources/js/pages/admin/home.tsx |
| AD-04 | Admin dashboard | resources/js/pages/admin/home-work.tsx |
| AD-05 | Approver dashboard | resources/js/pages/admin/home-work.tsx |
| AD-06 | Staff notifications | resources/js/pages/shared/notices/admin.tsx |
| AD-07 | Roles and permission sets | resources/js/pages/admin/roles/index.tsx |
| AD-08 | Staff users | resources/js/pages/admin/staff/approvals.tsx |
| AD-09 | Patient accounts lookup | resources/js/pages/admin/accounts/lookup.tsx |
| AD-10 | Doctor applications queue | resources/js/pages/admin/doctor-applications/index.tsx |
| AD-11 | Doctor application review | resources/js/pages/admin/doctor-applications/show.tsx |
| AD-12 | Doctors list and detail | resources/js/pages/admin/doctors/cards/account-card.tsx |
| AD-13 | Specialities and departments | resources/js/pages/admin/doctor-document-types/index.tsx |
| AD-14 | Roster builder | resources/js/pages/admin/roster/index.tsx |
| AD-15 | Bookings and consults | resources/js/pages/admin/bookings/index.tsx |
| AD-16 | Consult detail (operations) | resources/js/pages/admin/consults/show.tsx |
| AD-17 | Instant queue monitor | resources/js/pages/admin/support/index.tsx |
| AD-18 | Support inbox | resources/js/pages/admin/support/parts.tsx |
| AD-19 | Complaints | resources/js/pages/admin/complaints/list.tsx |
| AD-20 | Review moderation | resources/js/pages/admin/reviews/list.tsx |
| AD-21 | Recording requests | resources/js/pages/admin/recording-requests.tsx |
| AD-22 | Recording quality review | resources/js/pages/admin/audit/recordings.tsx |
| AD-23 | Data rights requests | resources/js/pages/admin/data-rights/index.tsx |
| AD-24 | Fraud queue | resources/js/pages/admin/fraud/index.tsx |
| AD-25 | Medicine rule data | resources/js/pages/admin/rule-data/index.tsx |
| AD-26 | Danger-sign list | resources/js/pages/admin/rule-data/index.tsx |
| AD-27 | Critical value ranges | resources/js/pages/admin/rule-data/index.tsx |
| AD-28 | Quality review of sampled consults | resources/js/pages/admin/quality-reviews/index.tsx |
| AD-29 | Clinical incident log | resources/js/pages/admin/incidents/list.tsx |
| AD-30 | Emergency access review | resources/js/pages/admin/emergency-access.tsx |
| AD-31 | AI settings | resources/js/pages/admin/ai/changes.tsx |
| AD-32 | Settings catalogue | resources/js/pages/admin/settings/index.tsx |
| AD-33 | Setting change confirm | resources/js/pages/admin/settings/show.tsx |
| AD-34 | Coverage areas | resources/js/pages/admin/areas/index.tsx |
| AD-35 | Helplines and hospitals | resources/js/pages/admin/rule-data/index.tsx |
| AD-36 | Consent texts and versions | resources/js/pages/admin/consent-texts/edit.tsx |
| AD-37 | Message templates | resources/js/pages/admin/message-texts/index.tsx |
| AD-38 | Brand settings | resources/js/pages/admin/brand/history.tsx |
| AD-39 | CMS pages | resources/js/pages/admin/cms/edit.tsx |
| AD-40 | Blog editor | resources/js/pages/admin/cms/edit.tsx |
| AD-41 | Payments | resources/js/pages/admin/money/payments.tsx |
| AD-42 | Refunds | resources/js/pages/admin/money/refunds.tsx |
| AD-43 | Reconciliation | resources/js/pages/admin/money/differences.tsx |
| AD-44 | Payout batches | resources/js/pages/admin/money/batches.tsx |
| AD-45 | Withdrawal requests | resources/js/pages/admin/money/withdrawals.tsx |
| AD-46 | Ledger, wallet and token ledger | resources/js/pages/admin/money/ledger.tsx |
| AD-47 | Invoices and receipts | resources/js/pages/admin/partners/index.tsx |
| AD-48 | Partners and partner users | resources/js/pages/admin/partners/show.tsx |
| AD-49 | Service orders tracking | resources/js/pages/admin/service-orders/index.tsx |
| AD-50 | Packages and plans | **missing**: with FR-SVC-06 and FR-SVC-07 |
| AD-51 | Insurance claims | **missing**: with FR-SVC-08 |
| AD-52 | Perk tiers, customer types, tokens | resources/js/pages/admin/perks/steps.tsx |
| AD-53 | Coupons and invite rewards | resources/js/pages/admin/reports/show.tsx |
| AD-54 | Bionic links | **missing**: with FR-BNC-01 |
| AD-55 | Reports and exports | resources/js/pages/admin/reports/files.tsx |
| AD-56 | Audit log | resources/js/pages/admin/audit/index.tsx |
| AD-57 | Consent log | resources/js/pages/admin/consent-log.tsx |
| AD-58 | Retention and deletion log | resources/js/pages/admin/deletions/index.tsx |
| AD-59 | System health and backups | **missing**: with FR-FND-07 |
| AD-60 | Sample data status | **missing**: The commands `sample:seed` and `sample:reset` and the seed file do the work; the page only repeats it |
| AD-61 | Message log | resources/js/pages/admin/message-log/index.tsx |
| AD-62 | Partner orders inbox | resources/js/pages/admin/partner/index.tsx |
| AD-63 | Partner order detail | resources/js/pages/admin/partner/parts/medicine.tsx |
| AD-64 | Health worker home | resources/js/pages/admin/hw/index.tsx |
| AD-65 | Assisted booking | resources/js/pages/admin/hw/booking.tsx |
| AD-66 | Assisted consults | resources/js/pages/admin/hw/parts.tsx |
| AD-67 | Video library | resources/js/pages/admin/videos/index.tsx |
| AD-68 | Upload company video | resources/js/pages/admin/videos/show.tsx |
| AD-69 | Video review queue | resources/js/pages/admin/videos/review.tsx |
| AD-70 | Video reports | resources/js/pages/admin/videos/reports.tsx |
| AD-71 | Video topics and settings | resources/js/pages/admin/videos/topics.tsx |
| AD-72 | Token value and earn rules | resources/js/pages/admin/perks/earn-rules.tsx |
| AD-73 | Loyalty discount tiers | resources/js/pages/admin/perks/steps.tsx |
| AD-74 | Recording mode rules | resources/js/pages/admin/recording-rules.tsx |
| AD-75 | Patient dues | resources/js/pages/admin/money/dues.tsx |
| DOC-01 | A4 e-prescription | app/Modules/Prescriptions/Documents/PrescriptionPage.php |
| DOC-02 | Payment receipt | app/Modules/Payments/Actions/Papers/RenderPaper.php |
| DOC-03 | Invoice | app/Modules/Payments/Actions/Papers/RenderPaper.php |
| DOC-04 | Patient data export | app/Modules/Accounts/Support/Export/ExportFile.php |
| DOC-05 | QR verify page | app/Modules/Prescriptions/routes |
| DOC-06 | Doctor payout statement | app/Modules/Payments |
