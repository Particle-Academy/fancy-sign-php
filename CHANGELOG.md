# Changelog

All notable changes to `particle-academy/fancy-sign` are recorded here, in
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format.

**Pre-1.0: breaking changes may land in a MINOR release.** Every one is marked
BREAKING and says what a consumer must do.

## [Unreleased]

### Changed

- Tests: the fancy-conformance pin moved from 0.70.0 to 0.71.0 (dev-only). No runtime change; nothing to do.
- Tests: the fancy-conformance pin moved from 0.66.0 to 0.70.0 (dev-only). No runtime change; nothing to do.

## [0.7.4] - 2026-12-25

### Changed

- Delegate canonical JSON and the sequence/link/hash verification walk to
  `particle-academy/fancy-hash-chain` (`>=0.1.0 <2.0`). Public signing methods,
  event types and the signing payload field list stay unchanged. Historical
  chains, all four sealed record types, and mark/field/step-up digests retain
  their exact bytes; no migration or rehash is performed. Compatibility captures
  cover SQLite only; PostgreSQL and MySQL are not covered.

## [0.7.3] - 2026-12-24

### Security

- **On a database that enforces column lengths (confirmed on PostgreSQL), an actor longer than 191 characters could change an envelope's status without its event.** The status was saved before the event was refused by the database. Refuse actors longer than 191 UTF-8 characters, invalid organisation ids and NUL in indexed text before changing state. Both shipped stores now enforce all bounded string columns, including on SQLite. Invalid input returns `invalid_request`; existing stored chains are read and verified unchanged. **What to do:** nothing, unless your app passes actors that long; shorten them, for example to `user:<id>`.
- Save envelope status and its event in the same append transaction. Completion's events, document and status also roll back together in the shipped stores; rolled-back completion events are never delivered to the host. Custom repositories keep the existing interface and can implement the additive `AtomicRepository` interface for multi-event completion transactions; their append callback must remain atomic.

## [0.7.2] - 2026-12-24

### Added

