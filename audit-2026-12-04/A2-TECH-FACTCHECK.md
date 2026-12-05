# A2. Technical fact-check of the chosen stack (4 Dec 2026)

Method: versions from the GitHub releases API, PyPI, pub.dev, Packagist, npm, the Flutter release index and the Hugging Face API, all pulled 4 Dec 2026; docs from vendor pages. Searches were generic: no client, product or person names. Verdicts: **CONFIRMED** = the primary source says it; **CHANGED** = it differs from R2/R4/ANSWERS or adds a material caveat; **NOT FOUND** = the source is silent; **ESTIMATE** = my arithmetic.

---

## Changes that matter (most severe first)

1. **Recording at scale breaks on CPU and storage.** Composited "RoomComposite" recording takes **one room per Egress instance** (minimum 4 CPUs, 2-6 used). Track egress does not transcode: "hundreds" per instance. At the default 720p30 preset a 15-minute call is **~352 MB**; at 1,000 calls/day the 5-year plateau is **~643 TB raw** (audio-only ~13 TB). Record **per track**, compose only on request, and make video bitrate and video retention admin settings now.
2. **No commercial modern-GPU hosting is confirmed inside Bangladesh.** The only in-country GPU cloud found is the government National Data Centre facility (14 Jan 2026): "more than 20 NVIDIA Volta" GPUs for research, company access unclear, no price. InterCloud lists a "GPU Cluster" with no detail. The "no foreign AI on patient speech" rule therefore means **buying a GPU server and colocating it in a BD data centre**: capital spend with a lead time and its own budget line.
3. **Self-hosted Bangla speech-to-text is plausible but unproven.** Best open figure: Meta Omnilingual ASR 7B LLM-ASR, **ben_Beng CER 2.8** (character error, Meta's own test set), Apache 2.0, ~17 GiB VRAM, no streaming. Long-form real Bangla is far worse: a Whisper fine-tune scores **34.07% WER**, Hishab TITU 50.67% (Bengali-Loop, Feb 2026), and TITU is **CC BY-NC** anyway. No code-switched or medical Bangla benchmark exists. Use it for doctor-reviewed drafts only, after a blind test.
4. **The LiveKit Flutter SDK provides no CallKit and no Android call foreground service.** Its README covers iOS background audio only. CallKit/PushKit and the Android foreground service with a full-screen intent are app-side work (for example `flutter_callkit_incoming` 3.1.6, published 22 Sep 2026). Two CallKit audio-session issues are still open on the SDK (30 Sep and 27 Nov 2026). Plan these hours into the Flutter scope and into the two-phone trial.
5. **Agora cannot meet "media stays on our servers in Bangladesh".** Its public docs offer no self-hosted real-time media. Server Gateway is self-hosted but transmits "using the Agora SDRTN®". Media zones are Global, CN, NA, EU, "Asia, excluding Mainland China", JP and IN, with **no Bangladesh zone**; only recording runs on-premise. In the trial Agora is a quality benchmark, not a launch option. An enterprise private deployment via sales: NOT FOUND publicly.
6. **The PHP LiveKit package is thin but usable.** `agence104/livekit-server-sdk` is community-maintained (92 stars, 3 open issues). Its last tag is **1.3.5 (11 Mar 2026)**, and later commits (protocol v1.50.4, protobuf 5, Sep 2026) are untagged. It has tokens, RoomService, Egress, Ingress and a webhook receiver, but no AgentDispatch or SIP service clients. Use it for tokens and webhooks, pin a commit, and start Egress/agents from the Python service.
7. **Start on Laravel 13, not 12.** Laravel 12 bug fixes ended **13 Aug 2026** (security fixes until 24 Feb 2027). Laravel 13.45.0 needs PHP 8.3+. Use Inertia **v3** (3.11.0; v2 is now the "legacy" tag). Reverb needs `ext-uv` past ~1,000 connections, plus open-file, nginx and supervisor tuning.
8. **CocoaPods trunk was scheduled to go read-only on 2 Dec 2026** (the blog's plan, "not set in stone"; I did not confirm it happened). Every Flutter iOS plugin must support Swift Package Manager to keep receiving updates. LiveKit (`ios/livekit_client/Package.swift`) and flutter_webrtc both ship SPM manifests. Check every other plugin before you pick it.
9. **SSLCommerz v4 documents no tokenisation, no recurring billing and no split payout.** It documents refund, IPN, validation, EMI and sandbox. The refund and refund-query APIs require your **public IP to be registered on the live system**. Design for prepaid packages, with doctor payouts as a separate back-office flow, and ask for the split/payout capability in writing.
10. **The DGHS Bangladesh Core FHIR IG is v0.5.0 (15 Oct 2026), "Trial Use", R4, package `bd.fhir.core`, with no 1.0 yet.** It has no profiles for Appointment, Consent, DocumentReference, Composition or telemedicine encounters. Store FHIR-shaped JSONB in PostgreSQL, map and validate on export, and expect the IG to keep changing (17 versions in 14 months).

---

## Claim table

| # | Claim (source of claim) | Verdict | Primary source, version / date | Impact |
|---|---|---|---|---|
| 1 | Flutter stable is 3.50.1, Dart 3.14.0 (R2) | CONFIRMED | releases_linux.json: 3.50.1, 20 Nov 2026 | None |
| 2 | Laravel current (ANSWERS assumes ERP pattern) | CHANGED | laravel/framework v13.45.0 (1 Dec 2026); laravel.com/docs/13.x/releases: L13 PHP 8.3-8.5, security to 17 Mar 2028; L12 bug fixes ended 13 Aug 2026 | Start on L13 |
| 3 | Inertia React adapter | CONFIRMED (v3) | npm @inertiajs/react latest 3.11.0 (2 Nov 2026), legacy 2.3.29; inertia-laravel v3.8.0 (23 Nov 2026) | Use v3 from day one |
| 4 | Laravel Reverb fits the realtime need | CONFIRMED with caveat | laravel/reverb v1.14.0 (17 Nov 2026); docs.laravel.com 13.x/reverb: `stream_select` "typically limited to 1,024 open files", use `ext-uv`; scale out via Redis pub/sub (`REVERB_SCALING_ENABLED`); long-running, restart on deploy | Ops checklist item, not a blocker |
| 5 | Horizon | CONFIRMED | laravel/horizon v5.52.0 (17 Nov 2026) | None |
| 6 | LiveKit server self-host, Apache 2.0 | CONFIRMED | github.com/livekit/livekit v1.13.11 (25 Oct 2026), Apache-2.0 | None |
| 7 | LiveKit Flutter SDK, official, all platforms (R2) | CONFIRMED | livekit_client 2.14.0 (pub.dev 19 Nov 2026); iOS min 12.1 | None |
| 8 | Flutter SDK covers CallKit / background / Android FGS (ANSWERS J3) | CHANGED | README: background audio via `UIBackgroundModes audio`; no CallKit; Android FGS mentioned only for screen share (`flutter_background`); open issues on iOS audio session with CallKit (30 Sep, 27 Nov 2026) | App-side native work; test on low-end Android and real iPhones |
| 9 | Egress records to S3-compatible storage | CONFIRMED with caveat | docs.livekit.io/transport/media/ingress-egress/egress/outputs.md: "any S3-compatible storage provider", MinIO named; `endpoint` "must start with https://"; `force_path_style: true` for non-AWS; Egress v1.15.0 (6 Oct 2026) | Local MinIO/Ceph works; it needs TLS |
| 10 | Composite recording is cheap to run | CHANGED | docs.livekit.io/transport/self-hosting/egress.md: min 4 CPU/4 GB; RoomComposite 2-6 CPUs; "Each instance can record one room at a time"; Track egress "hundreds" per instance | Use per-track recording (see Storage maths) |
| 11 | Agents (Python) silent transcriber participant | CONFIRMED | livekit-agents 1.9.1 (PyPI 2 Dec 2026); docs.livekit.io/reference/recipes/transcriber.md (STT-only, no LLM/TTS); repo example `multi-user-transcriber.py` = one session per participant | Fits the design |
| 12 | Agents can use a self-hosted STT | CONFIRMED (custom work) | docs.livekit.io/agents/models/stt.md: no self-hosted plugin listed; "implement the STT node"; `StreamAdapter` + VAD for non-streaming models such as Whisper | You write the adapter to your own GPU server |
| 13 | PHP SDK agence104, PHP 8.1+ (ANSWERS J2) | CONFIRMED / CHANGED scope | packagist 1.3.5 (11 Mar 2026), `php ^8.1`; repo src: AccessToken, RoomService, Egress, Ingress, WebhookReceiver, RoomAgentDispatch, SIPGrant; last commit 3 Sep 2026; README labels it "PHP (community)" | See Change 6 |
| 14 | Agora has no self-hosted call media, only recording (ANSWERS J3) | CONFIRMED | docs.agora.io/en/realtime-media/rtc-server-sdk.md (Server Gateway uses SD-RTN); .../network-geofencing.md (zones list, no BD); docs.agora.io/en/realtime-media/on-premise-recording.md | Agora breaks F3/E1 |
| 15 | Whisper large-v3 weak on Bangla (R2) | CONFIRMED (vendor-run figure) | elevenlabs.io/speech-to-text/bengali: Whisper large-v3 FLEURS WER 89.4% (vendor benchmark, method not given); turbo has no Bengali figure | Do not use zero-shot Whisper |
| 16 | Omnilingual ASR: no Bengali figure, 40 s limit (R2) | CHANGED | github.com/facebookresearch/omnilingual-asr: per-language CSV ben_Beng CER 2.8; "Unlimited" LLM variants (0.2.0, 22 Dec 2025); 7B ~17 GiB, RTF ~0.09 on A100; Apache 2.0; no streaming | Top blind-test candidate |
| 17 | IndicConformer / IndicWhisper Bengali | CONFIRMED (Indian data) | github.com/AI4Bharat/vistaar: IndicWhisper Bengali WER Kathbath 16.6, FLEURS 20.9, CommonVoice 24.7, IndicTTS 18.8, MIT; HF ai4bharat/indic-conformer-600m-multilingual MIT | Second candidate; Indian accent and read speech |
| 18 | Hishab TITU-BN is non-commercial (R2) | CONFIRMED | HF hishab/titu_stt_bn_conformer_large licence `cc-by-nc-4.0` | Excluded |
| 19 | Long-form Bangla WER and diarisation (R2) | CONFIRMED | arxiv.org/abs/2602.14291 (15 Feb 2026): Whisper fine-tune 34.07% WER; pyannote 40.08% DER; 158.6 h | Realistic floor today |
| 20 | Code-switched Bangla-English benchmark | NOT FOUND | Search: only a synthetic disfluency corpus (WILDRE 2026) and a metric paper (arXiv 2611.15691), no WER table for real speech | You must build your own test set |
| 21 | pyannote current, licence | CONFIRMED | pyannote.audio 4.2.0 (3 Dec 2026), code MIT; community-1 model CC-BY-4.0, gated on HF; "precision-2" runs on pyannoteAI servers | Use community-1 locally; precision-2 sends audio abroad |
| 22 | Open-weight LLM for notes | CONFIRMED (current set) | HF cards: gemma-4 (Apache-2.0, "pre-trained on 140+ languages"; E2B to 31B); medgemma-2-26B-A4B-it ("Dec 3, 2026: Initial release", Gemma 4 base, 3.8B active, HAI-DEF terms, English evals); Qwen4-35B-A3B (3 Dec 2026, Apache-2.0, no language list) | No Bangla clinical benchmark: test first |
| 23 | GPU hosting inside Bangladesh | CHANGED (R4 implied "GPU listed") | thedailystar.net 14 Jan 2026: NDC GPU cloud, ">20 NVIDIA Volta", research; intercloud.com.bd: "GPU Cluster" menu only | Buy and colocate |
| 24 | DGHS Bangladesh Core IG exists (R2) | CONFIRMED | fhir.dghs.gov.bd/core/: v0.5.0, Informative, maturity 1, R4 4.0.1, generated 2026-10-15, package bd.fhir.core; history.html: 17 versions since 2 Oct 2025, all Trial Use; sandbox sandbox.fhir.dghs.gov.bd/fhir | Align profiles, but do not hard-code |
| 25 | PHP FHIR library | CONFIRMED (optional) | packagist dcarbone/php-fhir v4.3.1 (22 Nov 2026), PHP >=8.1: XSD-based generator, R4/R4B/R5, optional profile classes from IG packages, pre-built `php-fhir-generated` | Use at export time only |
| 26 | SSLCommerz refunds via API (R4) | CONFIRMED with caveat | developer.sslcommerz.com/doc/v4/: refund initiate + status on `merchantTransIDvalidationAPI.php`; "Your Public IP must be registered at SSLCOMMERZ Live System"; sandbox via developer.sslcommerz.com/registration/ | Fixed egress IP needed |
| 27 | SSLCommerz tokenised cards / recurring / split | NOT FOUND | Same page: absent; split only in marketing copy (R4) | Prepaid packages; payout off-platform |
| 28 | TURN over TLS 443 | CONFIRMED | docs.livekit.io/transport/self-hosting/deployment.md: embedded TURN; "a separate TURN domain and SSL cert"; `tls_port` 443 without a load balancer; UDP 443 option; L4 balancer only | Mandatory for BD mobile and office networks |
| 29 | Adaptive stream / simulcast / audio RED | CONFIRMED | docs.livekit.io/transport/media/advanced (read via search extract): simulcast on by default (3 layers), dynacast pauses unused layers, RED recommended on; Flutter README sample sets `adaptiveStream: true, dynacast: true` | Turn both on explicitly |
| 30 | Bangladeshi carrier specifics | PARTLY FOUND | ooni.org/post/2025-bangladesh-report: state-ordered mobile shutdown 18-28 Jul 2024 and later blocks of WhatsApp, Viber, Imo, Skype, Signal; no carrier-specific WebRTC block found | In-country media helps; still keep an audio-only and normal-phone-call fallback |
| 31 | Apple organisation needs D-U-N-S (R2) | CONFIRMED | developer.apple.com/support/D-U-N-S/: free; "up to 5 business days" from D&B, then "up to 2 business days" for Apple; email D&B after two weeks | Start once the legal entity (A1) is locked |
| 32 | Google health apps need an organisation account (R2) | CONFIRMED | support.google.com/googleplay/android-developer/answer/10788890 and /13628312 (D-U-N-S required) | Same D-U-N-S serves both |
| 33 | 12 testers / 14 days applies to org accounts | CHANGED | support.google.com/googleplay/android-developer/answer/14151465: 12 testers, 14 days, "personal accounts created after November 13, 2023"; silent on organisations | Does not apply (health apps must be organisations); still run a closed test |
| 34 | CocoaPods freeze | CONFIRMED (as a plan) | blog.cocoapods.org/CocoaPods-Specs-Repo/: read-only planned "December 2nd 2026", "not set in stone"; existing builds keep working | SPM-only plugin choices |

---

## Storage maths

Inputs (cited): composite preset H264_720P_30 = 3,000 kbps video, audio default 128 kbps Opus (docs.livekit.io/reference/other/egress/api). The LiveKit Flutter 720p publish preset caps video at 1,700 kbps; 540p at 800 kbps (client-sdk-flutter `video_parameters.dart`). ASSUMPTION: speech audio track ~32 kbps. Decimal units. A 5-year rolling window is 1,826 days; storage plateaus there.

| Recording mode | kbps | Per 15-min call | Per day at 1,000 calls | 5-year plateau (raw) |
|---|---|---|---|---|
| A. Composite 720p30 preset | 3,128 | 351.9 MB | 351.9 GB | **642.6 TB** |
| B. Two raw tracks at the 720p cap (ceiling; real mobile average is lower) | 3,464 | 389.7 MB | 389.7 GB | 711.6 TB |
| C. Composite custom 540p + 64 kbps audio | 864 | 97.2 MB | 97.2 GB | 177.5 TB |
| D. Audio only, two tracks | 64 | 7.2 MB | 7.2 GB | 13.1 TB |

Divide by 10 for 100 calls a day. Add about 1.5x for erasure coding and 2x again for a second site. Option A therefore needs about 1.9 PB of disk at year 5.

Compute (ESTIMATE): 1,000 calls × 15 min = 15,000 call-minutes a day. Spread over 12 busy hours, that is ~21 concurrent calls on average and ~40-60 at peak. Composite recording would need 40-60 Egress instances × 4 CPUs = **160-240 vCPU for recording alone**. Track egress needs a handful of instances.

Recommendation: record audio tracks always (small, and needed for the transcript). Record video as raw tracks at a capped bitrate. Compose a viewable file only when a patient or authority requests it. Make "video bitrate", "video retention" and "audio retention" admin settings (owner rule G2). This fits E1: the owner already treats video older than 7 days as request-only.

If end-to-end encryption is ever switched on, server-side recordings would need the room key. The behaviour is NOT FOUND in the docs (R2). Keep E2EE off, because the media server is your own in Bangladesh.

---

## Feasibility verdict on in-country AI

**Speech-to-text: feasible as a doctor-reviewed draft, not as an autonomous record. Not proven for code-switched clinical Bangla.**
- Candidates for a blind test on 30-50 consented, de-identified consultation clips: Omnilingual ASR 7B LLM-ASR (Apache 2.0, ben_Beng CER 2.8, eng_Latn CER 3.0, ~17 GiB), IndicConformer 600M multilingual (MIT), and a Whisper large-v3 fine-tune on Bangla (MIT base). Measure WER, medicine-name accuracy and English-term retention, not CER alone.
- Streaming: none of these is natively streaming. Use LiveKit Agents with VAD + `StreamAdapter`. Expect captions a few seconds late, which is acceptable for a silent note-taker.
- Diarisation is mostly unnecessary: each 1:1 participant arrives on its own track. pyannote community-1 (CC-BY-4.0) is needed only when two people share one phone. Its Bangla DER baseline is 40%.

**Note drafting LLM: feasible after the call (asynchronous), not in real time.** Feed it the transcript and draft the note in English for the doctor to sign. Candidates: Gemma 4 26B A4B / 31B (Apache 2.0) or MedGemma 2 26B A4B (HAI-DEF terms; the legal adviser must read them; English-centric evaluations). Qwen4-35B-A3B is one day old: re-check in Q1 2027.

**GPU need (ESTIMATE from cited sizes and speeds):**
- STT: faster-whisper large-v2 does 13 min of audio in 63 s fp16 (17 s batched) on an 8 GB RTX 3070 Ti. Omnilingual 7B runs at RTF ~0.09 on an A100. One 24-48 GB GPU should carry roughly 10-20 concurrent calls (two tracks, VAD-gated).
- LLM: a 26-31B model at 4-bit needs ~16-20 GB of weights plus cache, so it fits on one 48 GB card. BF16 (~52-62 GB) needs an 80 GB card.
- Pilot: **one server with a single 48 GB-class GPU** (or 2 × 24 GB) for STT + LLM. Add ~1 GPU per 10-20 extra concurrent calls.

**Where it can run:** no confirmed commercial modern-GPU rental in Bangladesh (see Change 2). The NDC's Volta GPUs (V100 generation, no BF16) are a research resource, and their use for production patient data would need a formal agreement. Realistic path: buy the server, colocate it in a Tier-III/IV BD facility, budget it, and order it before the real-patient phase.

**Overall:** the hard constraints are achievable with this stack. The in-country AI is a separate workstream with its own capital cost, test set and go/no-go gate. Until that gate passes, real patients get consultations without AI drafting (matches the E2 assumption in ANSWERS).

Open: Agora enterprise private deployment (sales only); streaming Bangla accuracy of any self-hosted model; real latency/loss from GP/Robi/Banglalink to a Dhaka SFU (the trial); retail GPU-server prices (page blocked).
