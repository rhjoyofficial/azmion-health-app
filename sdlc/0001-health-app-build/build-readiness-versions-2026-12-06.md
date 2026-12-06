# Build readiness: current versions (checked 6 Dec 2026)

Read only research for Stage 3a. Every number below was read on 6 Dec 2026 from an official source: the package registry (Packagist, npm, pub.dev, PyPI), the project's own GitHub or release feed, or the vendor's docs. Where a point could not be confirmed it says "not confirmed".

## Version table

| # | Item | Version | Released | Source | Note / constraint |
|---|---|---|---|---|---|
| 1 | PHP (latest) | 8.6.0 | 19 Nov 2026 | https://www.php.net/releases/ | Brand new. Laravel 13 support table lists PHP 8.3 to 8.5 only. Use **PHP 8.5.13** (19 Nov 2026) for this build. |
| 1 | PHP 8.5 line | 8.5.13 | 19 Nov 2026 | https://www.php.net/releases/ | Recommended runtime. Security support to 31 Dec 2029 (endoflife.date). |
| 1 | Laravel 13 minimum PHP | 8.3 | n/a | https://laravel.com/docs/13.x/releases | Laravel 13 requires PHP >= 8.3; supported 8.3 to 8.5. |
| 1 | Composer | 2.11.3 | 24 Nov 2026 | https://packagist.org/packages/composer/composer | Runs on PHP 7.2.5+. |
| 2 | Laravel framework | 13.45.0 | 1 Dec 2026 | https://packagist.org/packages/laravel/framework | Laravel 13 released 17 Mar 2026; bug fixes to Q3 2027, security fixes to 17 Mar 2028. Laravel 14 expected about Q1 2027 (annual cadence). |
| 2 | Laravel Horizon | 5.52.0 | 16 Nov 2026 | https://packagist.org/packages/laravel/horizon | Needs Laravel 12 or 13, PHP 8.2+. Redis queue driver only. |
| 2 | Laravel Reverb | 1.14.0 | 16 Nov 2026 | https://packagist.org/packages/laravel/reverb | Needs Laravel 12 or 13. Horizontal scaling uses Redis pub/sub. |
| 2 | Laravel Sanctum | 4.5.0 | 11 Nov 2026 | https://packagist.org/packages/laravel/sanctum | Mobile API tokens. Needs Laravel 12 or 13. |
| 2 | Pest | 5.3.7 | 16 Nov 2026 | https://packagist.org/packages/pestphp/pest | **Pest 5 needs PHP 8.4+.** Pest 4 line ends at 4.7.8 (3 Aug 2026, PHP 8.3+). |
| 2 | pest-plugin-laravel | 5.0.1 | 29 Jul 2026 | https://packagist.org/packages/pestphp/pest-plugin-laravel | Needs PHP 8.4+ and Laravel 13.23+. |
| 2 | Larastan | 3.16.0 | 4 Dec 2026 | https://packagist.org/packages/larastan/larastan | Supports Laravel 11.44+, 12.4+, 13. |
| 2 | PHPStan | 2.4.0 | 4 Dec 2026 | https://packagist.org/packages/phpstan/phpstan | Pulled in by Larastan. |
| 2 | Laravel Pint | 1.32.3 | 11 Nov 2026 | https://packagist.org/packages/laravel/pint | Needs PHP 8.3+. |
| 3 | inertiajs/inertia-laravel | 3.8.0 | 22 Nov 2026 | https://packagist.org/packages/inertiajs/inertia-laravel | Inertia 3 (major). Supports Laravel 11.35+, 12, 13. |
| 3 | @inertiajs/react | 3.11.0 | 2 Nov 2026 | https://www.npmjs.com/package/@inertiajs/react | Peer dependency React ^19. |
| 3 | React / react-dom | 19.3.1 | 14 Oct 2026 | https://www.npmjs.com/package/react | React 19 is the current major. |
| 3 | Vite | 8.4.1 | 2 Dec 2026 | https://www.npmjs.com/package/vite | Needs Node ^20.19 or >= 22.12. laravel-vite-plugin 3.2.1 and @vitejs/plugin-react 6.3.1 both need Vite 8. |
| 3 | TypeScript | 7.0.2 (latest), 5.9.3 (last 5.x) | 8 Jul 2026 (7.0.2) | https://www.npmjs.com/package/typescript | Big jump: TypeScript 7 is the "latest" tag. The Laravel React starter kit still pins **^5.7.2**. Stay on the starter kit's 5.x until we test 7. |
| 3 | Node.js LTS | 26.14.0 "Lithium" (Active LTS) | 30 Nov 2026 | https://nodejs.org/dist/index.json | Node 26 LTS since 28 Oct 2026, EOL 30 Apr 2029. Node 24.23.0 (Krypton) is the previous LTS. |
| 3 | Tailwind CSS | 4.3.5 | 6 Nov 2026 | https://www.npmjs.com/package/tailwindcss | The official React starter kit uses Tailwind 4 (via @tailwindcss/vite). |
| 3 | Laravel React starter kit | main branch, updated 2 Dec 2026 (GitHub tags stale at v1.0.1, Feb 2025) | 2 Dec 2026 | https://github.com/laravel/react-starter-kit | Active. Ships: Laravel ^13.17, PHP ^8.3, Inertia 3, React ^19.2, Tailwind 4, TypeScript ^5.7.2, Fortify (auth), Wayfinder (typed routes), Larastan, Pint, PHPUnit ^12.5 by default. Its `vite` is aliased to `@voidzero-dev/vite-plus-core` (Vite 8 build). Install through `laravel new`, not from a tag. |
| 4 | PostgreSQL | 18.7 (recommended), 19.0 (newest) | 18.7: 9 Nov 2026; 19.0: 19 Nov 2026 | https://www.postgresql.org/support/versioning/ | PG 19 is 2 to 3 weeks old (x.0). PG 18 supported to 14 Nov 2030. Safer start: 18.x; move to 19 after 19.1 or 19.2. |
| 4 | Redis | 8.12.1 | 4 Dec 2026 | https://github.com/redis/redis/releases | Redis 8.x is tri-licensed RSALv2 / SSPLv1 / **AGPLv3** at your choice (README). |
| 4 | Valkey | 9.2.1 | 26 Nov 2026 | https://github.com/valkey-io/valkey/releases | BSD 3-Clause. Linux Foundation fork of Redis 7.2.4. |
| 5 | MinIO community edition | Last release RELEASE.2025-10-15T17-29-55Z (source only) | 16 Oct 2025 | https://github.com/minio/minio | **Repo archived, "no longer maintained".** No community binaries or Docker images since Oct 2025 (last image 2025-09-07 per community mirrors). AGPLv3. Vendor points to paid AIStor / "AIStor Free". Do not use. |
| 5 | Garage | 2.6.0 (stable), 3.0.0-beta1 | 24 Nov 2026 | https://git.deuxfleurs.fr/Deuxfleurs/garage/releases | AGPLv3, light, single binary, built for small self-hosted clusters. Good fit for one VPS. |
| 5 | SeaweedFS | 4.56 | 30 Nov 2026 | https://github.com/seaweedfs/seaweedfs/releases | Apache 2.0. S3 gateway plus filer; more moving parts. |
| 5 | RustFS | 1.0.7 | 26 Nov 2026 | https://github.com/rustfs/rustfs/releases | Newer MinIO-style server; 1.0 line only since Oct 2026. Licence not checked here. |
| 5 | Ceph RGW | 21.2.0 "Umbrella" (stable) | 28 Oct 2026 | https://docs.ceph.com/en/latest/releases/ | Heavy; overkill for one server. Tentacle 20.2.5 also maintained. |
| 5 | LiveKit Egress storage support | n/a | n/a | https://github.com/livekit/egress (README) | Uploads to **any S3-compatible store** (custom `endpoint`), Azure, GCP, AliOSS, plus a backup storage target; or a mounted local volume. So Garage or SeaweedFS work through the S3 settings. |
| 6 | LiveKit server | 1.13.11 | 25 Oct 2026 | https://github.com/livekit/livekit/releases | Apache 2.0. |
| 6 | LiveKit Egress | 1.15.0 | 6 Oct 2026 | https://github.com/livekit/egress/releases | Talks to the LiveKit server through the same Redis. |
| 6 | livekit_client (Flutter) | 2.15.0 | 4 Dec 2026 | https://pub.dev/packages/livekit_client | Needs Dart >= 3.10, Flutter >= 3.38. |
| 6 | livekit-api (Python server SDK) | 2.0.1 | 18 Nov 2026 | https://pypi.org/project/livekit-api/ | Python >= 3.9. (Realtime `livekit` package 1.3.0, 16 Nov 2026.) |
| 6 | livekit-agents | 1.9.1 | 2 Dec 2026 | https://pypi.org/project/livekit-agents/ | **Python >= 3.10 and < 3.16.** (Context7 index still shows < 3.15, older.) |
| 6 | LiveKit PHP server SDK | agence104/livekit-server-sdk 1.3.5 | 11 Mar 2026 | https://packagist.org/packages/agence104/livekit-server-sdk | **Community, not official** (LiveKit README labels it "PHP (community)"). No official PHP SDK. Last release 9 months ago. Tokens are plain JWTs, so a thin own wrapper is an option. |
| 7 | Python | 3.14.10 (recommended), 3.15.2 (newest) | 25 Oct 2026 | https://endoflife.date/python | 3.15 is about 2 months old; agents allows it but plugin wheels may lag (not confirmed). Use 3.13 or 3.14. |
| 7 | FastAPI | 0.165.2 | 5 Dec 2026 | https://pypi.org/project/fastapi/ | **Needs Python >= 3.11.** Still 0.x: pin exact. |
| 8 | Flutter stable | **3.50.2** | 4 Dec 2026 | https://storage.googleapis.com/flutter_infra_release/releases/releases_windows.json | Yes, the PC's 3.50.2 IS the current stable. Beta is 3.51.0-0.3.pre. |
| 8 | Dart | 3.14.2 | 4 Dec 2026 | same feed | Bundled with Flutter 3.50.2. |
| 8 | Melos | 8.10.2 | 2 Dec 2026 | https://pub.dev/packages/melos | Dart ^3.9. Config lives in the root `pubspec.yaml` with a `workspace:` list (pub workspaces); globs allowed from Dart 3.11. |
| 8 | flutter_riverpod / riverpod | 3.5.0 | 6 Nov 2026 | https://pub.dev/packages/flutter_riverpod | Needs Dart ^3.12. |
| 8 | flutter_bloc / bloc | 9.1.2 / 9.2.2 | 25 Nov / 24 Nov 2026 | https://pub.dev/packages/flutter_bloc | Both actively maintained. Choice is ours (see watch-outs). |
| 8 | go_router | 18.1.5 | 30 Nov 2026 | https://pub.dev/packages/go_router | Needs Flutter >= 3.44. |
| 8 | dio | 5.11.1 | 4 Sep 2026 | https://pub.dev/packages/dio | |
| 8 | flutter_secure_storage | 11.2.0 | 16 Sep 2026 | https://pub.dev/packages/flutter_secure_storage | |
| 8 | local_auth | 3.0.2 | 9 Jul 2026 | https://pub.dev/packages/local_auth | Needs Flutter >= 3.38. |
| 8 | firebase_core | 5.2.0 | 16 Nov 2026 | https://pub.dev/packages/firebase_core | Needs Flutter >= 3.44. |
| 8 | firebase_messaging | 17.1.0 | 16 Nov 2026 | https://pub.dev/packages/firebase_messaging | Needs Flutter >= 3.44. |
| 8 | flutter_callkit_incoming | 3.1.6 | 22 Sep 2026 | https://pub.dev/packages/flutter_callkit_incoming | Most current CallKit (iOS) + full-screen call UI (Android) package. callkeep (Feb 2025) and flutter_callkeep (Jul 2024) look stale. |
| 8 | Android minimum (Flutter 3.50) | API 24 (Android 7.0) | n/a | https://docs.flutter.dev/reference/supported-platforms | Supported 24 to 37. |
| 8 | iOS minimum (Flutter 3.50) | iOS 15 | n/a | https://docs.flutter.dev/reference/supported-platforms | Supported 15 to 27. |
| 8 | Xcode for App Store uploads | Xcode 26+ with iOS 26 SDK | required since 28 Apr 2026 | https://developer.apple.com/news/upcoming-requirements/ | Needs a Mac (or a cloud Mac / CI). Not possible from the Windows PC. |
| 9 | Docker Desktop (Windows) | 4.101.0 | 30 Nov 2026 | https://docs.docker.com/desktop/release-notes/ | Needs: Windows 11 Pro/Enterprise/Education 23H2 (build 22631)+ or Win 10 22H2 (19045); 64-bit CPU with SLAT; **hardware virtualization ON in BIOS/UEFI**; WSL 2.1.5+; 8 GB RAM; LanmanServer service on Automatic. Hyper-V not needed for the WSL 2 backend. (Docker Engine 29.10.1 on servers.) |
| 10 | SSLCommerz API | v4 (doc "Version 4.00") | n/a | https://developer.sslcommerz.com/doc/v4/ | Sandbox init: `https://sandbox.sslcommerz.com/gwprocess/v4/api.php`; sandbox validate: `https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php`. Live: same paths on `securepay.sslcommerz.com`. |
| 10 | SSLCommerz PHP / Laravel library | SSLCommerz-PHP (updated Jun 2026), SSLCommerz-Laravel (README: "Laravel v5.6 to v10", last push Oct 2025) | n/a | https://github.com/sslcommerz | The official Laravel library is copy-paste code, not a Composer package, and says nothing about Laravel 11 to 13. Write our own small service class on the v4 HTTP API. |
| 11 | Mailpit | 1.34.1 | 30 Nov 2026 | https://github.com/axllent/mailpit/releases | Local mail catcher. |

