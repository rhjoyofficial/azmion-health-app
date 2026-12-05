# R2: Technology currency check for the telemedicine product

Date read: 3 Dec 2026 (all pages fetched on this date unless a page date is given).
Scope: read-only research, web search and official pages only, no sign-ups.

## How to read the tags

- **CHECKED** = I fetched the official page on 3 Dec 2026 and the fact was on it. The fetch tool returns a machine summary of the page, so quote-level wording should be re-read by a human before it goes into a contract or a store submission.
- **UNCHECKED** = from a search-result snippet, a third-party page, or my memory. Treat as a lead, not a fact.
- **NOT FOUND** = I looked and the official page did not say it.
- **ESTIMATE** = my own arithmetic from checked inputs.

Prices are vendor list prices in USD as published. Nothing here was tested on a device or a network.

---

## A. Cross-platform frameworks

### A0. Comparison table

| Topic | React Native + Expo | Flutter | Kotlin Multiplatform + Compose Multiplatform |
|---|---|---|---|
| Latest stable | Expo SDK 58 (15 Oct 2026), React Native 0.88 | Flutter 3.50.1 (20 Nov 2026), Dart 3.14.0 | Compose Multiplatform 1.13.0 (1 Dec) |
| Rendering / architecture | New Architecture is the only one (no opt-out since RN 0.82 / SDK 55) | Impeller only on iOS; Impeller default on Android API 29+ with Vulkan, older devices fall back to the legacy OpenGL renderer | Native Android Compose; Skia-based on iOS |
| iOS status | Stable | Stable | Stable (KMP core and Compose UI) |
| Web status | Expo Router SSR, data loaders, middleware now stable; `web.output: "server"` is the default in SDK 58 | CanvasKit and Skwasm renderers only; official docs say output is not what search engines need | Compose for web (Kotlin/Wasm) is Beta |
| SEO public site from same code | Possible (static or server rendering) | Not recommended by Flutter itself; use Jaspr or plain HTML | Not suitable (canvas, Beta) |
| OTA updates | EAS Update (JS, styles, images; not native code) | Shorebird code push (third party, Flutter only) | None found |
| Incoming call libraries | expo-callkit-telecom (new, single maintainer), react-native-callkeep (older) | flutter_callkit_incoming 3.1.6 | No shared library found; write CallKit and Core-Telecom natively per platform |
| LiveKit SDK | Yes, with Expo plugin (development builds) | livekit_client 2.14.0, all six platforms | Native Android and Swift SDKs only (no KMP SDK found) |
| PDF annotation | Commercial SDKs are the complete ones (Nutrient, ComPDFKit); open source options are small | Syncfusion (commercial / community licence), Nutrient, ComPDFKit; pdfrx is a viewer | Native SDKs per platform |

### A1. React Native + Expo

- CHECKED: Expo changelog lists SDK 58 on 15 Oct 2026, SDK 57 on 30 Jun 2026, SDK 56 on 21 May 2026. https://expo.dev/changelog
- CHECKED: SDK 58 moves React Native from 0.86 to 0.88. Built with the iOS 27 SDK; Xcode 27 needed for some features. https://expo.dev/changelog/sdk-58
- CHECKED: reactnative.dev lists 0.88 as the latest version. https://reactnative.dev/versions
- CHECKED: In SDK 58, Expo Router data loaders, server-side rendering, middleware and native tabs are stable; new projects default to `web.output: "server"`; async routes on by default for web. Same page.
- CHECKED: Breaking changes in SDK 58 worth knowing: Strict TypeScript API is the default and deep imports from `react-native/Libraries/*` are type errors; `InteractionManager` removed; iOS UIScene life cycle required; Android R8 on by default in release builds; foreground notifications show by default. Same page.
- CHECKED: Caveat on the same page: until the new Expo Go ships, `create-expo-app` still creates SDK 57 projects.
- UNCHECKED (search snippet of reactnative.dev blog and Expo docs): RN 0.82 (Oct 2025) made the New Architecture the only architecture; Expo SDK 55 and later cannot disable it; SDK 54 / RN 0.81 were the last with the legacy option. https://reactnative.dev/blog/2025/10/08/react-native-0.82 and https://docs.expo.dev/guides/new-architecture
- CHECKED: SEO on web needs static or server rendering; SDK 58 adds `generateMetadata()` per route. https://docs.expo.dev/router/reference/static-rendering/
- CHECKED: EAS Update can ship JavaScript, styling, images, copy and translations; it cannot change native code, native dependencies, permissions or the SDK version. Page last updated 2 Nov 2026. https://docs.expo.dev/eas-update/introduction/
- CHECKED: Expo pricing: Free = 15 Android + 15 iOS builds and 1,000 update MAU; Starter USD 19/month + usage (3,000 MAU included); Production USD 199/month + usage (50,000 MAU included); extra MAU from USD 0.005 each. https://expo.dev/pricing
- UNCHECKED: Microsoft App Center CodePush was retired in March 2025; replacements named in search results are EAS Update, Revopush, Codemagic hosted CodePush, Bitrise CodePush, HotUpdater.

Incoming calls (app closed):

