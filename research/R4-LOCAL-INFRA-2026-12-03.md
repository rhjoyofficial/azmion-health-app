# R4. Local infrastructure for a consumer health app in Bangladesh

Research date: 3 Dec 2026. Read-only, public sources only. No sign-ups, nobody contacted.

## How to read the tags

- **CHECKED** = I opened the provider's or regulator's own page (or own PDF) today and read the fact there.
- **UNCHECKED (press read)** = I opened and read a reputable press, law-firm or Big-4 page, but not the official source.
- **UNCHECKED (snippet)** = seen only in a search result summary; the page itself was not opened or refused my fetcher.
- **ANALYSIS** = my reading of what the facts mean. Not a fact. Needs a lawyer or accountant.

Pages that refused automated reading today (HTTP 403 or DNS failure), so nothing on them is CHECKED: bkash.com (all pages), nagad.com.bd, city.bank, bmdc.org.bd, verify.bmdc.org.bd, porichoy.gov.bd (did not resolve), bdccl.portal.gov.bd (did not resolve).

Currency: all prices in BDT. Where a source prices in USD I convert at **ASSUMPTION: USD 1 = BDT 123** (rate not checked today).

---

## 1. Payments

### 1.1 Comparison table

| Provider | Type / licence | Published merchant fee | Settlement | Refund | Recurring | In-app flow | Tag |
|---|---|---|---|---|---|---|---|
| bKash PGW (direct) | MFS | Not published. bKash terms say the fee is "based on the understanding between the merchant and bKash". Third-party blogs say 1.5 to 2%. | Not published (blogs: T+1 to T+2) | API: full or partial, up to 10 partial refunds, within 60 days | Agreement saves the wallet but customer still enters PIN each time. FAQ names "Direct Charge" (auto deduction after consent) and "Linked Apps" (no PIN or OTP). No public API page for either. | Redirect to bKash-hosted page (webview). No native SDK in the public docs. | Docs CHECKED, fees UNCHECKED (snippet) |
| Nagad (direct) | MFS | Not found on any official page | Not found | Refund call exists in community libraries only | Not found | Redirect flow per community libraries | UNCHECKED (snippet) |
| Rocket / DBBL IPG | Bank | Not published | Not published | Not published | Not published | DBBL gateway page lists Nexus, Visa, Mastercard. Rocket is not named on that page. | CHECKED (gateway page), rest unknown |
| SSLCommerz | PSO (on Bangladesh Bank list) | Basic plan: BDT 25,500 one-time, non-refundable. 2.5% cards and MFS, 3.5% Amex. | Not stated on site | Refund API (initiate + status). Server IP must be registered. | Not in developer docs | Docs show Android, iOS, Flutter, Kotlin, React logos; hosted checkout | CHECKED |
| aamarPay | PSO (Soft Tech Innovation Ltd on BB list) | Cards 1.85% to 2.75%, bKash/Nagad 1.75% to 2.20% depending on plan. Setup fee "call for price". | Not stated on site (third parties: T+1 to twice weekly) | Not stated | Not stated | Not stated | CHECKED (pricing page) |
| shurjoPay | PSO (ShurjoMukhi Ltd on BB list) | Not published | Merchant can withdraw once a week | Case by case after verification | Not mentioned | Android SDK listed; says Android/iOS apps supported | CHECKED |
| PortWallet (now PortPos) | PSO (Portonics Ltd on BB list) | Cards 2.50%, Amex 3.50%, MFS and net banking 2.20%, plus BDT 1 per successful transaction. No signup or monthly fee. +1% on international cards. | Not stated | Not stated | "Recurring Subscriptions & Invoicing" listed as a feature | APIs + payment links | CHECKED |
| EBL SKYPAY | Bank card gateway (MPGS + Cybersource) | Not published (schedule of charges) | T+1 working day | Not stated | Not stated | Not stated | CHECKED |
| City Bank e-commerce | Bank card gateway (Compass Plus, per Finextra) | Not published | Not found | Not found | Not found | Not found | UNCHECKED (snippet) |