## Watch out

1. **MinIO community edition is dead.** Repo archived, no community binaries or Docker images since Oct 2025, known CVEs left unpatched. Pick Garage 2.6.0 (simplest on one VPS) or SeaweedFS 4.56 (Apache 2.0). Egress works with either through its S3 `endpoint` setting.
2. **PHP 8.6 is too new for Laravel 13.** Laravel's own table lists 8.3 to 8.5. Use PHP 8.5.x. Use PHP 8.4+ anyway because **Pest 5 needs PHP 8.4+**.
3. **The React starter kit uses PHPUnit, not Pest, by default** (composer.json has phpunit ^12.5, no Pest). Adding Pest 5 is our own step.
4. **TypeScript 7 is now npm "latest"**, but the starter kit pins ^5.7.2. Do not let a blind upgrade move us to 7. Stay on 5.9.x until we have tested 7.
5. **Starter kit uses a renamed Vite package** (`vite` aliased to `@voidzero-dev/vite-plus-core`). Normal for this kit, but remember it when reading Vite docs or upgrading.
6. **Redis licence.** Redis 8 is RSALv2 / SSPLv1 / AGPLv3. Running it unmodified as a separate service in our own product is normally fine under AGPLv3, but **Valkey 9.2 (BSD 3-Clause) has no licence question at all**. Laravel queues, Horizon, cache and Reverb pub/sub speak the Redis protocol; Valkey compatibility with Horizon and with LiveKit's Redis use is likely but not confirmed for these exact versions. Test both before locking.
7. **PostgreSQL 19.0 is a fresh x.0 release.** Start on 18.7 unless we need something 19 adds.
8. **No official LiveKit PHP SDK.** The community one (agence104) last released Mar 2026. Option: generate access tokens with a standard JWT library and call the Twirp room/egress API ourselves.
9. **LiveKit Agents Python range is `>=3.10,<3.16`; FastAPI needs `>=3.11`.** Use Python 3.13 or 3.14 for one image that runs both.
10. **iOS builds need a Mac with Xcode 26+** (App Store rule since 28 Apr 2026). Plan a Mac, a cloud Mac or a hosted CI (for example Codemagic or GitHub macOS runners) before the iOS phase.
11. **Incoming call ringing on iOS.** CallKit ringing when the app is closed normally needs Apple **PushKit VoIP pushes** (APNs), not FCM; FCM covers Android. Not verified in this check: confirm against Apple and flutter_callkit_incoming docs at design time.
12. **Docker Desktop on this PC.** Earlier notes say BIOS virtualization is OFF and WSL is missing; both must be fixed before Docker works. Docker Desktop is free only for small businesses (under 250 staff and under USD 10 million revenue); this licence rule was not re-checked today.
13. **Melos 8 config sits in the root `pubspec.yaml`** under the pub `workspace:` key, not in a separate `melos.yaml`.
14. **Riverpod vs Bloc.** Both are current (Riverpod 3.5.0, flutter_bloc 9.1.2). This is a design choice, not a version question. Riverpod 3 needs Dart ^3.12 (fine on Flutter 3.50.2).
15. **SSLCommerz Laravel library is outdated** (Laravel 5.6 to 10, copy-in files). Build a small own client on the documented v4 endpoints and always confirm payment through the validation API on the server.