- A test that event chains stored by the released 0.7.1 keep verifying, to the same head hash and row count (`StoredChainTest`, over fancy-conformance's new `sign/stored-chain`). SQLite only; MySQL and PostgreSQL are not covered. Test-only; no runtime change, nothing to do.

### Changed

- **Docs:** the README and `AGENTS.md` say this package is on the Fancy MCP catalog server, which it is. No code changed; nothing to do.
- fancy-conformance range moved to ^0.66.0 (dev-only; was 0.62.0). Test-only; no runtime change, nothing to do.
- Conformance fixtures 0.62.0: the `sign/*` rows are now pinned at fancy-conformance 0.62.0 (was 0.58.0); every row count is unchanged. Test-only; no runtime change, nothing to do.
- **Docs:** the verifier's limit is written down. The completion seals the chain up to `envelope.completed`, so an event list with rows cut off after it (`seal.applied`, `document.finalized`) still verifies. Behaviour is unchanged. To know a list is whole, compare `EventChain::verify($events)['head']` with the envelope's `chain_head`, stored apart from the events.

### Fixed

- **Bad step-up evidence no longer costs the signer their code.** A float, a key starting with a NUL byte or text that is not UTF-8 in what a host's `StepUpVerifier` returns threw a raw exception after the accept code was spent and `otp.verified`, `field.completed` and `mark.adopted` were on the chain. It is now `invalid_request` (422), saying what is wrong, with nothing changed: the same code still signs. Evidence that contains itself is refused too; it used to exhaust PHP's memory. Integers above 2^53 are accepted as before.
  - **What to do:** nothing if your verifier returns the documented strings, integers and booleans. If it returns a float, return a string.
  - Evidence nested more than 60 levels deep is now refused. Some of it was accepted before, and an export of it could not be read back by `POST verify`.
  - An object in the evidence is recorded as the JSON it encodes to. A `DateTime` used to be hashed in another key order than the database store reads back, so that envelope's chain did not verify.
- **An actor that is not UTF-8 is refused before anything changes** by `create`, `send`, `void`, `remind`, `invite` and `attachFinal`. `send` and `void` used to save the new status and then throw, and `remind` and `invite` replaced the signer's link and mailed it. Nothing to do.
- **A title, signer name, field label or pdf document that is not UTF-8 is refused at `create`** (and in previews). A signer's name used to break the envelope at completion, after the last signature; a pdf document's content hash came out as the hash of nothing. Nothing to do; the database store could never save such an envelope.
- **`void()` with a refused reason leaves the envelope open.** It used to save `voided` first and then refuse the reason, with no `envelope.voided` event. Nothing to do.

## [0.7.1] - 2026-11-19

### Fixed

- **Host hooks for `envelope.completed` / `seal.applied` now fire after the
  envelope is saved; listeners can call `attachFinal`; consumers do nothing.**
  Completion recorded both events, and so queued their delivery, before the
  completion was issued and the envelope saved as completed. Under the sync
  queue the delivery ran inside `sign()`, so a listener calling `attachFinal()`
  always got `envelope_not_completed` (and could race under a real queue). Every
  event of a `sign()` call is now told to the host once that call's writes are
  saved. The chain itself, its order and its bytes, is unchanged; a transaction
  the host rolls back still delivers nothing.

## [0.7.0] - 2026-11-19

**pdf mode is unchanged: consumers do nothing unless they opt in to
`settings.mode: "data"`.** No migration.

### Added

- **Data mode, `settings.mode: "pdf" | "data"`** (CC-fancy-0052,
  owner-approved). The default `pdf` is 0.6.0 exactly. In data mode the package
  signs the HOST's data, an opaque JSON object, and supplies signing
  primitives only: the host owns its layout, its documents, its mail wording
  and its workflow. **No PDF is made in data mode.** Fixed at send with the
  other evidential settings; there is no organisation default.
  - **Input:** `data` (JSON text or a stdClass tree, never an associative
    array), `data_sha256` (REQUIRED: the host's own hash of it; a mismatch is
    `data_hash_mismatch`, 422, nothing stored), `fields` declared beside the
    data (`{id, signer, kind, required?, label?, anchor?}`, `anchor` an
    optional RFC 6901 `{pointer}` that must resolve), optional
    `data_profile`. Every signer needs a required signature field.
    `settings.final_page` is refused; `per_page` generates one
    `every-page-{kind}-{signer}` field per signer.
  - **`FancySign\Data\CanonicalDocument`**: `fsig-data-1`, the canonical byte
    form (sign/chain canonical JSON with non-integral numbers printed as
    ECMAScript does). `data_sha256` is sha256 of those bytes. The thirteen
    CC-0052 plan vectors are reproduced exactly; they are fancy-conformance's
    new `sign/data` suite.
  - **`send()` fixes the data and mails no one.** `envelope.sent {mode,
    data_sha256, data_bytes, fields_sha256}`.
  - **`Signing::invite($id, $signerId, $actor)`**: the host invites each
    signer when it decides. A new link (the old one stops working), the host's
    `SignMailer`, `email.sent` the first time and `reminder.sent` after.
    Refused in pdf mode, whose `send()` already invites. Route `POST
    envelopes/{id}/signers/{signerId}/invite`. `remind()` in data mode only
    re-invites signers the host has invited.
  - **The signer receives the canonical bytes** (`GET s/{token}/document`:
    `application/json`, header `X-Fancy-Sign-Data-Sha256`); the first fetch
    records `document.opened {data_sha256}`. `Signing::signerDocument()` says
    which mode it served.
  - **`document.rendered`** (new event, CLIENT claim like `page.viewed`):
    `Signing::documentRendered()` and `POST s/{token}/events` with `type:
    document.rendered`, `{data_sha256, renderer, pages}`. `renderer` is the
    host's template and release. It bounds `page.viewed` in data mode.
  - **One sealed record per signature**: `fancy-sign.signature` v1, token
    `fsig_sig_v1_` (`FancySign\Data\SignatureRecord`), put on the chain by the
    new server event `signature.sealed {signer_id, token, key_id}` right after
    `signer.signed {data_sha256, ...}`. `sign()` needs `data_sha256`, checked
    before the accept code. `Signing::signatures($id)` and `GET
    envelopes/{id}/signatures` return each record with its mark.
  - **Completion is the reported fact "every signer has signed"**:
    `fancy-sign.completion` **version 2**, token `fsig_v2_`
    (`FancySign\Data\DataCompletion`), binding every record. Nothing is rendered
    and nothing follows it.
  - **`Verifier::verifyData()`** and **`Verifier::verifySignature()`**, the
    second proving one signature with no completion. `POST verify` takes a
    version-2 completion with `data` (JSON text), optional `events` and
    `signatures`.
  - **`Signing::previewData()`**: what create() would store, side-effect
    free. `preview()` and `previewDocument()` refuse a data envelope.
  - **`settings.order` is a guard in data mode, never a scheduler:** under
    `sequential`, `invite()` refuses a later group (`not_your_turn`), and when
    a group finishes the next becomes `pending` with NO mail.
  - **Optional profile `data_profile: "last-word"`**: refuses an image not
    inlined as a `data:` URI with `data_external_reference` (422), naming the
    pointer. The only place the package looks inside the data.
  - Wire additions, all additive: `settings.mode`; `document.{mode, profile,
    canonical, data_sha256, data_bytes, fields_sha256}`; `signers[].{invited_at,
    signature}` (`invited_at` is also set in pdf mode, when `send()` mails);
    SignerView `envelope.mode`, and in data mode `envelope.{data_sha256,
    sent_at}` and `signer.signature`.
  - `Config` `data.{max_bytes, max_depth, max_fields, max_pages}`.
  - **For a port:** the closed event set gains `document.rendered` (client
    only) and `signature.sealed`; the error codes gain `data_hash_mismatch` and
    `data_external_reference`. fancy-conformance `sign/data`, `sign/chain`
    0034-0037 and `sign/otp` 0001 pin them; until that fixture release is
    pinned here, CI's DriftTest reads the old fixture set and fails, as the
    0.6.0 feature commit did.
- **pdf mode stays byte-identical**, proven three ways: every conformance
  golden and the existing pdf tests unchanged; `PdfModeUnchangedTest` (mode
  omitted and `mode: "pdf"` give identical preview PDFs, models, chains and
  final PDFs); and a cross-version run of five pdf scenarios against the 0.6.0
  release, whose preview PDF hashes, chains, placements and as-sent, final and
  certificate texts matched this code exactly.

- **`Signing::attachFinal($id, $sha256, $bytes, $actor)`** (data mode,
  optional, owner Q3): once every signer has signed, the host registers the
  SHA-256 and length of the final PDF it made from the data. The package never
  receives or stores the PDF. Route `POST envelopes/{id}/final` `{sha256,
  bytes}` (sender).
  - Records the new server event `document.finalized {final_sha256,
    final_bytes}`, then issues the sealed `fancy-sign.final` record v1 (token
    `fsig_fin_v1_`, `FancySign\Data\FinalRecord`): `envelope_id,
    completion_token, final_sha256, final_bytes, attached_at, attached_by,
    chain_head` (the `document.finalized` hash). Stored on the envelope as
    `final` (a new wire key, null until attached and in pdf mode).
  - **Once, and idempotent:** the same hash and length again return the stored
    record with no new event; a different one is the new code
    **`final_already_attached` (409)**. Decided from the chain inside the
    append, under the store's lock, so concurrent calls cannot both attach.
  - Before completion: the new code **`envelope_not_completed` (409)**. In pdf
    mode `invalid_request` (pdf mode has its own final PDF).
  - It proves the host registered that hash for that completed signing, once;
    not that the PDF presents the data faithfully.
- **`Verifier::verifyData()` takes an optional final PDF and final record**
  (`$finalPdf`, `$final`), with the reasons `final_invalid` (missing,
  malformed, bad token or seal, or with events not the `document.finalized` of
  that hash), `final_not_of_completion` and `final_hash_mismatch`; `checks`
  gains `final`. `POST verify` (version 2) takes optional `final_pdf` and
  `final` parts.
- **The data-mode certificate PDF** (owner Q4): `certificate($id, 'pdf')`
  describes the signing, never the document: the data hash, each signature
  record's token, each signer's `renderer` claim labelled as browser-reported,
  the completion and the registered final. `format=json` gains `final`.
- **For a port:** the closed event set gains `document.finalized` (server
  only); the error codes gain `envelope_not_completed` and
  `final_already_attached`. Exported as `sign/chain` 0038-0039 and the
  `sign/otp` error-code row, `since` 0.58.0 of fancy-conformance; until that
  fixture release is pinned here, DriftTest and the `sign/chain` and
  `sign/otp` ConformanceTest rows fail (all 294 tests pass against that
  export).

### Not in this release

- The fancy-sign-ui data-mode ceremony: fancy-sign-ui's own release.

## [0.6.0] - 2026-11-19

**Upgrading: Laravel hosts must run `php artisan migrate`** (a `signing_order`
column on `fancy_sign_org_settings`), and **Laravel 13 is now the minimum**
(see Changed). Nothing else changes unless you opt in.

### Added

- **`settings.order: "parallel" | "sequential"`** on an envelope
  (CC-fancy-0051, owner-approved). **The default is `parallel`, which behaves
  exactly as 0.5.0 did; consumers do nothing unless they opt in.** The wire
  envelope's `settings` gains `order`; an envelope stored before this reads as
  `parallel`.
  - `sequential`: each signer may carry an `order` (a whole number from 1 to
    1000000; left out, its list position). `send()` mails only the lowest-order
    group; the others are `status: "waiting"` with no link. When every signer
    of a group has signed, the next group is mailed (`email.sent`, actor
    `system`). Signers with equal `order` sign in parallel within their group.
    The existing `signer.signed` event fires per signature;
    `envelope.completed` fires only after the last group.
  - Under `parallel` a signer `order` in the input is still ignored (the list
    position), as in 0.5.0.
  - A link opened by a waiting signer is refused with the new code
    **`not_your_turn` (409)**, as the kit error envelope, before any code is
    sent, any event recorded or the document served.
  - A decline ends the envelope, so nobody later is invited; a request for
    changes holds the sequence at that signer. `remind()` mails only invited
    signers who have not finished; `void()` is unchanged.
  - Organisation settings take `order` too, as the org's DEFAULT (a sender may
    still choose per envelope); left out of `PUT /fancy-sign/org/settings`, it
    keeps the current value. Laravel hosts: run `php artisan migrate` for the
    new `signing_order` column (`order` is a reserved word in SQL); a row
    without it reads as `parallel`. A custom `Repository` now receives `order`
    in `saveOrgSettings()`; one that does not store it reads back as
    `parallel`.
  - The fancy-conformance `sign/otp` error-code row gains `not_your_turn`
    (a contract change for a port; no other golden moved).

