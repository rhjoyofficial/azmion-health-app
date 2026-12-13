# Dorodi design system index (v0.3, 5 Dec 2026)

Figma file `ZwupI8SFRsgTUa8nXdtSSp` (https://www.figma.com/design/ZwupI8SFRsgTUa8nXdtSSp).
Owner of pages `02 Brand & Logo` and `03 Design System`: agent A4 (brand-design-system). Working name "Dorodi" (not cleared; keep it a variable in copy).

Read this file before you build any screen. Every id and key below was read back from the file on 5 Dec 2026.

## 1. Rules for every agent

1. **Instance, never copy.** Local components: `(await figma.getNodeByIdAsync(id))` then for a set pick the variant child by name (`set.children.find(c => c.name === 'Type=Primary, State=Default')`) and call `.createInstance()`. Same file, so `importComponentByKeyAsync` is not needed; keys are listed for other files.
2. **Text properties.** Set them with `instance.setProperties({'Label#43:0': 'Book now'})`. Resolve the key at runtime if unsure: `Object.keys(set.componentPropertyDefinitions).find(k => k.startsWith('Label'))`. Components with no text property (cards C5, Dialog, Toast, Medicine row, Consent block, 2FA block) are edited by changing the text layers inside the instance (load the font first). Banner and Call tile have TEXT properties since v0.3 (see section 9). Never detach.
3. **Icons.** Swap with the instance-swap property (`Icon#...`, `Leading icon#...`) using an icon component id from section 6. Recolour only by binding strokes to `icon/*` or `text/*` variables.
4. **Colours, spacing, radius.** Bind to variables (section 3). Spacing variables exist only for 2, 4, 8, 12, 16, 20, 24, 32, 40, 48, 64, 80. There is no 6, 10 or 56: binding a missing one silently gives 0. Use a raw value only when no token fits.
5. **Paint helper.** Use a white base colour when binding: `figma.variables.setBoundVariableForPaint({type:'SOLID',color:{r:1,g:1,b:1}},'color',v)`. A black base once rendered black before the binding resolved.
6. **Bangla screens.** Set text styles to `bn/*` on every Bangla text node. Hind Siliguri styles are `SemiBold` (no space); Inter is `Semi Bold`.
7. **Digits.** Latin digits by default, also inside Bangla text (DR-15). Dates DD/MM/YYYY. Money: the taka sign and Latin digits in every app and both languages, "300৳", "12,500৳" (amount first, then the taka sign, no space: Joy, 6 Dec 2026). "BDT" only in bank or finance export files (CSV, payout batch file).
8. **People.** Every doctor name in a design carries "Sample". No photo may suggest a real named doctor of the service.
9. **No em dash** in any text.
10. **Night theme.** Frames use Theme collection `VariableCollectionId:33:32`; set `frame.setExplicitVariableModeForCollection(collection, '33:1')` for Night. Light = `33:0`.
11. **Your own components.** If you need a component that is missing, create it on your own page with the prefix `local/` (for example `local/Queue ticket`), give it a description, build it from these tokens and instances, and list it in your hand-back so A4 can promote it. Do not add components to `03 Design System`.

### Which navigation belongs to which app

| App / surface | Top | Bottom / side |
|---|---|---|
| Patient app (mobile, Bangla first) | `Top bar / Mobile` (50:878) | `Bottom nav / Patient` (50:653): Home, Consults, Vault, Services, Me (Active=Me 74:65879; rebuilt by the lead 5 Dec to match spec PA-15) |
| Doctor app (mobile) | `Top bar / Mobile` (50:878) | `Bottom nav / Doctor` (50:834): Queue, Schedule, Inbox, Earnings, More |
| Doctor web console (desktop) | `Top bar / Web` Kind=Console (50:1211) | `Sidebar` App=Console (50:1141) |
| Admin web (desktop) | `Top bar / Web` Kind=Admin | `Sidebar` App=Admin |
| Public website | `Top bar / Web` Kind=Website | `Website / Footer` (55:1594) |

Do not use `legacy/Bottom nav (v0.1)` (6:292) or `App bar` (6:200) on new screens.

### Frame sizes

| Surface | Frame |
|---|---|
| Phone | 390 x 844 (status bar `Status bar` 6:170 on top) |
| Desktop web | 1440 x 900 |
| Prescription print | A4 595 x 842 (see `Example / A4 prescription` in C10) |
| App icon | 1024 x 1024 |

## 2. Pages and boards

| Page | Id |
|---|---|
| 02 Brand & Logo | `32:2` |
| 03 Design System | `1:2` |

Brand page boards (y = 0, 1600 wide): B1 Logo `37:36`, B2 Logo rules `38:100`, B3 App icons and splash `39:126`, B4 Colour `40:210`, B5 Typography `41:210`, B6 Photography `58:210` (holds Photo library `2:71`), B7 Icons, illustration, voice and accessibility `61:225`.
Brand masters (above the boards): logo/mark `35:336`, logo/wordmark `35:345`, logo/lockup `35:394`, app-icon `36:38`, splash `36:55`.

Design System page sections: Foundations `4:2`, Components (v0.1) `6:2`, Icons `42:14`, C1 Actions `43:14`, C2 Inputs `44:62`, C3 Selection `45:153`, C4 Display `48:193`, C5 Cards `49:344`, C6 Navigation `50:532`, C7 Data `51:851`, C8 Feedback `52:1105`, C9 Health `53:1192`, C10 Prescription A4 `54:1319`, C11 Website `55:1415`, P Patterns `57:1481` (List screen five states `57:1486`, Detail screen five states `57:1890`, Form validation + offline + permission prompts `57:2168`, iOS/Android notes + Night theme sample `57:2418`).

## 3. Variables

**Color** `VariableCollectionId:2:2` (mode Light `2:0`), primitives:
primary/900 `33:2`, primary/800 `33:3`, primary/700 `2:3`, primary/600 `2:4`, primary/400 `33:4`, primary/300 `33:5`, primary/200 `33:6`, primary/100 `2:5`, primary/50 `2:6`;
ai/700 `2:7`, ai/600 `2:8`, ai/100 `33:7`, ai/50 `2:9`; perk/700 `2:10`, perk/200 `2:11`, perk/100 `33:8`, perk/50 `2:12`;
danger/700 `33:9`, danger/600 `2:13`, danger/100 `33:10`, danger/50 `2:14`; warning/700 `2:15`, warning/100 `33:11`, warning/50 `2:16`;
success/600 `2:17`, success/100 `33:12`, success/50 `2:18`; info/600 `2:19`, info/100 `33:13`, info/50 `2:20`;
ink/900 `2:21`, ink/700 `2:22`, ink/500 `2:23`, ink/300 `2:24`, ink/100 `33:14`; line/300 `33:15`, line/200 `2:25`; bg/100 `2:26`, bg/50 `2:27`; white `2:28`, black `33:20`;
night/900 `2:29`, night/800 `33:16`, night/700 `2:30`, night/600 `33:17`, night/500 `33:18`, night/300 `33:19`.

**Size** `VariableCollectionId:2:31` (mode Default `2:1`):
space/2 `33:21`, space/4 `2:32`, space/8 `2:33`, space/12 `2:34`, space/16 `2:35`, space/20 `33:22`, space/24 `2:36`, space/32 `2:37`, space/40 `33:23`, space/48 `2:38`, space/64 `2:39`, space/80 `33:24`;
radius/4 `33:25`, radius/8 `2:40`, radius/12 `2:41`, radius/16 `2:42`, radius/24 `33:26`, radius/pill `2:43`;
size/touch-min `33:27` (44), size/icon `33:28` (24), size/icon-sm `33:29` (20), size/border `33:30`, size/focus-ring `33:31`.

**Theme** `VariableCollectionId:33:32` (Light `33:0`, Night `33:1`), use these in screens:
surface/page `33:33`, surface/card `33:34`, surface/raised `33:35`, surface/sunken `33:36`, surface/primary `33:37`, surface/primary-subtle `33:38`, surface/danger `33:39`, surface/danger-subtle `33:40`, surface/ai-subtle `33:41`, surface/overlay `33:42`;
text/primary `33:43`, text/secondary `33:44`, text/muted `33:45`, text/disabled `33:46`, text/on-primary `33:47`, text/link `33:48`, text/danger `33:49`;
icon/default `33:50`, icon/primary `33:51`; border/default `33:52`, border/strong `33:53`, border/focus `33:54`, border/danger `33:55`.
(All ids are `VariableID:<id>`.)

## 4. Text and effect styles

All ids are `S:<hash>,` as returned by the API (keep the trailing comma when you pass the id).

| Style | Font | Id hash |
|---|---|---|
| en/hero | Inter Bold 56 | 93171bcbb95526e5e9c56abfbb1da2998008c294 |
| bn/hero | Hind Siliguri Bold 56 | 0efe3a1b6fbd61b3e0c3afd45d2b9520abd17b94 |
| en/title | Inter Bold 36 | a93d10b0255643c43627d2ea08b9769de1514971 |
| bn/title | Hind Siliguri Bold 36 | 7938f81b4663fa23af8cdd8593511a7d31c55009 |
| en/display | Inter Bold 32 | 76f1ca152cf1a1cb6071b1c5340875a80957446c |
| bn/display | Hind Siliguri Bold 32 | 5d0180b7be76c835927d4fe4cae87d640cb79378 |
| en/h1 | Inter Semi Bold 24 | 80a45c3aae65481c3990ac9afac1c6d848a9ea78 |
| bn/h1 | Hind Siliguri SemiBold 24 | fc92714bc105122a476b7b102ea10a1f4395f1a6 |
| en/h2 | Inter Semi Bold 20 | 512cfe47824b9bcdc6892eaa924e5f2e021f31b9 |
| bn/h2 | Hind Siliguri SemiBold 20 | 5ad885efecec6b8f51dbb45f3f1abca27da82987 |
| en/body-l | Inter Regular 18 | 82e462c899204c79fb07791b049c4d46e5e851fd |
| bn/body-l | Hind Siliguri Regular 18 | 69fdb508beba9e2c381e4f2b354b26793d842393 |
| en/body-l-strong | Inter Semi Bold 18 | ddf74728f86adb5203754bc9bdd52a07540ed6d7 |
| bn/body-l-strong | Hind Siliguri SemiBold 18 | 3df3ffce8966055b98bb4cb7bd1f6cc2d2b7a208 |
| en/body | Inter Regular 16 | 266e8445aaffaf0c561bceed0369b71bd621e0d1 |
| bn/body | Hind Siliguri Regular 16 | 60c9254dd0b249e6500d3b1a0d4dbe03e5b9075a |
| en/body-strong | Inter Semi Bold 16 | 6183bcbf3bc12ae6986513b46e264d06d9a9c066 |
| bn/body-strong | Hind Siliguri SemiBold 16 | 5c1316ab8debc8feedad2889d01995dbab18de1c |
| en/caption | Inter Medium 14 | 1ec7bcac29107e613d47ddb8bf69024884b4524c |
| bn/caption | Hind Siliguri Medium 14 | b8d3f433615e589940ce2ace29feabe90d5ee418 |
| en/caption-regular | Inter Regular 14 | 2be54c1f9a2064c1fa297e5058170b3bc665672f |
| bn/caption-regular | Hind Siliguri Regular 14 | 265f982985142bfc1d72c39541d9c397a87c5f9e |
| en/small | Inter Medium 12 | 8d79ae19f8affaf864f379a9abfe8854cd48404e |
| bn/small | Hind Siliguri Medium 12 | 13b8834cc81e4fd7fdd885f78d8bf1c1791219a5 |
| en/button | Inter Semi Bold 16 | 9403838647ed86797f2a4f7698d17ccf946ab506 |
| bn/button | Hind Siliguri SemiBold 16 | 7abdeecfb6cf779e99bd2d1b09cb56f5c5b77ac0 |
| en/label | Inter Semi Bold 14 | c0f353442347a1036ec9215bd9535f148e32bda6 |
| bn/label | Hind Siliguri SemiBold 14 | 3ca61cb069bf4f89bf555b7528fee92281f8cf87 |
| en/overline | Inter Semi Bold 12 | 7b6e48c2dd2b5d0b6297bb01c11224f9ed82a189 |
| en/mono | JetBrains Mono Medium 13 | 630872435942e4d497ab067e48dd71894e1a9088 |
| en/web-display | Inter Extra Bold 64 | 6cd161f45dc7b0aca6efd3352747f4da03f4ead9 |
| bn/web-display | Hind Siliguri Bold 60 | c5871e947fe388a819e8975ddbb7fa474778bc51 |
| rx/heading | Inter Bold 14 | cb13b1abd89fdee9d445245b73cd28015da25005 |
| rx/drug | Inter Bold 12 | 62bb8bfbfdad8210100c61d89d1c37f2198e3420 |
| rx/body | Inter Regular 11 | 699968df68c7517e7a61001f9044d395c411d9ea |
| rx/bn-body | Hind Siliguri Regular 11 | 659e757319061dac73a1d9f8a6c088b4787574cc |

Effect styles: elevation/1-card `0afc68085920e7e777650f4ccfafac229442c8e8`, elevation/2-raised `f61d90bc5cf5a5c96f6336e0b55d161f157b4c4e`, elevation/3-modal `ecfa9558c1a87a1af3354a1f3f9687edeb3aae6c`, focus/ring `e459b52b3e86d740a072faab1dbcc4e22b2295ba`.

## 5. Components

Count: 64 component sets (60 active + 4 legacy) with 336 variants (317 active), 17 single components, 71 icons, 5 brand sets with 21 variants. Every active component has a description in Figma.
Property notation: variant axes `Axis=A|B`; TEXT and other properties with their full key. `B:` boolean, `I:` instance swap.

### v0.1 sets (Components frame 6:2)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Badge | 6:90 | 96b61af848318e301689e42377b52756a8d9176f | 11 | Tone=Neutral, Verified, AI, Perk, Danger, Warning, Success, Info, Sample, Assisted, Follow-up | Label#6:11 |
| Consent row | 6:136 | d53e93175e115425f53161faed0e6ddbb50805ee | 2 | Checked=Yes, No | |
| Language toggle | 6:152 | 097a32f3e2448fb146f752d2ce2e9de5749313b1 | 2 | Lang=BN, EN | |
| Status bar | 6:170 | 0412bbcbd9b630e2a5671c824335fc39dc2c2d3d | 2 | Mode=Light, Dark | |
| App bar | 6:200 | 87e0963c9deea1f151a29ae879ebba33df994c6b | 2 | Type=Home, Inner | |
| Alert | 6:335 | daed7cee941bb048d52194909c85816f3b697836 | 5 | Tone=Danger, Warning, Info, AI, Success | |
| Doctor card (single) | 6:357 | 6277defd0e742437e00b695e2abf766aaef0b9dc | 1 | | |
| Call control | 6:394 | 04c074af827de6ad98cbe9555eafc94db10d8726 | 9 | Kind=Mic, Camera, Share, Chat, End, Mic off, Camera off, Speaker, Speaker off | |
| Rx list tag | 6:410 | 2a7059bc61d655d709cfbf4e2ff220b00d1b32e5 | 5 | List=O, A, B-1, B-2, Blocked | |
| legacy/Button (v0.1) | 6:39 | 1b917ea34bb396dc1321e1ae987a3f26c8d95250 | 10 | do not use | Label#6:0 |
| legacy/Chip (v0.1) | 6:100 | fe34bae6feeb4897c612296419b8470a1ed43cba | 2 | do not use | Label#6:21 |
| legacy/Input (v0.1) | 6:122 | 64f2ececb4374b1a9c0edbc1350fae28fb1028cb | 3 | do not use | |
| legacy/Bottom nav (v0.1) | 6:292 | 282ee243e6b57228307a7212ca92fef4c294ce61 | 4 | do not use | |

### C1 Actions (43:14)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Button | 43:149 | 05da94a49c260c5e4e7c18fb8c46d745bf62032b | 25 | Type=Primary, Secondary, Ghost, Danger, AI; State=Default, Pressed, Focus, Disabled, Loading | Label#43:0, B:Leading icon#43:26, I:Icon#43:52 |
| Button small | 43:210 | dd7a581c23bf64fcc9d8675e1188f7db831a747a | 15 | Type=Primary, Secondary, Ghost, Danger, AI; State=Default, Hover, Disabled | Label#43:78, B:Leading icon#43:91, I:Icon#43:104 |
| Icon button | 43:291 | dacd903a2a8f6c448579992434f3e1ae18205dbd | 16 | Style=Filled, Tonal, Ghost, Danger; State=Default, Pressed, Focus, Disabled | I:Icon#43:117 |

### C2 Inputs (44:62)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Text field | 44:360 | 881bcb884092e3337d8a68f156f8ccbaa7daea37 | 30 | Kind=Text, Phone, Search, Select, Date, Time; State=Default, Focus, Filled, Error, Disabled | edit text layers |
| Textarea | 44:396 | 11fed58f30efc28c0304c7292c4c7d547a0109d2 | 5 | State=Default, Focus, Filled, Error, Disabled | Counter#76:0 (Focus, Filled, Error only; Default and Disabled show a fixed 0/500) |
| OTP input | 44:457 | 361371acbed1164c76feb2273d04cbeeed74c7be | 4 | State=Empty, Typing, Filled, Error | |
| PIN input | 44:486 | e3e0f92fcf67fa1e5469089330971b82b6e921aa | 4 | State=Empty, Partial, Full, Error | |
| File upload | 44:550 | c48a7b315df80300c64a10124d688bdd4d63aaa1 | 5 | State=Idle, Uploading, Compress preview, Done, Error | |

### C3 Selection (45:153)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Checkbox | 45:210 | 250ce2ec156f4c341898e594f7cabc780a6610ef | 12 | Checked=Off, On, Mixed; State=Default, Focus, Disabled, Error | Label#45:0 |
| Radio | 45:238 | 8c47416969326eef25241b9e73a40fd89eb1f655 | 6 | Selected=Off, On; State=Default, Focus, Disabled | Label#45:13 |
| Switch | 45:251 | bd2b741a9e6b34aa56d1a8b7fa24de1b1c2047ae | 4 | On=Off, On; State=Default, Disabled | |
| Segmented control | 45:273 | e6b93380d61b488ada0743b05011522f09c8a31d | 3 | Selected=First, Second, Third | |
| Tab item | 45:298 | 95ef724fa74c0a9bc9c26ac35c859212d7ad9da6 | 4 | State=Default, Selected, Focus, Disabled | Label#45:20, Count#76:6 |
| Tabs (single) | 45:299 | 741848545fe508ae86670af210e5d6f2a15fac0c | 1 | | |
| Filter chip | 45:328 | d5857be625c365dade4ef34c3f8386e6375ad7b8 | 4 | State=Default, Selected, Focus, Disabled | Label#45:25 |
| Stepper | 45:357 | 79d72bc795bf283d550045cf21f54575bfb33e9d | 4 | Step=1, 2, 3, 4 | |
| Progress | 45:367 | 4332de616b67b36e03df2b8017404ceac0e53dbb | 2 | Kind=Bar, Ring | |
| Profile completeness (single) | 45:368 | 5e30b7ffb34b89ec21641d0856800bb9e1cb0eec | 1 | | |

### C4 Display (48:193)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Avatar | 48:261 | 967c4cc0adac0cb41468f37f7b1f28b6813a0e7b | 6 | Size=S, M, L; Kind=Photo, Initials | Initials#48:0 (photo: swap the fill imageHash) |
| List item | 48:352 | 4f039a54a8221a8cb82d117b6b09b5823985ba4a | 8 | Kind=Navigation, Toggle, Value, Two-line; State=Default, Pressed | Title#48:7, Subtitle#48:16, I:Leading icon#48:25 |
| Chat bubble | 48:371 | a2a6d547c136646f49c94a328f25aead4a2b11d2 | 6 | From=Patient, Doctor, AI, System; Side=Me, Other (Patient+Me, Patient+Other, Doctor+Me, Doctor+Other, AI+Other, System+Other) | Message#48:34 |
| Timeline item | 48:398 | b51c5d2c34a6bd9173b85423a9e49ec5dbe364bf | 3 | State=Done, Current, Upcoming | Title#48:39, Meta#48:43 |
| Notification item | 48:437 | 030f05889e61c2bf5b3880961e0b67da1878e628 | 2 | Read=No, Yes | Title#48:47, Body#48:50 |
| Rating stars | 48:510 | 8d123665b231b37b9761f896632dcc7c838ee3bb | 6 | Value=0, 1, 2, 3, 4, 5 | |
| Review card (single) | 48:511 | 3712a88873a775c80f7bc98d21dc94278107af81 | 1 | | Name#48:53, Date#48:54, Review#48:55 |
| Stat tile | 48:556 | 313c10bc0f6c1fa5e5970fa44cf0379c7e2b1e14 | 3 | Trend=Up, Down, Flat | Label#48:56, Value#48:60, Delta#48:64 |
| Chart placeholder | 48:580 | 74a69b1111b648ad0720c79a82609d2e3995d785 | 3 | Kind=Bar, Line, Donut | |

### C5 Cards (49:344): no text properties, edit the text layers

| Name | Id | Key | Var. | Variant axes |
|---|---|---|---|---|
| Appointment card | 49:488 | 34d063dabd22b84eaa7d0c8692616d53746dde6f | 4 | Status=Upcoming, Now, Completed, Cancelled |
| Prescription card | 49:532 | 1d80057cd9aac6b5293e27cb07149c6ee9fc9510 | 2 | Follow-up=No, Yes |
| Vault item | 49:593 | 50edf3113d00861ef93f9e819a1417aec60ccf11 | 4 | Type=Report, Image, Prescription, Uploading |
| Order card | 49:661 | d04a00677e5c699af419068c5194e96543df7be4 | 4 | Status=Placed, On the way, Delivered, Cancelled |
| Payout card | 49:722 | e29ad1d9aa1c68ccc252aa4c940ed4daf7dc3267 | 3 | Status=Pending, Paid, On hold (amount as taka sign, e.g. the sign + 12,500, Latin digits) |
| Family member card | 49:767 | a455f1100d611cff0753d756ecf389c06f64310f | 3 | Role=Adult, Dependant, Caregiver |
| Perk tier card | 49:826 | cd565db4368c8b83c19ecc36f60ce034914a2937 | 3 | Tier=Not linked, Member, Plus |

### C6 Navigation (50:532)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Bottom nav / Patient | 50:653 | 65248ab2ffe781ca3a8c00470adce59ddaf26ffe | 4 | Active=Home, Doctors, Records, Family | Bangla labels |
| Bottom nav / Doctor | 50:834 | 86b47955c3563ce45756f49951aba50a28e895d3 | 5 | Active=Queue, Schedule, Inbox, Earnings, More | |
| Top bar / Mobile | 50:878 | cab0ac4ad67d30ffa9411cd3c41ce0a32a303727 | 4 | Kind=Title, Back, Large, Search | Title#50:0 (binds Title and Back only). Title, Back, Search = 56 tall; Large = 76 |
| Sidebar item | 50:914 | 2db46a59037087f3286822b161a311051efb6ee7 | 5 | State=Default, Hover, Active, Focus, Disabled | Label#50:5, I:Icon#50:11, B:Show count#50:17 |
| Sidebar | 50:1141 | 413c560ad306e08bd9503c87ae6abef1c2becf4b | 2 | App=Console, Admin | |
| Top bar / Web | 50:1211 | 1cf9a8edc4e44f28338f9a326b31db08e32f1e42 | 3 | Kind=Console, Admin, Website | Title#50:23 |
| Account switcher | 50:1254 | 3da10fa3f6ff859ad09db3caca8a42f6ea923edd | 2 | State=Closed, Open | |

### C7 Data (51:851)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Table header cell | 51:871 | 2427b0b7c5dee9c6b86733eef982290dfe31d99d | 3 | Sort=None, Ascending, Descending | Label#51:0 |
| Table row | 51:1008 | 5c68ec880f3fa31d3cf7a8b14459261351bea9f0 | 4 | State=Default, Hover, Selected, Disabled | edit cell texts |
| Pagination (single) | 51:1009 | 22563e4c6fcd120cb20d2fff2d0c05954d8ad751 | 1 | | Summary#51:4 |
| Bulk action bar (single) | 51:1033 | daa147021844cbe5d33618c60830b47b07f1a150 | 1 | | Count#51:5 |
| Filter bar (single) | 51:1062 | f04d7afe3558658c84f78ff3a95b79dae7db2402 | 1 | | |

### C8 Feedback (52:1105)

| Name | Id | Key | Var. | Variant axes | Properties |
|---|---|---|---|---|---|
| Dialog | 52:1169 | 042334606e015fed22c9825014ffe9289ccedb0c | 3 | Kind=Confirm, Danger, Info | edit text layers |
| Bottom sheet (single) | 52:1170 | dedca76a57dd232a1aed53b7bad2e63b9390121d | 1 | | Title#52:8 |
| Toast | 52:1247 | dbd2f2ada22d15545b8b9551c9bc0b337ac05bd0 | 3 | Tone=Neutral, Success, Error | edit text layers |
| Banner | 52:1293 | c8c36597c7b6c7b9c48c70aceed7f9b82fc79238 | 5 | Kind=Offline, AI unavailable, Sandbox, Call service down, Info | per kind: Offline title#76:42, Offline body#76:48, AI title#76:54, AI body#76:60, Sandbox title#76:66, Sandbox body#76:72, Service title#76:78, Service body#76:84, Service action#76:90, Info title#76:96, Info body#76:102, Info action#76:108 |
| Empty state (single) | 52:1294 | d3ae31ea39853551effd244c1ad1be0e3a56b0c6 | 1 | | Title#52:13, Body#52:14, B:Show button#76:11, nested Button exposed (its Label#43:0) |
| Skeleton | 52:1324 | 66fdac0536b850a0ad1c33695a6603fc65d46ad0 | 3 | Kind=List row, Card, Text block | |
| Error state (single) | 52:1325 | 4c1970bad30f4d25907a61075527cd3eb5985df7 | 1 | | Title#52:15, Body#52:16 |

### C9 Health (53:1192)

| Name | Id | Key | Var. | Variant axes |
|---|---|---|---|---|
| Network quality | 53:1225 | cfe41b60415e15c05ee22c9b174cbbc615c7779e | 4 | Level=Good, Fair, Poor, Offline |
| Call tile | 53:1281 | 6908564605452bb6c53c9ea040b2ac2d2e58b418 | 4 | Kind=Remote video, Self view, Audio only, Reconnecting. TEXT: Recording note#76:12, Name#76:17, Self label#76:22, Audio note#76:27, Status title#76:32, Status body#76:37 |
| Emergency block (single) | 53:1282 | cfbd87da8c4b4cb0bbbfcf10e037d8d8fa26eb89 | 1 | 999, Latin digits |
| Consent block | 53:1352 | b462122e2b9c1b844813a8775d42c37909983d50 | 2 | State=Empty, Done |
| 2FA block | 53:1426 | ce339c0e3a94922834e7a42b72643def4ed929c2 | 3 | Method=Phone code, Authenticator, PIN |
| Medicine row | 53:1512 | da3dd7b1eeb3b9f46c3073d94cad47f4983c16d2 | 5 | List=O, A, B-1, B-2, Blocked (drug-to-list placement is sample only) |

### C10 Prescription A4 (54:1319)

| Name | Id | Key | Var. | Properties |
|---|---|---|---|---|
| Rx header (single) | 54:1324 | f8ffb358cad309354075d0562f56921234aba774 | 1 | Doctor name#54:0, Qualifications#54:1, BMDC#54:2 |
| Rx patient strip (single) | 54:1349 | 1e0dee962ac003b101340685670393d209e4649b | 1 | Patient#54:3, Age#54:4, Sex#54:5, Date#54:6, Rx ID#54:7 |
| Rx section | 54:1395 | eec7216735424749ee6eb3c95317175048f61afd | 6 | Kind=Complaints, Findings, Diagnosis, Investigations, Advice, Follow-up |
| Rx medicine line (single) | 54:1396 | 56ee3cbaefda576f7d108219066ca52247de7032 | 1 | Number#54:8, Drug#54:9, Dose#54:10, Advice#54:11 |
| Rx title (single) | 54:1402 | e116bc7415e48c51c0d087fec0caa85dc369b147 | 1 | |
| Rx signature footer (single) | 54:1405 | 0be4f366bf485a60f9dc3d0ca868281b628fd195 | 1 | Signed line#54:12 |

An assembled `Example / A4 prescription` frame (595 x 842) sits in C10.

### C11 Website (55:1415)

| Name | Id | Key | Var. | Variant axes |
|---|---|---|---|---|
| Website / Hero | 55:1508 | 9dcc38d72274b5ca69de65b5c9e9e2cbba9044c5 | 2 | Lang=BN, EN |
| Website / Section | 55:1593 | 9cca3461e4be8e19263a41810e99b7e250fea283 | 4 | Kind=Features, How it works, CTA band, FAQ |
| Website / Footer (single) | 55:1594 | 9c7fb64d18d069a17a8d6780c3ec81e4c3082c6b | 1 | |

### Brand sets (page 32:2)

| Name | Id | Key | Variants |
|---|---|---|---|
| logo/mark | 35:336 | 1efb5db22341f43093397b2ab7be3a7ca3307873 | Tone=Full colour `35:181`, Mono teal `35:212`, Mono ink `35:243`, Reversed `35:274`, White `35:305` |
| logo/wordmark | 35:345 | caffc9926decc031d7c123db4be5970422d346a4 | Lang=EN/BN x Tone=Ink/White (`35:337`, `35:339`, `35:341`, `35:343`); TEXT Name#35:0 |
| logo/lockup | 35:394 | 7086a64008705c9d6048456b7838f5dea2a8f35e | Layout=Horizontal/Stacked x Lang=EN/BN x Theme=Light/Dark (`35:346`, `35:352`, `35:358`, `35:364`, `35:370`, `35:376`, `35:382`, `35:388`) |
| app-icon | 36:38 | e043f5e0536f5e72353a946e1b5f5373824c43a3 | App=Patient `36:26`, Doctor `36:31` |
| splash | 36:55 | 2769032d248222a906817ef5f83548b56af4279c | App=Patient `36:39`, Doctor `36:47` |

## 6. Icons (frame 42:14, 24 px, 1.75 stroke)

Name, node id, key:

home 42:18 e93a83bab3b0c00f9699d5e08d5c06e8a1fb071b; search 42:24 de12c33d2a3f8bd8236b3cacf9666f89c10ac082; user 42:30 ae65a7377d5813b6aafd699a281a230ebd65f91a; users 42:38 67f922b889cc2078b30ad96a64bbd2b5c33835b9; user-plus 42:46 e2c56150068425e12c6d77860eb0145b58b99081; stethoscope 42:55 dad68d0b4162a8494615ead896c9aa67b290b65e; calendar 42:63 c917fe9b56469a7cfbc4861cf5d70874fd4b992c; clock 42:69 6961e483cf37d3173d410f0043ea00e52eec0fa0; video 42:75 bc888fe65fa991a7a8e095da867d33a814b34df2; video-off 42:82 8e08f38300d3b96ab5960f182379153f739e11c2; phone 42:87 cd21dad3ee855120de8ad91ee7f9db9bf43d5cc3; phone-off 42:93 a47f9488acc2349605e1899f26d1d94adc232154; mic 42:100 96ea0d660447b105d37ac616ad20b58fa1a15139; mic-off 42:108 281a67ad0593ac9317e8b0f30e0105aa66c6fa3a; camera 42:114 4c49d25e19864d5d4d1a9893a49aed8bb73d6bed; screen-share 42:123 4d58d303b81d441b37407fc59030a4f50cfbad6b; message 42:128 728b8924e9e6c193b1e8e2ac53f5a4cde41326a6; send 42:134 57cbcff4aea5788e1bb31a64523b44c16d3dd398; paperclip 42:139 a7eb08caa1ddd664c443534a6963664b08fb61bc; file-text 42:148 e2d2ebd5f3a6846bb4cd0f0096d6d90160f28ae6; folder 42:153 c80fc523ac082c64098cbb6bdb2b1db3d837d219; image 42:160 df018b7dcb9db500b1857210ec509a505bc3aa7f; pill 42:166 850f82408a15f35af76cbdd55f3b1e369101b298; flask 42:173 f87d7facbf418a79bf7ac03989d7522f8f2992fe; heart-pulse 42:179 28a3a144f21f874b5cd6451ed6d03e4c753f9a40; hospital 42:189 7479344d779880985047da711670c334f40e0ec8; siren 42:201 09955c80c896d1399e1004d620b97b55ebf83672; upload 42:208 1e8ffdc000dc013c78abf7f415a4a95c2389eb72; download 42:215 0211f978b1fccb93ecd6dcd572b3f8a9c3cb76f7; bell 42:221 2174de0353d00ecc8539eb0dbc2afa606cc07ac7; settings 42:227 4e722b592950026b7ccea7df839da73d6a1e4103; chevron-left 42:232 441ef9fee27aefa51fdc27556a76b012bca72b7f; chevron-right 42:237 088305198370d16c1a01095f0f24c1b6b4068381; chevron-down 42:242 a1dfbc1c4e8d24d372bff2bb72fece522b6374d4; chevron-up 42:247 cafa1a1d7c7532de96cfa4869646d32356c43cc8; arrow-left 42:253 cfdee13105a2dcba0a4afa402454be6d0c6d3080; x 42:259 fa7d1397c54fb4060b713be0b50bb4b305a61a35; check 42:264 e5f55a8d1dc3363e1da1efdb3fbf34c6505f18b0; plus 42:270 c9b22c1898c52ff75c3d708d57f76e84ede79224; minus 42:275 1f6bbc62ab3f3a7e0a6757ed23eb08f61351d2f2; alert-triangle 42:282 2be17d21d9caa72c787b286d420b683abfb3c9fc; info 42:289 3dffac0957f9d17421d06fe7e7f2713bf7e5b9cc; help 42:296 7b5aa293fdbba46256459768204b066bb88f4cfa; shield-check 42:302 e7ace698cc10dadac479799e11e104a03123bbd7; lock 42:308 10f9ed44ddbbb5a18c5eadf438c553b8655853f5; eye 42:314 d70d6585ce80ba29c3f6e62daf7908e16e99a3f8; eye-off 42:321 452b5b00852b88131cd580594764d75e41a722f8; star 42:326 a4c16e1211d0da1dc56bfb4bf0b6e029bff2b71a; filter 42:331 8cc8ef6e8e4ce1e1e8e23b686946976081e2ddd9; arrow-up-down 42:339 a9087f83c68f0a5bea8a569dcb6094715b333e6e; more 42:346 85b97849f82ef2a1b0a2bd704f6108fa57832d1f; menu 42:353 ca1fd63c39292a6a642c584c969cc86e07579ec9; globe 42:360 2ad1122a6e0f97a116c565061ccc50f4ecc10382; wifi-off 42:371 e5a5041a694eabcec292ceb69793d4d96028f9d4; signal 42:380 9748ebf1b58130862876ac2542cef9cee9f81bd1; sparkles 42:387 5e03e680da0d0f0996c853f5e91bce0262543330; gift 42:395 3b44d992aecf06500d1b7ef5ea773482155f73e7; map-pin 42:401 8d1bddf1c3c2d1e6d85a16054f1722aacb529a9d; wallet 42:407 40915e76f7f41e95de3c34407f7fda4cc6146844; credit-card 42:413 605bc2b5ef2034c37dd21c77e5370b7e5ba9926d; refresh 42:421 22634c79b0e0501d4db2cdd3c463220e8babec3e; log-out 42:428 99288eee34422a0a74f0964437b8b290c8445346; qr-code 42:444 0defec02c17f53ed575741af898a8355c271b501; bar-chart 42:452 1f194cb69648c7954953f57ba76ab7dbbdcf8009; inbox 42:458 3e06fbbce3daf558e845ebffe341322137dc3cdb; grid 42:466 c20fda5b4a11355560a4d7a173c58b01636d47fb; pencil 42:472 26249d1050124c053e1cc9b3d962125bfef0ffd3; trash 42:479 b62fe48a56e1737b7c6ac2aa42ec21af740e1dcb; fingerprint 42:492 67a22b61e82d07c8b4dfc92488c0bd9ef2200240; speaker 76:52533 2f076c9e84c138446281cf7f0c144ff3b90fa723; speaker-off 76:52543 c840a817975e51791545d573298a12686a923f51.

## 7. Photos (Photo library 2:71 on page 32:2)

Reuse by copying the image fill: `node.fills = [{type:'IMAGE', scaleMode:'FILL', imageHash:'<hash>'}]`. Files and licences: `design/assets/photos/` and `design/assets/CREDITS.md` (Unsplash / Pexels licences). All people are models, never real doctors of the service; doctor photos carry a "Sample" name in designs.

| Name | Node | Hash |
|---|---|---|
| photo/doc-sadia-face | 2:72 | 263743ca7e2994b1af0bdaa18b8283e007ba53f6 |
| photo/doc-sadia-full | 2:73 | 5e462350bb178e9a6dac8d35ff139f1925f14234 |
| photo/doc-farhana-face | 2:74 | 86522328b1f57335837b6478a8cfbc3681620b23 |
| photo/doc-sharmin-face | 2:75 | d002ab8dd8e889d89f7a42cbf492f9ec96032d90 |
| photo/doc-tanvir-face | 2:76 | 094e70a5dec2b76524ec53103a7f61ae2f860eea |
| photo/doc-mahmud-face | 2:77 | b778674399b12d3bd378259caa381cdcc130929e |
| photo/care-arif-face | 2:78 | 1713c9e540ba20da0a6fafbb00242e3ce6285a74 |
| photo/care-arif-video | 2:79 | d2eac8352a5b60995ad65a06676a50d70795e47c |
| photo/hero-videocall | 2:80 | bab3136daac35a34ad868c2f0cf786503a10fd2d |
| photo/clinic-desk | 2:81 | c39946f15f0bf16574a8984e27320395d080baa7 |
| photo/doctor-desk-laptop | 57:2740 | 7d438a179f3610ef8b4adecf237d2414c6ffc6ad |
| photo/doctor-video-call | 57:2741 | 5bf61fc82cc11faa1fbdeb33b4d29be31c0f3011 |
| photo/elder-riverside | 57:2742 | 5c586766e58d3a28a2f5cdecf5caadc1566fe3c1 |
| photo/family-rural-phone | 57:2743 | d26071361ce3ec5c8d088345f464423047eb48f9 |
| photo/father-child | 57:2744 | ce2cdaab0939553164fc860005dfd68dd9c20f3c |
| photo/health-worker-tablet | 57:2745 | 336baf56f9a906d0c7ef9f18b2eef4cecf31fe45 |
| photo/hospital-corridor | 57:2746 | cddf02e65c27bb8f0f986f63a686e2b222ad4b25 |
| photo/lab-sample | 57:2747 | 525863c7a49a8017962607f35f05f087be50c526 |
| photo/medicine-strips | 57:2748 | d620cb6d350bcd29dab3602c878f0a75ecdd7f4f |
| photo/mother-child | 57:2749 | 01ff02f2fe9cf1b182b44ad9bdbcb942e34f3947 |
| photo/nurse-clinic | 57:2750 | 3ced2dea9a3bfb9cfd85a7ee11d2f33ca8adccbc |
| photo/older-man-phone | 57:2751 | c2fbe914ed38160c647afa874c02578e86caa119 |
| photo/older-patient | 57:2752 | dbc0423422378cd726aeee2483964cd87957b721 |
| photo/older-woman-phone | 57:2753 | 434e1821b99c08362d7621647a78182919d4a23e |
| photo/pharmacy | 57:2754 | c47300ec7258305999aa6b2ada65370bf3bcbf10 |
| photo/river-boats | 57:2755 | 0d40e4364768435038adfcc23a7af2cb017a4460 |
| photo/riverside-town | 57:2756 | d5977639744cc5dac021a484d0937b3103db808f |
| photo/town-clinic | 57:2757 | d10fdac3255ae75b5ab18cca21235cdc9dd364f4 |
| photo/village-road | 57:2758 | 87d232cf7bfdee80805b2b351028e200a2487ce4 |
| photo/woman-phone-home | 57:2759 | 3821ebd9a85e9aa5da9d88c18de323d3352f42ef |
| photo/young-family | 57:2760 | 6c6019e65477f92b624eb9faed86701978b21e22 |
| photo/young-man-phone | 57:2761 | ebf43a88a0f82632d3c7f8dd74ac24f38f6f17b1 |

Notes: the doctor photo formerly named "nusrat" is `doc-sadia-*`. `doctor-desk-laptop` shows an East Asian doctor: use it only where the person is not the focus.

## 8. Exported logo files

`design/brand/svg/`: dorodi-mark-{full-colour, mono-teal, mono-ink, reversed, white}.svg (vector, 64 x 64 viewBox).
`design/brand/png/`:
- marks: dorodi-mark-{tone}@1x (64), @2x (128), @8x (512)
- lockups: dorodi-lockup-{horizontal|stacked}-{en|bn}-{light|dark}@1x and @2x (transparent; dark = white text, for dark backgrounds)
- wordmarks: dorodi-wordmark-{en|bn}-ink@1x and @2x
- app icons: dorodi-app-icon-{patient|doctor}-1024.png
- splash: dorodi-splash-{patient|doctor}@1x (390 x 844) and @2x (780 x 1688)

Not exported as files: SVG of wordmarks, lockups and app icons (text outlines are large); export them from Figma (select the variant, Export, SVG, "Outline text" on) when a developer needs them.

## 9. Changes in v0.3 (5 Dec 2026, agent A4b, from the doctor-app builder's report)

1. **Night mode.** Consent row label now `text/primary`. Segmented control track now `surface/sunken` (was primitive bg/100, so unselected labels vanished in Night). Banner keeps its light tint in both themes, so its body text is fixed `ink/900` and its action links fixed `primary/700` (contrast 6.6 to 16:1 in both modes). Button, Button small and Icon button Disabled states now use `surface/sunken` + `text/disabled` (same values in Light, dark in Night). The Consent block reads in Night through these fixes.
2. **Top bar / Mobile** Title, Back and Search are 56 tall (the empty spacer was 100 tall). Existing instances were all FIXED height, so none changed: patient app 64 (Title, Back), doctor app 56.
3. **Text field** helper text fills the width and wraps (textAutoResize HEIGHT).
4. **Text properties** added: Tab item Count, Textarea Counter, Empty state Show button + exposed Button, Call tile (6), Banner (12, one set per kind so each kind keeps its own default copy). Payout card amount uses the taka sign (doctor app style). Note: the EN money rule in section 1 still says "BDT 300"; the Order card and Table row keep BDT. The lead should settle one rule.
5. **Button small Type=AI** (Default, Hover, Disabled), violet `ai/600`, label and icon fixed white.
6. **Example / A4 prescription** (54:1413) has an explicit Light mode, so it stays white paper inside Night frames.
7. **Chat bubble Side=Me|Other.** Me = teal, Other = neutral. Doctor app: doctor = From=Doctor, Side=Me; patient = From=Patient, Side=Other.
8. **Icons** icon/speaker (76:52533) and icon/speaker-off (76:52543). **Call control** Kind=Speaker (dark circle, label "Speaker") and Kind=Speaker off (like Mic off, label "Speaker off").
9. **Swaps on screens.** PA-44 Audio call: the hand-drawn speaker stand-in is now Call control Kind=Speaker (76:54143, Bangla label kept). DA-16 Live call and its two states: the hand-built "AI panel" pill is now Button small Type=AI with the sparkles icon (76:54150, 76:54157, 76:54162).

Exposed button in Empty state, set from code: `const es = inst; const b = es.exposedInstances[0]; b.setProperties({'Label#43:0': 'Add a record'});`. Hide it with `es.setProperties({'Show button#76:11': false})`.

## 10. Lead decisions after v0.3 (5 Dec)
- Money rule: taka sign everywhere in the UI (Appointment card, Order card, Table row, Dialog sample texts changed from BDT to the taka sign); BDT only in export files.
- Banner keeps fixed ink text on light tints in both themes (reads 14:1 or better); no dark banners in Night for now.
- Patient app top bar instances stay 64 tall (bigger target for older users); doctor app 56. Both are FIXED on the instance.
- Bottom nav / Patient = 5 tabs per spec: PA-15..32 Home, PA-33..52 Consults, PA-53..74 Vault, PA-75..83 Services, PA-84..104 Me.

## 11. Code (web UI kit, WP-06, 13 Dec 2026)

- **One source.** `design/tokens/figma-tokens.json` is the read-only export of the three collections (Color 54, Size 23, Theme 32 x Light/Night), the 36 text styles and the 4 effect styles, made by `scripts/tokens/export-figma-tokens.js` through `use_figma`. `pnpm tokens` (apps/server) turns it into `apps/server/resources/css/tokens.css` (generated, never edited). The token test fails when a variable is missing in either mode or a theme pair breaks WCAG AA.
- **Names.** Primitive `primary/600` = CSS `--dorodi-primary-600` = Tailwind `bg-primary-600`. Theme `surface/card` = `--surface-card` = `bg-surface-card`; `text/secondary` = `text-text-secondary`; `border/focus` = `border-border-focus`; `icon/default` = `text-icon-default`. Night = the same names under `.dark` on `<html>`.
- **Type.** One utility per text style: `text-hero`, `text-title`, `text-display`, `text-h1`, `text-h2`, `text-body-l`, `text-body-l-strong`, `text-body`, `text-body-strong`, `text-caption`, `text-caption-regular`, `text-small`, `text-button`, `text-label`, `text-overline`, `text-mono`, `text-web-display`. Line height (and the web-display size and weight) switch with `:lang(bn)`; Bangla pages use Hind Siliguri first. `rx/*` styles stay with the prescription PDF (WP-17).
- **Size and shape.** Spacing is Tailwind's 4 px scale (Figma space/N = Tailwind N/4). Radius `rounded-xs` 4, `rounded-sm` 8, `rounded-md` 12, `rounded-lg` 16, `rounded-xl` 24, pill `rounded-full`. Elevation `shadow-card`, `shadow-raised`, `shadow-modal`. Touch target `size/touch-min` 44 = `min-h-touch`. Focus ring `size/focus-ring` 3 px in `border/focus`.
- **Open pairs (contrast, 13 Dec).** Two Figma pairs fail AA and are listed for a Figma change (plan-WP-06 departures 1): Light `text/muted` (ink/500 #667085) on `surface/sunken` (bg/100) is 4.42:1, proposed ink/500 = #636D82 (4.61:1); Night `border/danger` (danger/600) on `surface/raised` (night/700) is 2.71:1, proposed a new primitive danger/400 #E5484D for Night `border/danger` (3.89:1). Owner decision 13 Dec (plan-WP-06 departure 24): the code already uses both proposals through `design/tokens/aa-overrides.json`; the Figma variables are to be changed to match (ink/500 = #636D82; new danger/400 = #E5484D, Night border/danger aliases it), then the override entries are deleted. Third pair (verifier round 1, axe with the contrast rule on in a real browser, plan-WP-06 departure 27): Light banner "sandbox" title `warning/700` (#B45309) on `warning/100` is 4.08:1; the code uses warning/700 = #A64C08 (4.67:1; 5.28:1 on warning/50, 5.74:1 on white) through the same file, for a Figma change. Night text found by the same run was fixed in the components (theme tokens instead of raw scale steps), not in tokens.
- **Missing from the v0.3 index (added here).** Sidebar (multi-level) set 163:3225 (CR-15, three levels, Expanded / Rail / Drawer); Rx timing pictograms 109:2442 (WP-17).
- Components and their Figma sets: see plan-WP-06 "Component list"; this section gains the component map when the kit is complete.
