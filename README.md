# Dee Voch Phone IVR

**Version 1.2.0** (`App\Config::VERSION`, shown in the admin portal footer).

A phone self-service application for Dee Voch subscriptions, built as a
**NetSapiens Web Responder** in **PHP 8.5**. Callers manage their account
by speech and keypad: verify by one-time code, review subscriptions,
change a delivery address, turn auto-renew on or off, change or add
cards, renew an ended subscription, get quotes, check promo codes, sign
up as a new customer, and hear the terms and conditions.

The IVR drives the [Dee Voch Phone API](https://dev.deevoch.com/api/phone/v1)
(JSON in/out) and answers the phone switch with Web Responder XML
(`<Response>`, `<Say>`, `<Gather>`, `<Wait>`, `<Forward>`, `<Hangup>`).

```
Caller ──▶ NetSapiens Core ──▶ this app (XML) ──▶ Dee Voch Phone API
                ▲                    │
                └── Digits / SpeechResult (Gather callbacks)
```

## Requirements

- Windows with **PHP 8.5** (XAMPP, IIS + PHP, or `php -S`), extensions:
  `curl`, `json`, `openssl`, `session`, `mbstring`
- Outbound HTTPS to the Dee Voch API and (optionally) `api.zippopotam.us`
- A NetSapiens SNAPsolution v44.1+ system with TTS + speech recognition
  (Deepgram recommended) configured for the Web Responder user

## Install (Windows)

1. Copy this folder to your web root, e.g. `C:\xampp\htdocs\deevoch-ivr`.
   Keep the included `.htaccess` (Apache) and `web.config` (IIS) files —
   they (and the deny files inside `config\`, `var\`, `src\`, `tools\`)
   stop the web server from serving code, configuration, call state or
   logs. Never deploy `tools\` or `.git` to production.
2. Make sure `var\` and `config\` are writable by PHP.
3. Browse to `http://localhost/deevoch-ivr/portal/` and log in with the
   initial credentials **admin / changeme** — change the password in
   *Settings* immediately.
4. In *Settings*, enter the API base URL (`https://dev.deevoch.com/api/phone/v1`)
   and the API key Dee Voch gave you, then click **Test connection**.
5. Configure the dial translations in NetSapiens (below).

The runtime configuration lives in `config/settings.json` (created on
first run; it is git-ignored so API keys never go into Git).

## NetSapiens dial translation setup

Create "To Web" dial translations pointing at these URLs — each flow can
be called **independently**:

| URL | Purpose |
| --- | --- |
| `https://your-host/deevoch-ivr/index.php` | Main IVR: welcome + menu (account, sign-up, quotes, promos, terms, office) |
| `https://your-host/deevoch-ivr/signup.php` | **Sign-up flow only** — new customer signup, independent of the main menu |
| `https://your-host/deevoch-ivr/customer.php` | **Existing customer flow only** — verification + account management |

Route inbound calls through a system user (so the call leg has an owner)
and forward to the dial translation. Optionally set a URL secret in the
portal and append `?key=…` to the URLs so only the switch can call the
app. If the app lives in a subfolder, relative callback URLs are used by
default; set *Action URL base* in Settings if you need an absolute base.

## Speech vs keypad input

Every `<Gather>` carries exactly one of these input forms (the portal's
Scripts tab has a **dropdown per question** — Keypad / Speech / Keypad +
speech — and the shipped defaults follow the requirement that speech is
used for address, ZIP, name and promo, with everything else on the
keypad):

| `input=` value | Meaning | Default for |
|---|---|---|
| *(attribute omitted)* | keypad (DTMF) — the switch default | menus, phone, codes, confirmations, card fields |
| `input="dtmf speech"` | both | ZIP, name, street, apartment, promo |
| `input="speech"` | speech only | (set via the dropdown when wanted) |

`input="dtmf"` is **never** written; for keypad the attribute is simply
omitted.

**Card entry works in exact-count parts** (this switch completes a
Gather only when exactly `numDigits` arrive, so a pause or pound ending
can never finish a collect): first the caller enters **how many digits
the card has** as two digits (13–19), then the digits in balanced groups
of up to four — *first four / next four / next four / last four* for a
16-digit card. The security code is likewise split: *press 3 or 4* for
its length, then the exact-length code. This is what makes card entry
work on a switch where a 19-digit `numDigits` never completes.

**Every speech-collected value is read back and confirmed** before it is
used: *"That's Yossi Testman, is that correct? Press 1 for yes, press 2
for no."* Press 1 continues; press 2 says *"No problem."* and repeats the
question. A ZIP carried over from a quote (already confirmed there) is
not asked again. ZIP questions can be answered by voice **or keypad**
(`input="dtmf speech"`); if your switch drops DTMF in its speech branch,
an empty answer alternates the prompt to a pure 5-digit keypad gather
and back.

Speech gathers use Deepgram smart formatting (`smartFormat`, `numerals`)
and the app normalises the transcripts further:

- `"twelve fifty fiftieth street"` → `1250 50th Street`
- `"one one two one nine"` → ZIP `11219`
- `"chanukah twenty six"` → promo `CHANUKAH26`
- `399` is spoken as *"399 dollars"*, `34.5` as *"34 dollars and 50 cents"*
- phone numbers are spoken digit-grouped: *"7 1 8, 5 5 5, 0 1 9 9"*

## Features

Every feature can be switched on/off in the portal (**Features** tab,
dropdown per feature). Disabled options disappear from the phone menus
and direct access answers *"That option is not available right now."*

| Feature | What it does |
| --- | --- |
| Caller verification | One-time code, channel chosen in **Settings → Verification codes**: **email only** (the default — use on live until the new texting service is approved for verification codes) or **text first**: the caller is told a code is coming by text and offered an email code if it does not arrive (landlines cannot receive texts; a text that cannot be sent falls back to email automatically). The code is always **sent** (`POST /verifications`) before any check. Sessions cover all family members on the number. |
| Subscription renewal | Quote → confirm exact amount + card → charge (`expected_amount`, idempotent). |
| Add subscriptions | Order extra subscriptions/gifts for a verified customer. |
| Update subscriptions | Review subscriptions on the account menu; **press 0** to hear the list again. |
| Add saved cards | Save a card (no charge). |
| Update cards | Change the card on a subscription; remove saved cards. |
| Auto-renew | Turn automatic renewal on/off (`Monthly` always renews). |
| Price quotes | Plans + prices + start weeks for a ZIP code; **press 0** to hear the plans and prices again. |
| Promotion codes | Validity, discount and end date for a code. Saying *skip* (or *none*) skips the check politely — those words are **never** sent to the API as a code. |
| Update address | Change a delivery address with read-back confirmation; API warnings are read to the caller. |
| Sign up new customer | Full signup flow (`POST /signups`), quoted total, `expected_total` guard. |
| Terms and conditions | Read aloud (`GET /terms`). |
| ZIP lookup | Confirms city/state via **zippopotam.us** (`https://api.zippopotam.us/us/{zip}`) — **enabled by default**, disable in the portal or change the URL in *Settings*. ZIPs outside the delivery zones get the editable *zip not served* script: **press 0** to go back to the menu, or enter another ZIP code. |

When Dee Voch approves text codes on the new texting service, switch
**Settings → Verification codes** from *Email only* to *Text first* —
callers are then told a text code is on its way and offered email if it
does not arrive. Nothing changes in the API or the code; the setting
applies from the next call step.

All menus **re-ask on silence**: an empty Gather result (timeout) repeats
the question with a short apology and never ends the call. List menus
offer **press 0** to hear the options again. Step-to-step transitions run
inside the same XML response, so the caller never sits in a silent gap
between two prompts. Every prompt ends with a short cue (*"Please press a
key now."* / *"Please go ahead."*). The prompt `<Say>` placement is
configurable (*Settings → Gather prompt placement*): **inside the
gather** (default) folds every prompt and retry message into the gather,
so input is collected while the prompt is still speaking and keypad
presses are not lost; **before the gather** plays the messages first.
Either way a prompt group is emitted as a **single `<Say>`** — NetSapiens
plays only the first `<Say>` it finds, so welcome + menu + cue (or retry
+ prompt + cue) are merged into one element and the whole prompt is
heard. Card entry is asked in exact-count parts (length first, then
groups of up to four digits), so the switch's strict `numDigits`
completes every collect.

The **Scripts** tab edits every spoken prompt (with `{placeholders}` such
as `{company}`, `{amount}`, `{card}`, `{part}`) and has a **dropdown per
question** for its input mode (Keypad / Speech / Keypad + speech) with
the defaults preset. Clear a box to restore its default.

## Safety and privacy rules (enforced in code)

- No account details are ever spoken before the caller is verified.
  Every existing-account action (review, renew, add a subscription,
  change address or card, saved cards, auto-renew) requires a
  successfully verified session — the gate runs in the flow dispatcher,
  so even a direct step callback cannot skip it. Callers who cannot be
  verified (no email on file in email mode, codes that cannot be sent
  or entered) are **transferred to the office**
  (`ivr.office_transfer`) instead of being hung up on. ZIP lookup,
  price quotes and new-customer sign-up never require a code.
- Card numbers and security codes are **never spoken** (only type + last
  four), **never logged**, and **never saved in the clear**: between
  gather steps they are sealed with AES-256-GCM (`CardVault`) and are
  scrubbed from the call state immediately after the API call. The
  optional *Log card debug info* setting (*Settings*, off by default)
  records metadata only — digit counts, brand, last four, validity — to
  diagnose missing keypad digits; the card number and security code
  values themselves are never written to any log.
- One-time codes are never logged (logs are redacted).
- A charge only happens after the caller hears the **exact amount and
  card** and presses **1**. `expected_total` / `expected_amount` is always
  sent, so a price change charges nothing.
- A fresh `Idempotency-Key` (UUID) is used for every new attempt on
  signups, new subscriptions, renew and add-card; the same key is reused
  only to retry the same timed-out attempt. If the outcome stays unknown
  the caller is told not to retry and the office finishes the order
  (`charged_not_saved` handling).
- Caller speech is treated strictly as data — flow control is keypad only,
  so a caller cannot talk the app into skipping verification or rules.
- Rate limits (`429`): *"One moment please"* + pause + automatic retry.
- `DELETE /session` closes the API session when the call ends.

## Security hardening

- **Web server files**: `.htaccess` (Apache) and `web.config` (IIS) deny
  access to `config/`, `var/`, `src/`, `tools/`, dotfiles (`.git` etc.)
  and data/doc/backup files (`*.json`, `*.log`, `*.md`, …), disable
  directory listings and send `X-Content-Type-Options`, `Referrer-Policy`
  and `X-Robots-Tag` headers. The deny files inside `config/`, `var/`,
  `src/` and `tools/` double up per directory.
- **Speech transcripts are PII** (names, addresses). Logging them is
  **off by default**; the portal toggle *Log speech transcripts* turns it
  on for troubleshooting. With it off, no speech text reaches `var/logs/`.
- **API paths are always logged masked** — query strings, ZIP path
  segments and promo codes become placeholders (`/zones/{zip}`,
  `/promos/{code}`), so speech-derived values never appear in logs even
  with transcript logging on. DTMF values are never logged at all (they
  can carry card numbers).
- Logs are passed through a redaction pass that strips card numbers,
  security codes, one-time codes, API keys and session tokens — always.
- Card collection is shared between all flows (`src/Flow/CardEntry.php`):
  keypad only, each field sealed into the `CardVault` immediately,
  spoken back only as *type + last four*.

## Development & testing

```
php tools/run-tests.php       # 213 end-to-end checks (no server needed)
php -S 127.0.0.1:8099 tools/mock-api.php   # dev mock of the Dee Voch API
php -S 127.0.0.1:8080                      # the IVR + portal
php tools/ivr-sim.php http://127.0.0.1:8080 index.php   # interactive call sim
php tools/make-hash.php "new-password"     # portal password hash
```

The mock API (`tools/`) is for development only — never deploy it to
production. Test behaviour: any 6-digit code works except `000000`;
card `4111 1111 1111 1111` succeeds on charges, everything else is
declined (like the real dev site); `718-555-0100` acts as a landline
(SMS fails, email fallback works). Mock data is stored in
`tools/mock-data.json` (git-ignored).

On the real dev site (`dev.deevoch.com`) all charges decline and SMS is
not sent — ask Dee Voch for the one-time codes while testing.

## Project layout

```
.htaccess  web.config             web server hardening (Apache / IIS)
index.php  signup.php  customer.php   IVR entry points (separate URLs)
step.php                               Gather/Say callback endpoint
src/                                   IVR engine, API client, formatting
src/Flow/                              call flows (main, signup, customer,
                                       quote, promo, terms) + shared
                                       card collection (CardEntry)
portal/                                admin portal (login, features,
                                       scripts, settings)
config/settings.example.json           configuration template
tools/                                 mock API, tests, simulator
var/                                   call state + logs (git-ignored;
                                       web access denied)
```

## Not available through the API (transfer to the office)

Canceling, refunding or pausing a subscription; changing the plan or the
delivery name of an existing subscription; paying by check or cash;
missed or damaged issues; anything about content. The portal can set an
*Office transfer number* so the IVR forwards those calls.