### Changed

- **BREAKING:** Laravel 13 is the minimum; an app on Laravel 12 or older can no
  longer install this; upgrade Laravel. On Laravel 13, or without Laravel at
  all, do nothing.
- composer.json now declares `conflict: laravel/framework <13.0, illuminate/support <13.0`;
  the core stays framework-free.
- Dev only: the exact `particle-academy/fancy-conformance` pin in
  `require-dev` moves from 0.53.0 to 0.56.0, the release carrying the
  `not_your_turn` row this version's suite asserts. Consumers do nothing.

## [0.5.0] - 2026-11-19

**Upgrading: Laravel hosts must run `php artisan migrate`.** This release adds
a migration (`final_page` on `fancy_sign_org_settings`). Nothing else changes
unless you opt in: the default `final_page: always` renders exactly what 0.4.0
rendered.

### Added

- **`settings.final_page: "always" | "auto" | "never"`** on an envelope
  (CC-fancy-0048, owner-approved). **The default is `always`, which renders
  byte for byte what 0.4.0 rendered; consumers do nothing unless they opt in.**
  - `auto`: when every signer already has a REQUIRED `signatureField` and
    `dateSignedField` in the document, no section is generated at all.
    Otherwise the generated signature section flows after the last content: on
    the same page when the whole of it fits there, and moved whole to a page of
    its own (heading included, never split from it) when it does not. Its fields
    keep their ids (`final-signature-{signer}`, `final-date-{signer}`) and are
    anchored `{signature_section: true}` instead of `{final_page: true}`.
  - `never`: nothing is generated, and `create()`, `preview()` and
    `previewDocument()` refuse (`invalid_request`) an envelope with a signer who
    has no required `signatureField`.
  - With no generated section, the envelope reference and content hash are a
    fixed two-line footer at the bottom left of the LAST page, drawn as an
    incremental update so the as-sent PDF is still a prefix of the final one.
  - The certificate of completion now prints the document content SHA-256 and
    where the reference and hash sit (page and layout); the JSON certificate
    gains `reference: {envelope, content_sha256, page, placement}` with
    `placement` one of `signature_page`, `after_content`, `footer`.
  - Organisation settings take `final_page` too, as the org's DEFAULT (a
    sender may still choose per envelope; `per_page` stays a lock). Leaving it
    out of a `PUT /fancy-sign/org/settings` keeps the current value. Laravel
    hosts: run `php artisan migrate` for the new `final_page` column on
    `fancy_sign_org_settings`; a row without it reads as `always`. A custom
    `Repository` now receives `final_page` in `saveOrgSettings()`; one that
    does not store it reads back as `always`.
