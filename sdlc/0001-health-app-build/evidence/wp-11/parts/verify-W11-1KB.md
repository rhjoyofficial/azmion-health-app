# W11-1KB verify text (the Doctors skeleton)

## Wording of CR-11-10 (for the lead; not written into spec/03)

"A person who applies as a doctor has a doctor account but no role and no permission key: they can only see, fill in, send and withdraw their own application. The role DOC is given by the approval. From then on the key `doctors.application.submit_own` lets the doctor change their own languages and contact phone at once, and send a new text about themselves or a new photo, which a reviewer must accept first."

The label of the key says "Apply as a doctor, upload documents" today, which is no longer what it opens. Proposed (file of 1K-a, not changed here):
- en: Change own doctor profile (text and photo after a review)
- bn: নিজের ডাক্তার প্রোফাইল বদলানো (লেখা ও ছবি যাচাইয়ের পর)

## Bangla for a native read

### doctors_common
- `doctors_common.list.title`: ডাক্তার = Doctors
- `doctors_common.list.description`: অনুমোদিত, স্থগিত ও চলে যাওয়া ডাক্তারদের তালিকা। = Doctors who are approved, suspended or have left.
- `doctors_common.list.caption`: ডাক্তারদের তালিকা = List of doctors
- `doctors_common.list.empty.title`: কোনো ডাক্তার নেই = No doctors here
- `doctors_common.list.empty.message`: অনুমোদিত হওয়ার পর ডাক্তাররা এখানে আসবেন। ফিল্টার দেওয়া থাকলে তা বদলে দেখুন। = Doctors appear here after approval. If a filter is on, try changing it.
- `doctors_common.column.doctor`: ডাক্তার = Doctor
- `doctors_common.column.bmdc`: বিএমডিসি রেজিস্ট্রেশন নম্বর = BMDC registration number
- `doctors_common.column.specialities`: বিশেষত্ব = Specialities
- `doctors_common.column.status`: অবস্থা = Status
- `doctors_common.column.valid_until`: রেজিস্ট্রেশনের মেয়াদ শেষ = Registration ends
- `doctors_common.filter.status`: অবস্থা = Status
- `doctors_common.filter.speciality`: বিশেষত্ব = Speciality
- `doctors_common.filter.bookable`: বুকিং = Booking
- `doctors_common.filter.bookable.yes`: বুকিং নেওয়া যাবে = Bookable
- `doctors_common.filter.bookable.no`: বুকিং নেওয়া যাবে না = Not bookable
- `doctors_common.filter.expiring`: রেজিস্ট্রেশন = Registration
- `doctors_common.filter.expiring.yes`: মেয়াদ শেষের কাছাকাছি = Ends soon
- `doctors_common.status.draft`: খসড়া, পাঠানো হয়নি = Draft, not sent
- `doctors_common.status.applied`: আবেদন পাঠানো হয়েছে = Application sent
- `doctors_common.status.under_review`: যাচাই চলছে = Under review
- `doctors_common.status.changes_requested`: আরও তথ্য চাওয়া হয়েছে = More information asked
- `doctors_common.status.rejected`: আবেদন গ্রহণ করা হয়নি = Application rejected
- `doctors_common.status.approved`: অনুমোদিত = Approved
- `doctors_common.status.suspended`: স্থগিত = Suspended
- `doctors_common.status.left`: চলে গেছেন = Left
- `doctors_common.mark.hidden`: তালিকায় লুকানো = Hidden from the list
- `doctors_common.mark.bookable`: বুকিং নেওয়া যাবে = Bookable
- `doctors_common.mark.not_bookable`: বুকিং নেওয়া যাবে না = Not bookable
- `doctors_common.mark.renewal_waiting`: নবায়ন যাচাইয়ের অপেক্ষায় = Renewal waiting for review
- `doctors_common.mark.document_missing`: কাগজ বাকি আছে = A document is missing
- `doctors_common.valid_until.none`: যাচাই করা রেজিস্ট্রেশন নেই = No verified registration
- `doctors_common.show.back`: ডাক্তারের তালিকায় ফিরুন = Back to the doctors list
- `doctors_common.show.facts`: ডাক্তারের তথ্য = About the doctor
- `doctors_common.show.approved`: অনুমোদন = Approved
- `doctors_common.show.approved.by`: {date}, অনুমোদন করেছেন {name} = {date} by {name}
- `doctors_common.show.tabs`: ডাক্তারের তথ্যের ভাগ = Sections of the doctor page
- `doctors_common.show.tabs.none`: আপনার দায়িত্বে এই ডাক্তারের কোনো ভাগ খোলা নেই। = No section of this doctor is open to your role.
- `doctors_common.tab.profile`: প্রোফাইল = Profile
- `doctors_common.tab.credentials`: সনদ = Credentials
- `doctors_common.tab.schedule`: সাপ্তাহিক সময়সূচি = Weekly schedule
- `doctors_common.tab.fees`: পরামর্শ ফি = Consultation fees
- `doctors_common.tab.duty`: ডিউটি = Duty
- `doctors_common.tab.history`: ইতিহাস = History
- `doctors_common.problem.own_record`: এটি আপনার নিজের তথ্য, তাই অন্য একজনকে সিদ্ধান্ত দিতে হবে। = This is your own record, so another person must decide.
- `doctors_common.problem.reason_required`: কাগজটির সিদ্ধান্ত হয়ে গেছে। কেন খুলছেন তা লিখুন। = This document is already decided. Write why you are opening it.