Sources:
- bKash developer docs index: https://developer.bka.sh/llms.txt CHECKED
- bKash refund API (10 partial refunds, 60 days, no duplicate refund within 10 minutes, required fields paymentId, trxId, refundAmount, sku, reason): https://developer.bka.sh/docs/refund.md CHECKED
- bKash tokenized with agreement (wallet number + OTP once, PIN on every later payment): https://developer.bka.sh/docs/tokenized-with-agreement.md CHECKED
- bKash FAQ (60-day refund, Direct Charge, Linked Apps, Dynamic Charging, M2M, B2B payout): https://developer.bka.sh/docs/faq.md CHECKED
- bKash webhook/IPN (Amazon SNS message format, signed, successful payments only, listener URL given to bKash during onboarding): https://developer.bka.sh/page/instant-payment-notification.md CHECKED
- bKash PGW terms (fee by agreement): https://www.bkash.com/page/tokenized_checkout UNCHECKED (snippet, page returns 403)
- bKash subscription payment terms (fixed amount, cycle, start and end date, SMS before each debit, retries per merchant agreement): https://www.bkash.com/page/subscription-payment-terms-conditions UNCHECKED (snippet, page returns 403)
- Spotify auto-renewal through bKash, proof that a merchant recurring product is live: https://www.tbsnews.net/tech/you-can-now-get-spotify-premium-using-bkash-1390126 UNCHECKED (snippet)
- SSLCommerz pricing: https://sslcommerz.com/pricing/ CHECKED
- SSLCommerz onboarding documents: https://sslcommerz.com/onboarding-requirements/ CHECKED
- SSLCommerz developer docs v4 (refund API, IPN, EMI; no tokenization, recurring, split or payout): https://developer.sslcommerz.com/doc/v4/ CHECKED
- aamarPay pricing and documents: https://aamarpay.com/pricing CHECKED
- shurjoPay: https://shurjopay.com.bd/ CHECKED
- PortPos: https://portpos.com/business CHECKED
- EBL SKYPAY: https://ebl.com.bd/retail-ecommerce/ebl-skypay CHECKED
- DBBL internet payment gateway: https://www.dutchbanglabank.com/electronic-banking/ipg-sevices.html CHECKED
- City Bank gateway on Compass Plus: https://www.finextra.com/pressarticle/103230/city-bank-revamps-e-commerce-acquiring-business-with-compass-plus-technologies UNCHECKED (snippet)

### 1.2 Onboarding documents

- **SSLCommerz, private limited company**: MOA/AOA, VAT (BIN), CBR, RCBFI, certificate of incorporation, trade licence, MEF (merchant enrolment form), TIN, DBID. Proprietorship: TIN, MEF, trade licence, VAT, DBID. CHECKED https://sslcommerz.com/onboarding-requirements/
- **aamarPay**: trade licence, TIN, VAT registration if applicable, NID, one photo, partnership deed or incorporation papers, plus domain name and hosting IP, and a signed bank sub-merchant registration form. CHECKED https://aamarpay.com/pricing
- **shurjoPay**: application form, terms acceptance form, trade licence, sub-merchant agreement on BDT 300 stamp paper, two photos, TIN or VAT certificate, NID, business bank account. CHECKED https://shurjopay.com.bd/
- **EBL SKYPAY**: trade licence, TIN, BIN/VAT certificate, utility bill, DBID certificate, photo ID and photo of directors, MOA, certificate of incorporation, board resolution. EBL may decline at its discretion. CHECKED https://ebl.com.bd/retail-ecommerce/ebl-skypay
- Note: DBID (Digital Business ID) appears on both the SSLCommerz and EBL lists. Plan for it early.

### 1.3 Bangladesh Bank rules that matter for a marketplace (collect for doctors, labs, pharmacies, pay out later)