- **`Signing::previewDocument(array $input, ?string $orgId = null): array`**:
  the as-sent document MODEL, from the same build step `send()` uses: the
  document with the generated signature section appended as nodes
  (`signature_section: {placement, start}`), per-page fields as field nodes
  (`page_fields`), the footer line when there is no section, and the envelope's
  fields. Reference and hash read `PREVIEW, assigned when sent`. No row, event
  or mail; refused exactly as `create()`. `Renderer::render($model)` turns it
  into exactly the `preview()` PDF, and `send()`, `preview()` and
  `previewDocument()` now share one build-then-render path
  (`Renderer::build()` + `Renderer::render()`).

## [0.4.0] - 2026-11-19

### Added

- **`Signing::preview(array $input, ?string $orgId = null): string`**
  (CC-fancy-0047, owner-approved). The as-sent PDF exactly as `send()` would
  render it for the same input and organisation, before anything exists: the
  signature page, per-page initials or signatures from the organisation's
  `per_page` setting and every signature and date field in its place. It takes
  what `create()` takes and refuses bad input with the same `SignError`. No
  envelope, row, event or mail. The envelope reference and content hash lines
  read `PREVIEW, assigned when sent` (`Renderer::PREVIEW_PLACEHOLDER`), in the
  same position. `send()` and `preview()` share one render path, and a test
  holds the two PDFs to the same page count, content streams (every text
  position and field box) and text apart from those two lines. Additive;
  consumers do nothing.