### doctors
- `doctors.application.title`: ডাক্তার নিবন্ধনের আবেদন = Doctor application

### doctors_admin
- `doctors_admin.applications.title`: ডাক্তার নিবন্ধনের আবেদন = Doctor applications

### fees
- `fees.title`: পরামর্শ ফি = Consultation fees

### schedule
- `schedule.title`: সাপ্তাহিক সময়সূচি = Weekly schedule

### roster
- `roster.title`: ডিউটি রোস্টার = Duty roster

### roster_swaps
- `roster_swaps.title`: শিফট বদলের অনুরোধ = Shift swap requests

### nav and admin_nav (new keys)
- `admin_nav.doctor_applications`: ডাক্তারদের আবেদন = Doctor applications
- `admin_nav.duty_roster`: ডিউটি রোস্টার = Duty roster
- `admin_nav.specialities_fees`: বিশেষত্ব ও ফি = Specialities and fees
- `nav.console.application`: আমার আবেদন = My application
- `nav.console.shifts`: আমার শিফট = My shifts
- `nav.console.credentials`: আমার সনদ = Credentials

### The onboarding text (`doctor_onboarding`, version 1, sample text with the legal draft mark)
See `database/seeders/Accounts/ConsentDocumentSeeder.php`; bn title "ডাক্তারদের জন্য শর্ত".

## Runs
Red runs with all code of the piece taken out of the tree (wp08-scratch/out):
- `W11-1KB-red-a.txt` pairs 1 to 3: 111 failed, 174 passed. `W11-1KB-red-b.txt` pairs 4 to 6: 75 failed, 51 passed. Web shell: the suite fails, the pages do not exist.
- Passing already in the red run, so no proof of new code: the cases of DoctorDoorsTest (a guard) and SampleResetKeepsAuthorsTest (its number had to move with the new cross check).
Green runs with the code:
- `W11-1KB-dry2.txt` settings, sample, architecture, words, routes: 239 passed.
- `W11-1KB-run3.txt` 150 of 151, the one failure was a fixture fault; `W11-1KB-green2.txt` 129 passed with it repaired, Larastan 0; `W11-1KB-green3.txt` 71 passed after two datasets became plain words.
- `W11-1KB-web3.txt` shell 12 passed, lint 0, types 0.
On the pushed commit 7be3c486:
- `W11-1KB-neigh.txt` 29 neighbour files: 1733 passed.
On the joined branch (wp/11-join2):
- red: `j12.txt`, 39 failed, 3057 passed.
- green on b69803fd: `W11-1KB-join.txt`, 821 passed (Doctors, Architecture, RecoveryCodeNoticeKept, DoctorsSchema, Wp11Schema, neighbours of the factories).
- `W11-1KB-join-web.txt`: 437 passed in 21 files, lint 0, types 0. `W11-1KB-join-stan.txt`: Larastan 0.
- Not run: the whole PHP suite and test:browser on b69803fd.