Facts:
- Bangladesh Bank licenses two kinds of non-bank payment firms. PSO = operates a settlement system; payment gateways and payment aggregators are the examples given. PSP = provides payment services directly to customers; e-wallets are the example. The page lists 12 PSOs (including Sslcommerz Limited, ShurjoMukhi Ltd, Portonics Limited, Soft Tech Innovation Limited) and 9 PSPs. CHECKED https://www.bb.org.bd/en/index.php/financialactivity/paysystems
- Draft "PSO Regulation, 2025" dated 4 Nov 2025 (Bangladesh Bank PDF, read in full for sections 1 to 4 and 6). CHECKED https://www.bb.org.bd/aboutus/draftguinotification/guideline/PSO_Regulation.pdf
  - Section 4: under section 4(2) of the Payment and Settlement Systems Act 2024, "no person, institution, or company shall operate a payment system or provide any payment services without obtaining a license from Bangladesh Bank".
  - Para 10: a PSO "may receive/collect funds and/or sales proceeds on behalf of the merchants and hold the funds for an agreed-upon time before settlement".
  - Para 11: merchant settlement period should not exceed 5 business days unless the money is in escrow as directed by Bangladesh Bank.
  - Para 12: cash settlement with merchants is not allowed; pay to the merchant's bank account or e-wallet.
  - Para 6 to 7: KYC on every merchant and a written agreement with each (settlement, refund, chargeback, disputes).
  - Para 51(d): a company holding a PSO licence may not provide any other service.
  - Para 52: application fee BDT 50,000; licence fee BDT 500,000.
  - Para 114: minimum capital fund BDT 1 crore for digital merchant acquiring, BDT 2 crore for digital plus physical. Para 116: plus ongoing capital of 0.3% of average monthly transaction volume.
  - Para 128 to 133: the Trust and Settlement Account must cover gross merchant liabilities at every day end; shortfall penalties fall on directors and the CEO personally.
  - Para 126: a PSO may hold back part of a merchant's money in line with that merchant's chargeback trend; other undue delay is prohibited.
- Status of that regulation: still a draft as far as I could find. No final version or gazette located. UNCHECKED (snippet) https://today.thefinancialexpress.com.bd/print/bb-issues-draft-regulation-for-payment-system-operators-1762540075
- Merchant Acquiring and Escrow Service Policy 2023: acquirers must keep merchant NID, TIN, trade licence and BIN; online marketplaces' monthly transaction growth is capped at 25%; a refund after customer cancellation must be made within 3 days; BB may suspend or revoke the licence of a PSO, PSP or MFS that ignores it. UNCHECKED (press read) https://www.tbsnews.net/node/707838
- Bangla QR: from 1 Oct 2026 banks, MFS, PSPs and PSOs must settle Bangla QR payments to merchants immediately. UNCHECKED (press read) https://thefinancialexpress.com.bd/economy/bb-mandates-immediate-settlement-of-bangla-qr-payments-from-oct-1

ANALYSIS (lawyer must confirm):
- If the app company takes patients' money into its own bank account and later pays doctors, labs and pharmacies, it is doing what the draft calls merchant acquiring / payment aggregation. Read literally, that needs a PSO licence, and a PSO may do nothing else (para 51(d)), so the health app itself could not hold it.
- Two models avoid that. (a) **Merchant of record**: the platform is the seller of the consultation, test or medicine order, and doctors, labs and pharmacies are its suppliers, paid by normal supplier payment. This changes VAT and liability (see section 6). (b) **Licensed PSO does the holding and the split**: each doctor, lab and pharmacy is onboarded as a merchant or sub-merchant of the PSO, and the PSO settles each party directly so the platform only receives its commission.
- Model (b) means KYC documents for every doctor (NID, TIN, bank account at minimum). That is a product and onboarding cost, not just a legal one.

### 1.4 Is splitting one payment between several parties supported?

- No gateway publishes a split-payment or sub-merchant settlement API in its public developer documentation. Checked absent in bKash docs index and SSLCommerz v3.5 and v4 docs. CHECKED https://developer.bka.sh/llms.txt and https://developer.sslcommerz.com/doc/v4/
- SSLCommerz marketing copy says merchants can "split payments, make vendor payouts, manage marketplace money flow" through APIs. No technical page found. UNCHECKED (snippet) https://sslcommerz.com/?p=6807
- bKash FAQ names M2M (merchant to merchant) payments and B2B payout as products, both by commercial arrangement. CHECKED https://developer.bka.sh/docs/faq.md
- Conclusion: treat split settlement as a **commercial negotiation item**, not an off-the-shelf feature. Ask SSLCommerz, PortPos, aamarPay and shurjoPay in writing whether they settle directly to sub-merchants.

### 1.5 Recurring / subscription billing

