# W11-R3 recovery (branch wp/11-r3-recovery, worktree healthcare-app-wp10-e1)
- 00:37 Reading done, nothing written yet. Design: Support/RecoveryPairRule + Enums/RecoveryStep, Actions/Review/ChangeDoctorPhone + ResetDoctorSecondStep, Http DoctorAccountController, Support/Review/AccountCard, account-card.tsx.
- Next: write failing tests (ChangeDoctorPhoneTest, RecoveryPairTest, Wp11RecoveryRaceTest, account-card unit + browser), run red after queue-go, commit alone, push.
- 00:47 Tests written (uncommitted). Code is written in wp08-scratch/w11r3-code (same paths as apps/server), copied in only after the red run is committed.
- 00:49 queue-go is there; red runs started: out/W11-R3-red-{php,race,unit,browser}.txt. Then commit tests, then python wp08-scratch/w11r3_apply.py puts the code in.
- 01:06 Lead: security.doctor_recovery_paired goes at the end of SECURITY in NotificationTemplateSeeder (in w11r3_apply.py now). Red runs still wait for a slot.
- 01:08 First PHP red run died at load (enum in datasets): datasets are strings now, second red run = out/W11-R3-red2-{php,race}.txt
- 01:19 unit red 10/10, browser red 8/8 (right reason). Waiting: red2 php + race, format of tests (out/W11-R3-fmt-tests.txt).
- 01:28 red2 php: 50 failed, 21 passed (right reasons).
- 01:28 race red2: 18 failed of 18 (class not found). Waiting only for format of the tests, then test commit.
- 01:35 TESTS COMMITTED ALONE + pushed: ce054a41. Next: w11r3_apply.py (once), pint, vp fmt, larastan, types, commit code.
- apply.py was run at 01:36 (do not run again)
- 01:40 code in worktree (uncommitted), pint+vp fmt clean; running green1-own/race/unit/browser + stan (out/W11-R3-*). Then commit code.
- 01:47 browser 8/8 + types clean, screenshots looked at (fine). Waiting on php/race/unit/stan.
- 01:58 green1: race 18/18, unit 167, browser 8, stan OK, types OK; own 66 passed 5 failed (4 look like test faults -> lead.patch; checking).
- 02:03 LEAD SAID STOP AT A SAFE POINT. Code committed and pushed: a421b09e. Uncommitted: three test files = exactly W11-R3-lead.patch, applied only while the queued runs read them, taken back afterwards.
  Open runs: green2-doctors (doctors dir), green2-arch, green2-shared (out/W11-R3-*.txt). Next: read them, git apply -R the patch, report.
- 02:10 lead's repair: window = max(setting, ResetSecondStep::ENROL_WINDOW_HOURS). New RecoveryWindowTest.php written; red is seen in green2-doctors, THEN edit RecoveryPairRule::isPaired
- 02:16 green2-doctors: 1624 passed, 6 failed = only RecoveryWindowTest (red as wanted, before the repair). Repair committed + pushed: b71e9b6f. Open run: w11r3_chain.sh (green2-own, -shared, -arch). Then: git apply -R W11-R3-lead.patch in the worktree, report.
- 02:17 green2-own 73 passed (repair + patch + races). Patch taken out, tree clean, pushed b71e9b6f. Still running: green2-shared, then green2-arch (out/W11-R3-*). Next: read them, report.
- 02:25 END STATE. Head b71e9b6f pushed, tree clean, no open runs.
  green2-shared: 397 passed, 1 failed (SecurityNoticesTest: security.doctor_approved, repaired by 72d4a1b0 on wp/11b-doctors-accounts).
  green2-arch: 79 passed, 1 failed = MY DEFECT: RecoveryPairRule.php:126 names 'audit_logs' (RulesTest:99). Repair is W11-R3-arch.patch, NOT RUN.
  Next: 1) git apply W11-R3-arch.patch + commit; 2) git apply W11-R3-lead.patch + commit (test hunks); 3) join wp/11b-doctors-accounts; 4) run tests/Architecture, tests/Feature/Doctors/Review, Wp11RecoveryRaceTest, SettingsReadInCodeTest, SecurityNoticesTest, Larastan.