### Changed

- CI: re-pin org third-party allowlist to 2614224

## [0.3.0] - 2026-11-18

### Added

- **Request changes** (owner-approved q_8c180eab). Beside Decline, the signer
  sends the sender a required message, bounded like a decline reason
  (`max_decline_reason`, 1000): `POST {prefix}/s/{token}/request-changes {text}`,
  `Signing::requestChanges()`. Recorded as a new event in the closed set,
  `signer.requested_changes` with `data.text`, chained, delivered through the
  0.2.0 host hook and readable from `events()`.
  - It does NOT end the envelope: the signer can still sign or decline.
  - It needs the view code's session, as decline does, and is refused after
    signing or declining.
  - A signer may ask up to `max_change_requests` times per envelope (default 5,
    a setting); the next is `limit_exceeded` (429) in the kit-wide error
    envelope.
  - The signer view carries `changes_requested` and `max_change_requests`.
  - Pinned by fancy-conformance 0.53.0 (`sign/chain` 0032-0033, `sign/otp`
    0020-0024).
- **Consumer action:** none required. A host closing deals from the hook should
  treat `signer.requested_changes` as "still open", not as a decline.

### Changed

- **CI: the lab-certificate gate verifies against the lab's rotated key list.**
  The lab's first signing key is retired: certificates it already issued still
  verify, and nothing new it signs ever can. Consumers do nothing.

- **Docs only (`AGENTS.md`):** an event's `data` from `Signing::events()` is an
  object under the database store (read `$event['data']->reason`), and the host
  hook should run on a prompt queue (`FANCY_SIGN_HOOK_QUEUE`) when the default
  one is slow. No code changed; nothing to do.

## [0.2.0] - 2026-11-18

### Added