- bKash: a subscription product exists (customer consents once to a fixed amount and cycle; SMS before each debit). Enabled per merchant, not self-serve in the public API docs. UNCHECKED (snippet) for the terms page; CHECKED that the FAQ names Direct Charge.
- PortPos lists recurring subscriptions. CHECKED https://portpos.com/business
- Card recurring through SSLCommerz, aamarPay, EBL, City: not documented publicly. Unknown.
- Design consequence: do not make auto-renewing subscriptions a launch dependency. Plan prepaid packages (pay for 1, 3, 6 months) with a reminder, and add auto-debit when a provider confirms it in writing.

### 1.6 In-app flow

- All local gateways are redirect or hosted-page flows; in a mobile app that is a webview or the gateway's SDK wrapper. bKash docs describe redirect to a bKash URL with a callback. CHECKED https://developer.bka.sh/docs/tokenized-with-agreement.md
- Apple and Google generally let apps take external payment for real-world services (a consultation, a lab test, physical medicine), so the store commission should not apply. I did not read the store policy pages today. UNCHECKED https://developer.apple.com/app-store/review/guidelines/#payments

---

## 2. SMS OTP

### 2.1 Local bulk SMS prices

| Provider | Non-masking (numeric sender) | Masking (brand name sender) | Notes | Tag |
|---|---|---|---|---|
| Alpha SMS (sms.bd) | BDT 0.31 to 0.40 | BDT 0.55 to 0.64 | Price falls with recharge size; minimum recharge BDT 1,500 to 90,000; validity 6 to 12 months | CHECKED https://sms.bd/Pricing |
| BulkSMSBD | BDT 0.28 to 0.35 | BDT 0.48 to 0.55 | Masking: minimum BDT 3,000 purchase + BDT 500 masking fee, approval 3 to 5 working days. MNP dipping charge included only on non-masking. Vendor claims OTP delivery "within 2s". | CHECKED https://bulksmsbd.com/ |
| SSL Wireless, MiMSMS | Not found | Not found | No public price page reached | not verified |
| Twilio (international route) | about BDT 73 per segment (USD 0.5962) | same | Roughly 200 times a local aggregator | UNCHECKED (snippet) https://www.twilio.com/en-us/sms/pricing/bd |

Bangla text uses Unicode, so one OTP message in Bangla holds far fewer characters per segment than English. Keep the OTP message in English and under 160 characters to pay for one segment. (General GSM fact, not checked on a local page.)

### 2.2 BTRC rules

- Sender ID (masking) must be registered with the operators. Twilio's country guideline: registration required for Grameenphone, Robi/Axiata and Teletalk; unregistered sender IDs blocked on those networks since 8 Sep 2025; international pre-registration takes 3 weeks; two-way SMS not supported; number portability exists. CHECKED https://www.twilio.com/en-us/guidelines/bd/sms
- Local masking approval: 3 to 5 working days (BulkSMSBD, CHECKED) or 6 to 7 business days with NID, trade licence and a letterhead application (Alpha SMS, UNCHECKED (snippet) https://sms.net.bd/Masking_SMS).
- BTRC price band reported 14 Feb 2021: operators to aggregators BDT 0.19 to 0.23, aggregators to clients BDT 0.30 to 0.34, excluding VAT. UNCHECKED (press read) https://samenacouncil.org/samena_daily_news?news=83169 . BulkSMSBD's volume price of BDT 0.28 is below that band, so the band's current status is unverified.
- Aggregator licence risk: BTRC cancelled 41 A2P SMS aggregator licences in Jan 2025 and 22 more enlistment certificates in Mar 2026. UNCHECKED (snippet) https://today.thefinancialexpress.com.bd/print/btrc-cancels-41-a2p-sms-aggregators-licences-1738173758 and https://meatechwatch.com/2026/03/03/btrc-cancels-certificates-of-22-a2p-sms-service-providers-over-noncompliance/ . Before signing, check the vendor on BTRC's current list, and keep a second vendor wired in.
- I did not reach any BTRC page directly. No BTRC fact here is CHECKED.

### 2.3 Delivery reliability

- No provider publishes a measured delivery rate. Vendor claims only.
- Twilio's status history shows repeated delivery-delay incidents for Grameenphone, Robi, Banglalink and Teletalk (2024 to 2026). UNCHECKED (snippet) https://status.twilio.com/
- MNP (number portability) users have historically missed OTPs. UNCHECKED (snippet) https://en.banglatribune.com/tech-and-gadget/news/27211/Mobile-phone-users-facing-trouble-on-OTP-SMS
- Design consequence: two SMS vendors with automatic failover, a resend timer, a second channel (WhatsApp or voice), and per-operator delivery monitoring from day one.

### 2.4 Alternatives

- **WhatsApp authentication templates.** Meta's pricing doc: charged per delivered message; Bangladesh became a standalone market on 1 Oct 2026, its utility and authentication rates decreased, and an authentication-international rate was added. CHECKED https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing.md
  - Rates from a Meta partner's changelog: authentication USD 0.0037 (about BDT 0.46), down from USD 0.0113; authentication-international USD 0.096 (about BDT 11.8). UNCHECKED (press read; partner page, not Meta's rate card) https://partner-docs.gupshup.io/changelog/october-2026
  - The international rate applies to businesses based outside Bangladesh that send authentication messages into it. A Bangladesh-registered WhatsApp business should pay the domestic rate, plus the BSP's own markup. Register the WhatsApp Business account to the Bangladeshi entity.