- CHECKED: Apple: "For apps built using the iOS 13 SDK or later, PushKit requires you to use CallKit when handling VoIP calls." If the app cannot support CallKit it cannot use PushKit. https://developer.apple.com/documentation/pushkit/responding-to-voip-notifications-from-pushkit
- CHECKED: expo-callkit-telecom: Expo module wrapping CallKit (iOS) and Jetpack Core-Telecom (Android); parses APNs VoIP pushes and FCM data messages natively so "calls report to the OS before JS is running"; Android path shows a Core-Telecom incoming-call notification with a full-screen intent; config plugin sets entitlements, background modes and FCM service; documented LiveKit wiring (manual audio session, do not call LiveKit's own start/stop audio session). Needs iOS 16+, Android API 26+, Expo SDK 55+. Tested by its author on Expo SDK 55 / RN 0.83. MIT, copyright 2026 Michael Fairley (single maintainer). https://expo-callkit-telecom.mfairley.com/
- UNCHECKED: jsDelivr showed version 0.5.0 of expo-callkit-telecom (pre-1.0).
- CHECKED: react-native-callkeep GitHub: 1.1k stars, 74 open issues, README compatibility table says "Tested with 0.87, New Architecture enabled". https://github.com/react-native-webrtc/react-native-callkeep
- CHECKED but vendor-biased: a Software Mansion post (26 Aug 2026) says callkeep "isn't actively maintained" and is built on the older ConnectionService API; it promotes their own Fishjam SDK. The repo's own README contradicts "unmaintained" to a degree. https://swmansion.com/blog/react-native-callkeep-alternative-2026/
- CHECKED: LiveKit's React Native README still points to `react-native-callkeep` for CallKit and says Android needs a foreground service to stay connected in the background. https://github.com/livekit/client-sdk-react-native

PDF and annotation (all UNCHECKED, search only):

- Nutrient (formerly PSPDFKit) React Native SDK: commercial, New Architecture since 4.0.0, works with Expo.
- ComPDFKit React Native SDK: commercial.
- Open source: `react-native-pdf-painter` (New Architecture only, annotations stored in its own file format, not inside the PDF), `react-native-pdf-annotation` (MuPDF, very low usage). MuPDF is AGPL unless licensed (memory).
- Practical alternative for in-call shared viewing: render pages to images server-side and sync strokes over the call's data channel (design idea, not a checked product fact).

Pain points in 2026 (mix):

- CHECKED: every native change (a call library, a PDF SDK, a permission) needs a new store build; OTA cannot carry it.
- CHECKED: Expo Go cannot run LiveKit or call libraries; development builds are required (LiveKit README says development builds).
- UNCHECKED: the incoming-call layer is the weakest link: one young single-maintainer library or one older library with 74 open issues.

### A2. Flutter

- CHECKED: Stable channel: 3.50.1 on 20 Nov 2026 (Dart 3.14.0), 3.50.0 on 11 Nov 2026, 3.47.9 on 29 Oct 2026. https://storage.googleapis.com/flutter_infra_release/releases/releases_windows.json
- CHECKED: Impeller: only engine on iOS; default on Android API 29+; devices on older Android or without Vulkan "automatically fall back to the legacy OpenGL renderer"; default on macOS, Linux, Windows since 3.47; web still uses Skia. https://docs.flutter.dev/perf/impeller
- CHECKED: Web renderers are CanvasKit and Skwasm (`--wasm`). No HTML renderer is mentioned any more. https://docs.flutter.dev/platform-integration/web/renderers
- CHECKED (quote): "At this time, Flutter is not suitable for static websites with text-rich flow-based content." And on SEO: "application output doesn't align with what search engines need to properly index." Flutter's own advice: use Jaspr or separate HTML for landing, marketing and help content. https://docs.flutter.dev/platform-integration/web/faq
- CHECKED: Shorebird code push: Hobby USD 0 (5,000 patch installs/month), Pro USD 20/month (50,000), Business USD 400/month (1,000,000); overage USD 1 per 2,500 installs. Page describes it as built for Flutter. https://shorebird.dev/pricing/
- UNCHECKED: Shorebird does not support React Native or KMP.
- CHECKED: flutter_callkit_incoming 3.1.6, published about 2 months ago, verified publisher hiennv.com, MIT, 518 likes, 150 pub points. README: separate PUSHKIT.md for iOS VoIP push; must call `completion()` in the PushKit handler; Android 14+ needs `canUseFullScreenIntent` / `requestFullIntentPermission`; Android 13+ needs notification permission; iOS call features only work on a real device; recommends Swift Package Manager because CocoaPods is in maintenance mode. https://pub.dev/packages/flutter_callkit_incoming
- UNCHECKED (search snippet of that README): CocoaPods becomes read-only in December 2026.
- CHECKED: livekit_client 2.14.0 (published about 14 days ago), verified publisher livekit.io, supports Android, iOS, Linux, macOS, Web, Windows. E2EE works on native without extra setup; on Flutter web an `e2ee.worker.dart.js` must be compiled. iOS background audio needs the Audio background mode. https://pub.dev/packages/livekit_client
- UNCHECKED: PDF: `syncfusion_flutter_pdfviewer` (commercial or free Community licence, text-markup annotations), `pdfrx` (viewer and page manipulation), Nutrient and ComPDFKit Flutter SDKs (commercial, ink annotations).

Pain points:

- CHECKED: the public SEO site cannot sensibly be Flutter; it is a second codebase (Jaspr or a normal web framework).
- CHECKED: the doctor console on desktop web would be a canvas app (CanvasKit / Skwasm), not DOM. Browser find-in-page, text selection, password managers, accessibility and first-load size behave differently from a DOM app (the consequences are my reading, UNCHECKED).
- CHECKED: low-end Android phones (below Android 10, or no Vulkan) do not get Impeller and use the legacy renderer; test on those devices specifically.

### A3. Kotlin Multiplatform + Compose Multiplatform

- CHECKED: Stability table: KMP core is Stable on Android, iOS, desktop JVM and Kotlin/JS; Kotlin/Wasm is Beta. Compose Multiplatform UI is Stable on Android, iOS and desktop; web (Kotlin/Wasm) is Beta. The page carries the date 10 September 2025. https://kotlinlang.org/docs/multiplatform/supported-platforms.html
- CHECKED: Compose Multiplatform 1.13.0 released 1 Dec, marked Latest; Android minimum SDK 24, `compileSdk` 37.1; some web APIs no longer experimental. No statement that web is stable. https://github.com/JetBrains/compose-multiplatform/releases
- UNCHECKED: Compose for web went Beta with 1.9.0 (Sept 2025); no stable announcement found up to today.
- UNCHECKED: WebRTC: `shepeliev/webrtc-kmp` (Android, iOS, JS/WasmJS) is the main community library; no first-party LiveKit KMP SDK found. Realistic route: LiveKit's native Android and Swift SDKs behind `expect/actual`.
- NOT FOUND: a maintained shared incoming-call library. CallKit + PushKit in Swift and Core-Telecom + FCM in Kotlin, each written natively.
- NOT FOUND: an OTA / code push option.
- Web admin and doctor console would be a separate web codebase (Compose web is Beta and canvas-based).

---

## B. Real-time video providers

### B0. Comparison table

| Provider | Video per participant-minute | Audio-only per participant-minute | Free tier | Near Bangladesh | Healthcare offer | Recording / raw audio for transcription | Tags |
|---|---|---|---|---|---|---|---|
| LiveKit Cloud | USD 0.0005 (Ship) / 0.0004 (Scale) connection minute, plus bandwidth USD 0.12 / 0.10 per GB | Same connection rate, far less bandwidth | Build plan: 5,000 min, 50 GB, 1,000 agent min | `india` region group; agents can run in Mumbai (ap-south) | BAA on Scale (from USD 500/month), Enterprise or Startup program | Egress (audio-only supported); server-side Agents join the room and get per-participant audio | CHECKED |
| LiveKit self-host | Server cost only | Server cost only | Open source | Wherever you host | No BAA from LiveKit; your own compliance | Same Egress and Agents, self-run | CHECKED |
| Agora | USD 3.99 / 1,000 min (HD) | USD 0.99 / 1,000 min | 10,000 min / month | "200+ countries and regions"; no city list found | States it acts as a HIPAA Business Associate; ISO 27001/27017/27018/27701, SOC 2 | Cloud Recording and STT are add-on services; raw audio frames available in the client SDK | CHECKED |
| ZEGOCLOUD | USD 3.99 / 1,000 min | USD 0.99 / 1,000 min | 10,000 min on sign-up | Not stated | ISO 27001/27701/27018, GDPR; HIPAA not mentioned on security page | Cloud recording USD 0.59 / 1,000 min | CHECKED |
| Daily | USD 0.004 | USD 0.00099 | 10,000 min / month | Not verified | Healthcare add-on USD 500/month, BAA signed at no extra cost | Recording USD 0.01349/min; realtime transcription USD 0.0059 per unmuted participant-minute | CHECKED |
| 100ms | USD 0.004 | About USD 0.001 (75% off, my arithmetic) | 10,000 min / month | Not verified | BAA add-on USD 500/month on Developer tier | Recording USD 0.0135/min; live transcription USD 0.017/min | CHECKED |
| Twilio Video | USD 0.004 | No separate rate shown | Trial credit, amount not shown | Not verified | Listed as HIPAA eligible | Track recording USD 0.004/participant-min; realtime transcription USD 0.027 per room-minute | CHECKED |
| Vonage Video | USD 0.0041 | Not found | Not found | Not verified | HIPAA with BAA via sales; one source says US traffic only | Not verified | UNCHECKED (official page returned 403) |
| Amazon Chime SDK | USD 0.0017 | Same rate | None described | Media regions include Mumbai and Singapore | HIPAA eligibility not read today | Media capture USD 0.0125/min composited, USD 0.0017 per stream-minute | CHECKED |
| Jitsi self-host | Server cost only | Server cost only | Open source | Wherever you host | Your own compliance | Jibri: one instance per concurrent recording, 8 GB RAM+ each | CHECKED |

No provider's official page that I read names a point of presence in Dhaka. NOT FOUND for all.

### B1. LiveKit

- CHECKED: Plans: Build USD 0 (5,000 WebRTC participant minutes, 50 GB, 1,000 agent session minutes, 100 concurrent connections); Ship from USD 50/month (150,000 minutes then USD 0.0005/min; 250 GB then USD 0.12/GB; 5,000 agent minutes then USD 0.01/min); Scale from USD 500/month (1.5M minutes then USD 0.0004/min; 3 TB then USD 0.10/GB; 50,000 agent minutes). Egress: USD 0.02/min video or USD 0.005/min audio-only on Ship; track egress USD 0.001/min. https://livekit.com/pricing
- ESTIMATE: a 1:1 video call where each side receives about 500 kbps costs each participant about 0.00375 GB per minute, so about USD 0.00045 bandwidth + USD 0.0005 connection, close to USD 0.001 per participant-minute on Ship. This is roughly a quarter of the USD 0.004 flat rate of Daily, 100ms, Twilio and Agora HD. Audio-only is close to the bare USD 0.0005.
- CHECKED: HIPAA: BAA only on Scale, Enterprise or the Startup program; approval not automatic; covers LiveKit Cloud only, never self-hosted servers; third-party providers called through agent plugins need their own BAAs. https://docs.livekit.io/deploy/admin/hipaa/
- CHECKED: HIPAA-eligible list (updated 12/01/2026): realtime transport (WebRTC and SIP), Egress, Ingress, agent hosting, agent observability, and LiveKit Inference only for listed model families (STT: assemblyai, cartesia, deepgram, inworld, openai, xAI). https://livekit.com/legal/hipaa-eligible-products-and-services
- CHECKED: Region pinning groups: `us`, `canada`, `eu`, `japan`, `me`, `africa`, `aus`, `il`, `india`, `mx`, `saudiarabia`. `india` is a single location with no in-region redundancy. Singapore is not in the table I read. Agent deployment regions: `us-east` (Ashburn), `eu-central` (Frankfurt), `ap-south` (Mumbai). https://docs.livekit.io/deploy/admin/regions/endpoints/
- UNCHECKED: a search snippet of an older version of that page listed `asia` = Japan, Singapore. It conflicts with the table above; ask LiveKit which Asian edge locations serve Bangladesh today.
- CHECKED: Region pinning is Scale plan or higher and switches off automatic failover to the nearest region. https://docs.livekit.io/home/cloud/region-pinning/
- CHECKED: Client SDKs: JavaScript/React, Swift, Android, React Native (Expo and bare quickstarts), Flutter, C++, Unity. Server SDKs: Python, Node.js, Go, Rust, Ruby, Kotlin. https://docs.livekit.io/home/client/connect/
- CHECKED: Weak network: automatic resume after network change (signal reconnect + ICE restart), then full reconnect; connection order ICE/UDP, TURN/UDP, ICE/TCP, TURN/TLS; connection quality events. Same page.
- UNCHECKED (memory): adaptive stream, dynacast, simulcast, audio RED and DTX are LiveKit features; not re-read today.
- CHECKED: E2EE covers audio, video and data channels; free on Cloud and self-host; you manage keys; signaling is not E2EE. https://docs.livekit.io/home/client/tracks/encryption/
- CHECKED: Agents can join E2EE rooms when given the shared key and then "decrypt inbound media from clients", so server-side transcription and E2EE can coexist (the agent is then a trusted endpoint). https://docs.livekit.io/transport/encryption/agents/
- NOT FOUND: how Egress behaves in E2EE rooms.
- CHECKED: Agents framework: Python and Node.js; agent process registers, gets dispatched, joins the room as a participant; deploy on LiveKit Cloud or your own infrastructure. https://docs.livekit.io/agents/
- CHECKED: transcripts of user speech are published to the room in real time as text streams on topic `lk.transcription`, attributed to the transcribed participant. https://docs.livekit.io/agents/build/text/
- NOT FOUND: an explicit "STT only, no LLM / TTS" recipe on that page (UNCHECKED: the STT plugins can be used directly on a subscribed audio track).
- CHECKED: STT plugin list includes Deepgram, AssemblyAI, ElevenLabs, OpenAI, Soniox, Speechmatics, Google Cloud, Azure AI Speech, Gemini, Sarvam and others; Bengali (`bn`) is listed for Deepgram Nova-3, Cartesia Ink Whisper, Speechmatics and one Meta model in LiveKit Inference. https://docs.livekit.io/agents/models/stt/
- CHECKED: Egress: room composite, participant / track, and web sources; MP4, HLS, RTMP outputs; audio-only recording supported, including one participant per channel. https://docs.livekit.io/home/egress/overview/
- CHECKED: Self-hosting needs a real TLS certificate, ports 7880, 7881/TCP, 50000-60000/UDP, TURN on 5349 or 443 with its own domain and certificate, Redis for production; TURN is not configured by default. https://docs.livekit.io/home/self-hosting/deployment/
- UNCHECKED (memory): livekit-server is Apache 2.0.

### B2. Agora

- CHECKED: List price per 1,000 minutes: audio USD 0.99, HD video USD 3.99, Full HD USD 8.99. Free package 10,000 minutes/month. Billing is per user by the combined resolution subscribed; a user in a channel with no streams is still billed as audio. https://docs.agora.io/en/video-calling/overview/pricing
- CHECKED: Compliance page: ISO 27001, 27017, 27018, 27701, 42001, SOC 2; "Agora performs the role of a Business Associate under the definitions of HIPAA"; geo-fencing lets you choose regions. The page does not name a BAA document. https://www.agora.io/en/compliance/
- CHECKED: Raw audio is reachable in the client SDK (`registerAudioFrameObserver`); Cloud Recording and STT are separate add-on services that join the channel. https://docs.agora.io/en/video-calling/overview/core-concepts
- NOT FOUND: packet-loss resilience figures, data-centre city list, or any Dhaka node on the official pages read.
- UNCHECKED (memory): SDKs for React Native, Flutter and Web exist; server-side raw audio needs their Linux server SDK or the STT add-on.

### B3. ZEGOCLOUD

- CHECKED: Voice USD 0.99 and video USD 3.99 per 1,000 participant minutes; 10,000 free minutes on sign-up; cloud recording USD 0.59 per 1,000 minutes. https://www.zegocloud.com/pricing
- CHECKED: Security page lists ISO 27001:2013, 27701:2019, 27018:2019, CMMI Level 3, GDPR. HIPAA and BAA are not mentioned. No region list. https://www.zegocloud.com/security
- UNCHECKED: ZEGOCLOUD's own blog calls it suitable for telehealth; that is marketing, not a compliance statement.

### B4. Daily

- CHECKED: USD 0.004 per participant-minute video, USD 0.00099 audio-only (only if no video track is sent at all), first 10,000 minutes/month free, volume tiers down to USD 0.0015. Cloud recording USD 0.01349/min, audio-only recording USD 0.005/min, realtime transcription USD 0.0059 per unmuted participant-minute. Healthcare (HIPAA + BAA) add-on USD 500/month. https://www.daily.co/pricing/video-sdk/
- CHECKED: HIPAA mode: random room names enforced, user names stripped from logs, cloud recordings only into a customer-managed S3 or OCI bucket. https://docs.daily.co/guides/privacy-and-security/hipaa
- NOT FOUND: region list (the docs URL I tried returned 404).

### B5. 100ms

- CHECKED: USD 0.004 per participant-minute after 10,000 free minutes/month; audio-only use cases 75% off; recording USD 0.0135/min; live transcription USD 0.017/min; BAA add-on USD 500/month on the Developer tier. https://www.100ms.live/pricing
- CHECKED: The pricing page carries a banner that 100ms is building AI agents for healthcare operations (100ms.ai). No shutdown notice. Read it as a sign of where the company's attention is going.

### B6. Twilio Video

- CHECKED: USD 0.004 per participant-minute; track recordings USD 0.004 per participant-minute; compositions USD 0.01 per composed minute; realtime transcription USD 0.027 per room-minute; listed as HIPAA eligible. https://www.twilio.com/en-us/video/pricing
- CHECKED: Twilio changelog, 21 Oct 2024: "Twilio Video will remain a standalone product as part of our customer engagement platform." The December 2026 end-of-life announced in 2024 was withdrawn. https://www.twilio.com/en-us/changelog/-twilio-video-will-remain-a-standalone-product
- UNCHECKED: 2026 changelog entries show continued work (Video Media SDK for Node.js in public beta, 30 Sep 2026).

### B7. Vonage Video API

- The official pricing page returned HTTP 403 to my fetch. Everything below is UNCHECKED.
- USD 0.0041 per participant-minute (up to 25 publishers), 5% discount above 100,000 minutes/month, per a Vonage support article seen in search.
- HIPAA with BAA is "contact sales"; one search snippet of Vonage's own HIPAA page says coverage applies to US traffic only. If true, it does not help a Bangladesh deployment.

### B8. Amazon Chime SDK

- CHECKED: USD 0.0017 per attendee-minute for audio, video and screen share (one rate); media capture USD 0.0125/min composited or USD 0.0017 per stream-minute; no free tier described. https://aws.amazon.com/chime/chime-sdk/pricing/
- CHECKED: Meeting media regions include Asia Pacific (Mumbai) ap-south-1 and Asia Pacific (Singapore) ap-southeast-1; both are also control regions. Call analytics / transcription regions are only us-east-1, us-west-2 and eu-central-1. https://docs.aws.amazon.com/chime-sdk/latest/dg/sdk-available-regions.html
- UNCHECKED (memory): no first-party Flutter SDK; React Native is by a demo wrapper over the native SDKs; HIPAA eligible under the AWS BAA.

### B9. Jitsi self-host

- CHECKED: Sizing: 8 GB RAM suggested, 4 dedicated cores can be enough for a basic server; about 500 kbit/s per 360p stream, 2,500 kbit/s per 720p stream; one Jibri per concurrent recording, at least 8 GB RAM each, not on the same server. https://jitsi.github.io/handbook/docs/devops-guide/devops-guide-requirements/
- UNCHECKED (memory): Apache 2.0; React Native and Flutter SDKs exist but wrap the whole Jitsi Meet UI; no agents framework for a server-side AI participant.

---

## C. App store rules (current text)

### C0. Table

| Rule | What it says | Tag |
|---|---|---|
| Apple 3.1.3(d) | 1:1 real-time services, medical consultations named, may use non-IAP payment; one-to-few and one-to-many must use IAP | CHECKED |
| Apple 1.4.1 | Medical apps get greater scrutiny; must remind users to check with a doctor; submit regulatory clearance if any | CHECKED |
| Apple 5.1.1(ix) | Healthcare apps must be submitted by a legal entity, not an individual | CHECKED |
| Apple 5.1.3 | Health data not for advertising or data mining; no personal health information in iCloud | CHECKED |
| Apple 5.1.1(v) | Account creation means in-app account deletion | CHECKED |
| Apple PushKit | VoIP pushes require CallKit (iOS 13 SDK and later) | CHECKED |
| Apple enrolment | Organisation needs a D-U-N-S Number; USD 99 per year | CHECKED |
| Google org account | Medical apps must come from an Organization account; that needs a D-U-N-S number | CHECKED |
| Google fee | USD 25 one time | CHECKED |
| Google payments | Regulated clinical services "should not use Google Play's billing system" | CHECKED |
| Google full-screen intent | Only calling and alarm apps get it by default on Android 14+; Play Console declaration required | CHECKED |
| Google health declaration | Every app completes the Health apps declaration; disclaimer text required unless a regulated medical device | CHECKED |

### C1. Apple (https://developer.apple.com/app-store/review/guidelines/ read 3 Dec 2026; the page shows no "last updated" date in the text I received)

- CHECKED, 3.1.3(d) Person-to-Person Services, verbatim: "If your app enables the purchase of real-time person-to-person services between two individuals (for example tutoring students, medical consultations, real estate tours, or fitness training), you may use purchase methods other than in-app purchase to collect those payments. One-to-few and one-to-many real-time services must use in-app purchase."
- CHECKED, 1.4.1: "Medical apps that could provide inaccurate data or information, or that could be used for diagnosing or treating patients may be reviewed with greater scrutiny." Apps "should remind users to check with a doctor in addition to using the app and before making medical decisions." If the app has regulatory clearance, submit a link to it.
- CHECKED, 1.4.2: drug dosage calculators must come from the manufacturer, a hospital, university, health insurance company, pharmacy or other approved entity, or have approval from the FDA or an international counterpart.
- CHECKED, 5.1.1(ix): apps in highly regulated fields, healthcare named, "should be submitted by a legal entity that provides the services, and not by an individual developer."
- CHECKED, 5.1.3: (i) health data may not be used or disclosed for advertising, marketing or use-based data mining; (ii) apps "may not store personal health information in iCloud"; (iii) and (iv) cover research consent and ethics board approval.
- CHECKED, 5.1.1(v): "If your app supports account creation, you must also offer account deletion within the app."
- CHECKED, account deletion support page: deactivation alone is not enough; apps in highly regulated industries (per 5.1.1(ix)) may use extra customer-service flows to confirm deletion; other apps may not force a phone call or email. https://developer.apple.com/support/offering-account-deletion-in-your-app/
- CHECKED, PushKit: CallKit is mandatory for VoIP pushes; set `apns-expiration` to 0 or a few seconds; do not send further pushes to cancel a call. https://developer.apple.com/documentation/pushkit/responding-to-voip-notifications-from-pushkit
- UNCHECKED (memory, from the PKPushRegistryDelegate reference, not re-read today): if a VoIP push is not reported to CallKit the system terminates the app, and repeated failures can stop VoIP push delivery.
- CHECKED, enrolment: organisation must be a legal entity (no DBAs or trade names), "must have a D-U-N-S Number", a public website on its own domain, a work email on that domain; "99 USD per membership year". https://developer.apple.com/programs/enroll/
- NOT FOUND: any App Review guideline text that names PushKit; the CallKit duty lives in the developer documentation, not the review guidelines.

### C2. Google Play

- CHECKED: Developers providing "Health apps, such as Medical apps and Human Subjects Research apps" "must register as an Organization" (also financial, VPN, government). https://support.google.com/googleplay/android-developer/answer/10788890
- CHECKED: "You can't create an organization developer account without a valid D-U-N-S number." Also needs organisation phone, website, verified contact email and phone. https://support.google.com/googleplay/android-developer/answer/13628312
- CHECKED: Registration fee is a one-time US$25; identity verification may ask for government ID; personal accounts have extra app-testing requirements before publishing. https://support.google.com/googleplay/android-developer/answer/6112435
- CHECKED: Health Content and Services policy: all developers complete the Health apps declaration (Play Console, App content); privacy policy required in console and in app; apps that are regulated medical devices must declare it and show proof on request; other health apps must put a disclaimer in the description that the app is "not a medical device and does not diagnose, treat, cure, or prevent any medical condition"; all health apps must remind users to consult a healthcare professional. https://support.google.com/googleplay/android-developer/answer/16679511
- CHECKED: Health app categories: Health and fitness, Medical, Human subjects research. https://support.google.com/googleplay/android-developer/answer/13996367
- CHECKED: Payments: "Transactions involving regulated clinical services should not use Google Play's billing system", example "consulting with a doctor, receiving a medical prescription". Separately, paid 1:1 online sessions between two individuals that are not recorded and cannot be replayed are exempt. https://support.google.com/googleplay/android-developer/answer/10281818
- CHECKED: Payments policy section 3 also excludes physical goods and physical services. https://support.google.com/googleplay/android-developer/answer/9858738
- CHECKED: Full-screen intent: from Android 14 `USE_FULL_SCREEN_INTENT` is a special app access; only apps whose core function is alarms or receiving phone / video calls get it by default; apps using it must complete the Play Console declaration; in force since 31 May 2024, default-grant limited to calling and alarm apps since 22 Jan 2025; others must ask the user and degrade gracefully. https://support.google.com/googleplay/android-developer/answer/13392821
- CHECKED: Foreground service types (Android 14+, each needs its own manifest permission and a Play Console declaration): `phoneCall` (needs `MANAGE_OWN_CALLS` or the dialer role; meant for ongoing calls), `microphone` and `camera` (runtime permission, and cannot be started while the app is in the background, with few exemptions), `mediaProjection` (screen share). https://developer.android.com/develop/background-work/services/fgs/service-types
- CHECKED: Incoming and ongoing calls should use the `CallStyle` notification with the Telecom APIs. https://developer.android.com/develop/ui/views/notifications/call-style
- Design consequence (my reading): a telemedicine app has to argue in the Play Console declaration that receiving video calls is core functionality, or the ringing screen will not appear over the lock screen on new installs.

---

## D. Bangla (bn-BD) speech-to-text

### D0. Table

| Provider / model | Bengali support | Real-time streaming | Diarisation | List price | Tags |
|---|---|---|---|---|---|
| Google Cloud STT, Chirp 3 | bn-BD and bn-IN in `us` and `eu` multi-regions | Chirp 3 supports StreamingRecognize | Not listed for any Bengali row; Chirp 3 has no diarisation in streaming at all | Not read (page did not load) | CHECKED |
| Google Cloud STT, Chirp 2 | bn-BD and bn-IN in asia-southeast1 and europe-west4 | Not confirmed | Not listed | Not read | CHECKED |
| Azure Speech | bn-IN only; bn-BD not in the tables | Yes for bn-IN | Not on the language page | Prices hidden on the page fetched; F0 free tier 5 audio hours/month | CHECKED |
| OpenAI `gpt-transcribe` / `gpt-live-transcribe` | Language list not on the guide | Live model for realtime | Not available in Realtime sessions | USD 0.0045/min and USD 0.017/min | CHECKED |
| ElevenLabs Scribe v3 / v3 Live | Bengali supported; 5 to 10% WER tier stated for Scribe v2 | Scribe v3 Live | `diarize=true` in v3 Live | USD 0.20/hour batch, USD 0.22/hour realtime | CHECKED |
| Deepgram Nova-3 | `bn` supported; Nova-2 and Flux do not | Nova-3 is a streaming model; Bengali streaming not stated separately | Streaming add-on USD 0.0020/min | USD 0.0048/min streaming (promo), USD 0.0043/min batch | CHECKED |
| AssemblyAI | Only on Universal-2, in the "Fair accuracy (>50% WER)" tier | Not confirmed | Not confirmed | Not read | CHECKED |
| Speechmatics | `bn` supported (Standard, Enhanced; hint for Melia 1 and Oak 1) | Yes | Not on the language page | USD 0.45 to 0.80/hour; Melia 1 USD 0.24 batch, USD 0.40 realtime | CHECKED |
| Soniox | `bn` in both real-time and async | Yes | Real-time diarisation, up to 15 speakers, less accurate than async | USD 0.12/hour real-time, USD 0.10/hour async | CHECKED |
| Gemini Live API | `bn` in the 99-language list | Yes, `input_audio_transcription` | Not mentioned | Not read | CHECKED |
| Whisper large-v3 (open) | Yes, weak zero-shot | Not natively | No | Self-host | UNCHECKED |
| Meta Omnilingual ASR (open) | 1,600+ languages, Bengali figure not found | Not found; 40-second input limit reported | No | Apache 2.0 | UNCHECKED |
| AI4Bharat IndicConformer (open) | Bengali (Indian data) | Not found | No | MIT | UNCHECKED |
| Hishab TITU-BN FastConformer (Bangladesh) | Trained on about 18,000 hours of Bangla | Not found | No | CC BY-NC 4.0, non-commercial | UNCHECKED |

### D1. Details and sources

- CHECKED: Google supported-languages table, Bengali rows: bn-BD `chirp_3` (us, eu), `chirp_2` (asia-southeast1, europe-west4), `long` and `short` (us, eu, global); bn-IN `chirp_3` and `chirp_2` only. Diarisation column is empty for every Bengali row. https://docs.cloud.google.com/speech-to-text/v2/docs/speech-to-text-supported-languages (first 100,000 characters of the page were read)
- CHECKED: Chirp 3 supports StreamingRecognize; diarisation only in Recognize and BatchRecognize; needs a regional or multi-regional endpoint, not `global`. https://docs.cloud.google.com/speech-to-text/v2/docs/chirp_3-model
- CHECKED: Azure language-support page (updated 30 Nov 2026) lists `bn-IN` for real-time, fast and batch transcription and custom speech; `bn-BD` does not appear. https://learn.microsoft.com/en-us/azure/ai-services/speech-service/language-support?tabs=stt
- CHECKED: OpenAI guide: `gpt-transcribe` is the recommended file model, `gpt-live-transcribe` the realtime one; `whisper-1`, `gpt-4o-transcribe`, `gpt-4o-mini-transcribe` and `gpt-4o-transcribe-diarize` are deprecated with shutdown on 26 Feb 2027; speaker labelling is not available in Realtime sessions. https://developers.openai.com/api/docs/guides/speech-to-text Prices: https://developers.openai.com/api/docs/pricing
- CHECKED: ElevenLabs: current models Scribe v3 (batch), Scribe v3 Live (realtime, diarisation), Scribe v2 and v2 Realtime; Bengali listed in the "High Accuracy (>5% to <=10% WER)" tier. https://elevenlabs.io/docs/capabilities/speech-to-text Prices: https://elevenlabs.io/pricing/api
- CHECKED, vendor-run benchmark: ElevenLabs' Bengali page gives FLEURS WER of Scribe v1 8.1%, Gemini 2.0 Flash 8.7%, Whisper large-v3 89.4%, Deepgram Nova-2 100%; its headline claims 3.1% on FLEURS and 5.5% on Common Voice without naming the Scribe version, which conflicts with its own table. No method given. https://elevenlabs.io/speech-to-text/bengali
- CHECKED: Deepgram: Bengali on `nova-3` / `nova-3-general`; the code-switching `multi` list shown does not include Bengali. https://developers.deepgram.com/docs/models-languages-overview Prices and USD 200 free credit: https://deepgram.com/pricing
- CHECKED: AssemblyAI: Bengali only on Universal-2, tier "Fair accuracy (>50% WER)"; the newer model's 32-language list does not include it. https://www.assemblyai.com/docs/getting-started/supported-languages
- CHECKED: Speechmatics: Bengali supported; bilingual packs with English exist for Arabic, Malay, Mandarin, Spanish, Tamil and Tagalog, not Bengali. https://docs.speechmatics.com/speech-to-text/languages Prices: https://www.speechmatics.com/pricing
- CHECKED: Soniox: "All languages are available in both" real-time and async; real-time diarisation up to 15 speakers with more attribution errors than async. https://docs.soniox.com/stt/concepts/supported-languages and https://docs.soniox.com/stt/concepts/speaker-diarization Price: https://soniox.com/pricing
- CHECKED: Gemini Live: Bengali `bn` in the language table; input transcription with a custom vocabulary of up to 1,000 terms; models named `gemini-4-live` and `gemini-3.8-live`. https://aistudio.google.com/docs/live-api/capabilities
- CHECKED: Bengali-Loop benchmark (arXiv 2602.14291): 191 long-form recordings, 158.6 hours. WER / CER: Tugstugi (Whisper fine-tune) 34.07% / 16.44%; Hishab TITU-BN 50.67% / 21.99%. Diarisation error rate of pretrained pyannote.audio on Bangla: 40.08%. https://arxiv.org/html/2602.14291
- UNCHECKED: Hishab's FastConformer models on Hugging Face carry CC BY-NC 4.0 (non-commercial). Meta Omnilingual ASR models are Apache 2.0. AI4Bharat IndicConformer is MIT and trained on Indian Bengali. A fine-tuned Whisper large-v3 Bengali model reports FLEURS CER 10.16 and WER 31.97.
- NOT FOUND: any vendor-published accuracy figure for Bangla-English code-switching; any dedicated public Bangla-English code-switching benchmark; a Bangladesh government ASR API.

### D2. What this means for the design (my reading)

- In a 1:1 consultation each speaker arrives on a separate audio track, so the server-side agent can transcribe each track and label it by participant. Speaker diarisation, the weakest feature across every provider for Bengali, is then not needed.
- Published Bengali numbers are thin and vendor-run. Run a blind test on 30 to 50 real, consented consultation clips (with medicine names and English medical terms) across ElevenLabs Scribe v3 Live, Soniox, Google Chirp 3, Deepgram Nova-3 and Gemini before choosing.
- If LiveKit Cloud's BAA matters, note that Soniox, ElevenLabs and Google used as agent plugins need their own agreements; only the listed LiveKit Inference models sit under LiveKit's BAA.

---

## E. Health data

### E0. Table

| Item | Finding | Tag |
|---|---|---|
| FHIR in common use | R4 (4.0.1) is what national guides build on; R5 (5.0.0, 26 Mar 2023) is the current published version | CHECKED |
| FHIR R6 | Still ballot / snapshot builds on the pages read; no final 6.0.0 | CHECKED |
| Bangladesh national FHIR | "Bangladesh Core FHIR Implementation Guide" v0.5.0 by DGHS, on FHIR R4, generated 15 Oct 2026, with a sandbox | CHECKED |
| Medplum | Apache 2.0; hosted Free, then from USD 2,000/month | CHECKED |
| HAPI FHIR | Apache 2.0; docs at 9.2.0; DSTU2 to R5 | CHECKED |
| DGDA medicine list | Exposed as a FHIR code system kept on the DGHS OCL terminology server; no licence named | CHECKED |
| MedEx | Terms forbid scraping and anything beyond personal, non-commercial use; no API | CHECKED |
| DIMS | App with 28,000+ brands; no public API or licence found | UNCHECKED |
| Drug interactions | NLM's free interaction API ended 2 Jan 2024; DrugBank commercial via sales | CHECKED / UNCHECKED mix |

### E1. FHIR

- CHECKED: hl7.org publication history: R5 5.0.0 (26 Mar 2023) "is the current published version"; R4 4.0.1 was the first release with normative content; R4B 4.3.0 (28 May 2022). https://hl7.org/fhir/history.html
- CHECKED: The CI build history lists 6.0.0-ballot5 ("R6 1st Normative Ballot") and 6.0.0-snapshot1, no final R6. https://build.fhir.org/history.html
- UNCHECKED: commentators expect final R6 in late 2026 or 2027.
- CHECKED: Bangladesh Core FHIR IG, version 0.5.0, status Informative, maturity level 1, based on FHIR 4.0.1, publisher DGHS (MoHFW), generated 2026-10-15; sandbox at https://sandbox.fhir.dghs.gov.bd/fhir for testing only. https://fhir.dghs.gov.bd/core/
- UNCHECKED: the IG is tied to the national Shareable Health Record / health information exchange built on OpenHIE.
- Decision input: build on R4 and align resource profiles with the Bangladesh Core IG from day one; it is cheap now and expensive later.

### E2. Open-source FHIR platforms

- CHECKED: Medplum is Apache 2.0; components: auth (OAuth, OpenID, SMART-on-FHIR), clinical data repository, FHIR API, SDK, admin app, bots, React component library. https://github.com/medplum/medplum
- CHECKED: Medplum hosted plans: Free (prototyping), Production from USD 2,000/month, Premium from USD 6,000/month, Enterprise custom; self-hosting support is listed under Enterprise; SOC 2 Type II, HITRUST e1 for the hosted platform. https://www.medplum.com/pricing
- CHECKED: Medplum's compliance documents "apply to the Medplum hosted environment"; self-hosting is supported but compliance is then yours. https://www.medplum.com/docs/compliance/hipaa
- CHECKED: HAPI FHIR is Apache 2.0; structure modules for DSTU2, DSTU3, R4, R4B, R5; no R6 module. https://github.com/hapifhir/hapi-fhir Docs currently at 9.2.0: https://hapifhir.io/hapi-fhir/docs/introduction/versions.html
- UNCHECKED (memory): Medplum is TypeScript / Node + PostgreSQL + Redis; HAPI is Java.

### E3. Bangladesh medicine database

- CHECKED: The Bangladesh Core IG defines a "DGDA Drug Registry" code system (canonical https://fhir.dghs.gov.bd/core/CodeSystem/dgda-drug-registry) with two concept classes, Drug (finished products by DAR number and trade name) and Ingredient. Codes are not in the IG; they are kept on the national OCL terminology server https://tr.ocl.dghs.gov.bd and mapped to ICD-11. Data ownership: DGDA. No licence is named. https://fhir.dghs.gov.bd/core/CodeSystem-dgda-drug-registry.html
- UNCHECKED: a search snippet of the same code system gave a count of 39,196 entries. Whether the OCL server is open to private companies is unknown; ask DGHS MIS.
- CHECKED: MedEx terms: viewing, printing or downloading is "for personal, non-commercial use only"; "extracting, collecting, or harvesting data from our website without our express written consent" is prohibited, bots and crawlers named; legal action reserved. No API or licensing programme on the page. https://medex.com.bd/terms-of-use
- UNCHECKED: MedEx is a product of Ology Limited; scraped MedEx datasets on GitHub and Hugging Face exist and show no permission. Do not use them.
- UNCHECKED: DIMS (ITmedicus / TWgBD) lists 28,000+ brands and 2,228+ generics in its app; no public API or data licence found. A written licence request to MedEx (Ology) and ITmedicus is the lawful route.

### E4. Drug-interaction data usable outside the US

- UNCHECKED (search snippet of NLM's FAQ): RxNav's drug-drug interaction API was discontinued on 2 January 2024; the rest of RxNav still runs.
- CHECKED: DrugBank release 5.1.22 (27 Jun 2026): academic datasets are CC BY-NC 4.0 and their downloads are "temporarily paused"; only the vocabulary and structures sets are CC0; commercial use and the Clinical API (which includes an interaction checker) go through sales. https://go.drugbank.com/releases/latest
- UNCHECKED (memory): other commercial sources that license internationally: Wolters Kluwer Medi-Span / Lexicomp, First Databank, Vidal, BNF (via NICE / Pharmaceutical Press). Open: DDInter 2.0 (research database; licence to be confirmed before commercial use), openFDA drug labels (US label text, public domain), WHO ATC/DDD index (classification, not interactions).
- All of these key on generic ingredients, so the product needs its own mapping from Bangladesh brand names (DGDA / MedEx / DIMS) to ingredients before any interaction check can work.

---

## Open questions this research could not close

1. Which LiveKit, Agora, Daily and ZEGOCLOUD edge locations actually serve Bangladesh mobile networks, and the measured latency and loss from Grameenphone, Robi and Banglalink. Needs a real test call, not a web page.
2. Real Bengali accuracy on consultation audio with code-switching. Needs the blind test in D2.
3. Whether a private company can read the DGHS OCL terminology server and under what terms.
4. Vonage pricing and HIPAA scope (page blocked), Google STT and Azure Speech prices (pages did not render), Daily region list (404).
5. Whether the incoming-call library chosen survives the low-end Android phones in scope (OEM battery killers are not covered by any page read).