- **The host hook** (owner-approved, q_c2b20c9e). Every event committed to an
  envelope's chain, every type in the closed set (`document.opened`,
  `signer.signed`, `signer.declined`, `envelope.completed`, `envelope.voided`
  and the rest), reaches the host as `FancySign\Events\EnvelopeEventRecorded`
  `{envelopeId, eventType, seq, at, actor, source}`, with `dedupeKey()`
  (envelope id and seq) for at-least-once delivery.
  - **Laravel:** dispatched as a Laravel event and passed to a bound
    `FancySign\Listener\SignListener`, both inside the queued job
    `FancySign\Laravel\DeliverEnvelopeEvent`, dispatched after the database
    commit (a rolled-back transaction delivers nothing) and retried (5 tries by
    default; `config('fancy-sign.hook')` sets connection, queue and tries).
  - **A listener's failure never fails or rolls back the request** that
    recorded the event: an async queue retries it; on the `sync` driver it is
    reported through the host's exception handler. Tested by a listener that
    throws during a whole signing ceremony, which still completes and chains.
  - **Without Laravel:** `new Signing(..., listener: $yourListener)`, called
    synchronously after each event is stored; what it throws is swallowed.
  - `AGENTS.md` shows closing a deal on `envelope.completed`.
- **Consumer action:** none. No job is queued until you listen for
  `EnvelopeEventRecorded` or bind a `SignListener`. Once you do, the delivery
  jobs run on your default queue (a queue worker must be running); with the
  `sync` driver they run inline.

## [0.1.0] - 2026-11-18

### Added

- The first release: designed to support simple electronic signatures (SES).
  Envelopes and signers; purpose-bound email one-time codes (view and accept);
  consent and intent captured as hashes; signature, initials and date fields
  from fine-print field nodes, a generated final signature page, and optional
  per-page initials or signatures that never land on the final page; a
  per-envelope hash-chained event log with engagement events; the final PDF as
  an incremental update over the as-sent one; an Ed25519-sealed `fsig_v1_`
  completion record; a certificate of completion (PDF and JSON); a verifier
  that names each failure. A Laravel bridge with migrations, sender, signer and
  public routes, and mail through the host's mailer.
- **Per-page initials or signatures are an organisation admin's setting.**
  `Signing::orgSettings()` / `setOrgSettings()`, `GET`/`PUT
  {prefix}/org/settings`, a `fancy_sign_org_settings` table, and
  `Laravel\OrgAdminPolicy` to name the admins (the default, `NoOrgAdmins`,
  names nobody). When an organisation turns it on, every envelope of that org
  carries it and a sender cannot override it (`invalid_request`); a draft takes
  the setting in force when it is sent, and a sent envelope keeps what it was
  sent with. A new error code, `forbidden` (403).
- **The reference for fancy-conformance's `sign/*` suites** (0.51.0): `sign/chain`,
  `sign/completion`, `sign/fields` and `sign/otp`, 73 rows exported from this
  package (`composer conformance:export`), replayed by `ConformanceTest` and
  guarded against drift by `DriftTest`. `Signing::codeDigest()` is public so the
  stored-code digest can be pinned for a port. Test dependency:
  `particle-academy/fancy-conformance` 0.52.0 (first-party).
- **Refusals are the kit-wide error envelope** (CC-fancy-0031, the shape
  fancy-http-guard emits): `{error, message, requestId}` plus the `x-request-id`
  header, and a 422 code as `validation_failed` with the code as its one item.
  fancy-http-guard's request id is reused when the host runs it. Pinned by
  `sign/otp` rows 0017-0019 in fancy-conformance 0.52.0.
- **Canonical JSON keeps an object an object whatever its keys**: `{"0": "a"}`
  is never hashed as `["a"]`. Event data read back from a store or a verify
  upload is decoded with objects kept as objects (`EventChain::rowsFromJson()`,
  the database store), so a chain verifies the same in PHP and in a Node port.
  Pinned by `sign/chain` rows 0027-0031.
- Needs `particle-academy/fine-print` 0.8.0 or later (signing fields and
  incremental updates).
- Test dependency: `laravel/framework`, the framework this package integrates
  with (the RULES.md carve-out), so the bridge is tested on the real branch.

### Changed

- **Docs:** `AGENTS.md` is now the guide to using this package (install, how to find it on the Fancy MCP catalog server once it is listed, API essentials, traps). The contributor notes it held moved to `CONTRIBUTING.md`, and `CLAUDE.md` is now a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