- **Voice OTP.** No Bangladesh price verified. Twilio Verify adds USD 0.05 per successful voice verification on top of the call cost (about USD 0.06 per minute to BD mobiles per a reseller page). UNCHECKED (snippet) https://www.twilio.com/en-us/user-authentication-identity/pricing/verify
- **Missed-call / flash-call verification.** No Bangladesh price or local provider verified.

---

## 3. Identity

### 3.1 Porichoy (NID verification API)

- porichoy.gov.bd did not resolve from my fetcher today. Nothing about Porichoy is CHECKED.
- The Election Commission terminated its contract with the Bangladesh Computer Council (the body behind Porichoy) and cut the API connection, announced 22 Dec 2024, citing NID data being passed to third parties and unpaid fees. 183 government and private institutions were using EC NID verification at that time. UNCHECKED (press read) https://thefinancialexpress.com.bd/home/ec-cancels-deal-with-bcc-for-nid-data-verification-service
- EC direction since then: firms submit details and receive "matched / unmatched" instead of the citizen's data. UNCHECKED (snippet) https://unb.com.bd/news/tag/58199
- Cost per check: not verified. Historic figures only: EC schedule of 2015 = BDT 2 per verification plus BDT 5 lakh registration and BDT 1 lakh annual charge (UNCHECKED (snippet) https://bdnews24.com/bangladesh/nid-renewal-replacement-to-cost-from-september); a 2022 proposal of BDT 5 per Porichoy check (UNCHECKED (snippet) https://www.biometricupdate.com/202205/bangladesh-government-considers-user-fee-for-digital-id-verification-service).
- Who can use it and what it returns today: not verified. Do not design a flow that depends on receiving the NID photo or address back.
- Design consequence: make NID verification a pluggable step. Launch with phone OTP for patients, and reserve NID checks for doctors and for high-risk actions. Confirm the current route (EC direct agreement, or a licensed reseller) by a written enquiry later.

### 3.2 BMDC doctor registration lookup

- Public search: yes, at verify.bmdc.org.bd (the older bmdc.org.bd "view doctor" page points there). The lookup is captcha protected. UNCHECKED (snippet) https://www.bmdc.org.bd/view-doctor . Both BMDC hosts returned 403 to my fetcher.
- API: none found. BMDC lists a verification email, verification@bmdc.org.bd. UNCHECKED (snippet)
- How other platforms do it: they state that doctors are "BMDC certified" and that they "verify relevant information before the doctor can consult any patient" (DocTime), without publishing the process. UNCHECKED (snippet) https://app.doctime.com.bd
- BMDC issued telemedicine guidelines in 2020 allowing only registered practitioners to consult. I could not open the text. UNCHECKED (snippet) https://pmc.ncbi.nlm.nih.gov/articles/PMC10518689
- Design consequence: doctor onboarding is a **manual back-office workflow**: doctor uploads the BMDC certificate and NID, a staff member looks the number up on the BMDC site, records the result, the date and the checker, and re-checks on a schedule. Budget staff time per doctor. Do not scrape past the captcha.

---

## 4. Hosting

### 4.1 Options

| Option | What it is | Managed PostgreSQL | S3-compatible storage | Price published | Tag |
|---|---|---|---|---|---|
| National Data Center, BDCCL, Kaliakoir | State-owned, Uptime Tier IV, 99.995% claimed | Not verified | Not verified | No | UNCHECKED (snippet) https://bdccl.portal.gov.bd/ |
| Meghna Cloud (BDCCL + Gennext JV) | Cloud in the same campus, open to government and private | Not verified | Not verified | No | UNCHECKED (snippet) https://www.thedailystar.net/node/3544496 |
| Oracle Dedicated Region at BDCCL | Government sovereign cloud; contract reportedly bars selling it to private companies | n/a | n/a | n/a | UNCHECKED (snippet) https://www.tbsnews.net/node/1283431 |
| Brilliant Cloud (InterCloud Ltd) | Local public cloud: VM instances, S3 object storage, backup, colocation, GPU | Not listed | Yes, S3 listed | No | CHECKED https://intercloud.com.bd/ |
| Axentec Cloud (Robi affiliate), Banglalink bCloud | Local telco clouds | Not verified | Not verified | No | UNCHECKED (snippet) https://www.tbsnews.net/bangladesh/axentec-launches-first-local-tier-4-cloud-1172996 |
| Cloudisy | Managed PostgreSQL for Bangladesh, BDT billing, **private beta** | Yes (beta) | Not verified | No | UNCHECKED (snippet) https://cloudisy-home.pages.dev/ |
| AWS | No Local Zone in Bangladesh, none announced. Local Zones exist in Kolkata and Delhi (CHECKED). Nearest full regions are Mumbai, Hyderabad and Singapore (region list not read today, UNCHECKED). | Yes (RDS) | Yes (S3) | Yes | CHECKED for Local Zones only https://aws.amazon.com/about-aws/global-infrastructure/localzones/locations/ |
| Google Cloud, Azure | No Bangladesh region (Mumbai, Delhi, Pune, Chennai, Singapore are nearest) | Yes | Yes | Yes | UNCHECKED (not read today) https://cloud.google.com/about/locations and https://azure.microsoft.com/explore/global-infrastructure/geographies |
| Cloudflare edge | Data centres listed in Dhaka and Chittagong | n/a | n/a (R2 is global) | Yes | CHECKED https://www.cloudflare.com/network/ |

Finding: I could not verify a **generally available managed PostgreSQL service inside Bangladesh**. Hosting patient data in-country today most likely means self-managed PostgreSQL on local VMs (with your own backups, failover and patching) plus local S3-compatible storage.

### 4.2 Latency (server to server, third-party measurement)

- Dhaka to Singapore: about 48 ms average round trip (47.3 to 51.0 ms over 19 Nov to 3 Dec 2026). CHECKED on the measurement site https://wondernetwork.com/pings/Dhaka/Singapore
- Dhaka to Mumbai: about 41 ms average, 38.8 ms minimum, one spike to 67 ms. CHECKED on the measurement site https://wondernetwork.com/pings/Dhaka/Mumbai
- These are data-centre pings. A patient on mobile data adds the last mile on top. Submarine cable faults have pushed Singapore latency up about 25% in the past. UNCHECKED (snippet) https://pulse.internetsociety.org/blog/bangladesh-coping-with-submarine-cable-outage-thanks-to-indian-terrestrial-cables-local-content-caches
- Reading: both regions are fast enough for an app API. Latency alone does not force local hosting. Video consultation media should go through a provider with a nearby media edge regardless of where the database sits.

### 4.3 Law on keeping health data in the country

- Personal Data Protection Ordinance 2025: gazetted 6 Nov 2025 as Ordinance No. 61 of 2025; an 18-month compliance window puts enforcement around May 2027; fines 1 to 2% of annual turnover, 2 to 5% for "significant" data fiduciaries. UNCHECKED (press read; law-firm page) https://bd-scl.com/insights/personal-data-protection-ordinance-2025-compliance.html
- Data classes: public, internal, confidential, restricted. Health data is named under sensitive data and under the **confidential** class. In the version approved in Oct 2025, confidential and restricted data "must be stored within Bangladesh's jurisdiction". UNCHECKED (press read; law-firm page dated 16 Oct 2025) https://mahbub-law.com/key-highlights-of-the-personal-data-protection-ordinance-2025-for-businesses
- Amendment: Personal Data Protection (Amendment) Ordinance 2026, No. 23 of 2026, promulgated 5 Feb 2026, changes the data residency rule. UNCHECKED (press read) https://digitalpolicyalert.org/event/38601-president-implemented-personal-data-protection-amendment-ordinance-2026-ordinance-no-23-of-2026
- What the amendment did, per The Daily Star (9 Jan 2026): most local-storage duties dropped; at least one synchronised real-time copy inside Bangladesh is now required only for **restricted** personal data and for Critical Information Infrastructure data; jail terms removed, fines remain. The article says the restricted class includes "certain health or security information". UNCHECKED (press read) https://www.thedailystar.net/news/govt-eases-data-localisation-rules-4076666
- Government's own framing (Oct 2025): no blanket localisation; restricted data described as NID, biometric records, voter rolls, date of birth, core banking identifiers. UNCHECKED (press read) https://thefinancialexpress.com.bd/national/no-mandatory-data-localisation-in-final-pdpo
- Cross-border transfer otherwise needs an adequate destination; the government has not yet published an adequacy list. UNCHECKED (press read, bd-scl link above)
- Health-sector guidance: I found no DGHS or health ministry rule requiring private health apps to host in Bangladesh. The Digital Health Strategy 2023 to 2027 exists but I could not confirm any hosting clause. UNCHECKED (snippet) https://dig.watch/resource/the-bangladesh-digital-health-strategy-2023-2027
- I did not read the gazette text of either ordinance. Nothing in 4.3 is CHECKED.

ANALYSIS (lawyer must confirm from the gazette): the open question is whether ordinary patient records are "confidential" (now free to sit abroad with safeguards) or whether some of them fall in "restricted" (needs a real-time copy in Bangladesh). The app also stores NID numbers and dates of birth, which the government itself lists as restricted. A safe architecture is: primary in Mumbai or Singapore, built so that a **real-time replica inside Bangladesh** (streaming PostgreSQL replica + object storage replication to a local S3) can be switched on without redesign. Keep NID and date of birth in a separate table or service so that only that part must be mirrored if the narrow reading holds.

---

## 5. Push and reach (FCM on Chinese-brand Android phones)

- Device mix, mobile web traffic share, Bangladesh, Nov 2026: Xiaomi 18.76%, Samsung 14.59%, Vivo 12.21%, Oppo 10.44%, Apple 7.69%, Realme 7.6%. Xiaomi + Vivo + Oppo + Realme is about 49%. Web traffic share is not unit sales, and Transsion brands (Tecno, Infinix) are not in the rows I read. CHECKED https://gs.statcounter.com/vendor-market-share/mobile/bangladesh
- The problem: these makers kill background apps to save battery, which stops or delays push. Public ranking of worst offenders: Huawei, Xiaomi, OnePlus, Samsung at the top; Oppo next tier; Vivo, Realme, Tecno mid tier. CHECKED https://dontkillmyapp.com/
- Vendor-side description (Xiaomi, Oppo, Vivo, Huawei) and fix: CHECKED https://www.braze.com/docs/user_guide/channels/push/best_practices/chinese_push_deliverability
- Google's rules for message priority: CHECKED https://firebase.google.com/docs/cloud-messaging/android/message-priority

Standard mitigations:
1. Send time-critical pushes (doctor is calling, appointment in 10 minutes) as **high priority with a notification payload** that is shown immediately. If high-priority messages regularly produce no visible notification, FCM downgrades them for that install (judged over 7 days). CHECKED (Firebase)
2. Put notification text in the payload; do not call the server before showing it. Use WorkManager for any follow-up sync. CHECKED (Firebase)
3. Set the notification channel importance to high for call and appointment channels; high FCM priority with a default-importance channel arrives silently. UNCHECKED (snippet) https://www.pushwoosh.com/blog/why-are-your-android-push-campaigns-not-delivered/
4. After the user allows notifications, detect the maker and show a one-time guide to enable auto-start and remove battery restriction, opening the maker's permission screen where possible (AutoStarter library). CHECKED (Braze)
5. Never rely on push alone for anything that costs money or care if missed: **SMS or WhatsApp fallback** for appointment reminders, and for incoming video calls ring through a full-screen-intent notification plus a fallback SMS or normal phone call after a few seconds. (ANALYSIS)
6. Measure real delivery per maker: compare sent, delivered and opened by device brand; a "delivered" status from the push service is not proof the user saw it. UNCHECKED (snippet) https://documentation.onesignal.com/docs/notifications-show-successful-but-are-not-being-shown
7. When the app opens, always fetch state from the server (upcoming appointments, unread messages) so a missed push does not mean missed information. (ANALYSIS)

I found no Bangladesh-specific study of FCM delivery rates. The issue is documented globally for these brands and the brands are about half of local traffic.

---

## 6. Tax on digital health services (headline facts, **accountant must confirm every line**)

| Item | Headline | Tag |
|---|---|---|
| Doctor consultation fee | "Medical and health services provided by both the government and the private sector are exempt from VAT", under Part II of the First Schedule of the VAT and Supplementary Duty Act 2012 (NBR order quoted in a report dated 5 Feb 2025) | UNCHECKED (press read) https://unb.com.bd/category/Bangladesh/gazette-issued-on-vat-exemption-on-foreign-doctors-fees/152770 |
| Diagnostic tests | No specific source found. Likely argued under the same medical and health services exemption. | not verified |
| Medicine | Trade-level VAT on medicine stays at 2.4%; a rise to 3% on 9 Jan 2025 was withdrawn on 22 Jan 2025 | UNCHECKED (press read) https://www.dhakatribune.com/bangladesh/government-affairs/371531/nbr-revises-vat-rates-across-sectors |
| Platform service fee / commission | Standard VAT rate is 15%. VAT on online platforms' sales commission was proposed to rise from 5% to 15% in the FY2025-26 budget; one secondary source says this was enacted. IT-enabled services appear as a 5% withholding (VDS) category. | UNCHECKED (press read, PwC page reviewed 31 Jul 2026) https://taxsummaries.pwc.com/bangladesh/corporate/other-taxes ; UNCHECKED (snippet) https://www.dhakatribune.com/bangladesh/382902/online-shopping-to-get-costlier |
| Registration | VAT registration required above BDT 50 lakh annual turnover; 4% turnover tax between BDT 30 lakh and 50 lakh; some suppliers must register regardless | UNCHECKED (press read, PwC) same PwC link |
| Withholding | Limited companies and several other bodies must deduct VAT at source (VDS) when paying suppliers; rates 2% to 15% by service code | UNCHECKED (press read, PwC) same PwC link |
| Direction of travel | April 2026: government weighing withdrawal of most VAT exemptions, with basic healthcare named among those that may be kept. Proposal, not law. | UNCHECKED (press read) https://www.tbsnews.net/economy/vat-exemptions-go-sparing-poorest-40-1414171 |

ANALYSIS (accountant must confirm):
- The exempt part (the doctor's medical service) and the taxable part (the platform's own fee) should be **separate lines** in the data model and on the receipt. If the platform is merchant of record for the whole amount, an accountant must say whether the exemption still covers the full price or only the doctor's share.
- Paying doctors as suppliers triggers income tax deduction at source (TDS) and possibly VDS. Not researched here.
- I did not open any NBR page successfully (the NBR SRO and VAT instruction PDFs for 2026-27 exist at https://nbr.gov.bd/uploads/publications/VAT-Instruction_(2026-27).pdf but were not read). Nothing in section 6 is CHECKED.

---

## What I could not verify

1. bKash, Nagad and Rocket merchant fee rates, settlement times and onboarding documents (official pages blocked or silent).
2. Whether the Bangladesh Bank PSO Regulation is final, and the full text of the Merchant Acquiring and Escrow Service Policy 2023.
3. Any gateway's actual split-settlement or sub-merchant capability (marketing claim only for SSLCommerz).
4. Card recurring billing or tokenization at SSLCommerz, aamarPay, EBL or City Bank.
5. Any BTRC page: current SMS price band, masking rules, current aggregator list.
6. Porichoy's current status, eligibility, price and response fields; the EC's current verification tariff.
7. BMDC search behaviour first hand, and the BMDC telemedicine guideline text.
8. Prices and managed-database offerings of every local cloud; whether Google Cloud or Azure have announced anything for Dhaka.
9. The gazette text of the Personal Data Protection Ordinance 2025 and its 2026 amendment, especially which class ordinary patient records fall into.
10. Every tax line (no NBR source read).
11. Voice OTP and missed-call verification prices for Bangladesh.
12. The USD to BDT rate used for conversions (BDT 123 is an assumption).
