# Contributing to particle-academy/fancy-sign (PHP)

Notes for anyone, human or agent, working ON this package's code. How to USE the
package is in [AGENTS.md](./AGENTS.md); what it is, is in [README.md](./README.md).
`CLAUDE.md` is a symlink to this file, so Claude Code reads these notes when it
works in this repo.

This file describes **this repository's code**: its API, its invariants and its
traps. Process rules (release lifecycle, publishing, version policy, backports)
live in the envelope's `RULES.md` and are never copied here.

Design: the envelope's `.ai/plans/fancy-sign.md` (CC-fancy-0036). This repo is
phase 1, SES. Wire contract: plan section 5.10, as implemented by the routes in
`routes/fancy-sign.php`.

## Layout

| where | what |
|---|---|
| `src/Signing.php` | the framework-free core: every sender and signer operation |
| `src/Chain/EventChain.php` | the per-envelope hash chain, the closed event set |
| `src/Completion/Completion.php` | the `fsig_v1_` record, token and Ed25519 seal |
| `src/Verify/Verifier.php` | verify(final, completion, events?) with named failures |
| `src/Pdf/Renderer.php` | as-sent PDF, final PDF (incremental update), certificate |
| `src/Repository/` | the storage contract and the in-memory store |
| `src/Laravel/` | provider, database store, mailer, sender policy, controllers |
| `src/Support/CanonicalJson.php` | compatibility facade over fancy-hash-chain's legacy canonical JSON |
| `src/Support/HostData.php` | refuses host data the chain cannot hold, before anything changes |
| `src/Data/CanonicalDocument.php` | `fsig-data-1`, data mode's canonical form (floats printed as ECMAScript does) |
| `src/Data/SignatureRecord.php`, `DataCompletion.php` | data mode's `fsig_sig_v1_` per-signature record and `fsig_v2_` completion |
| `src/Data/FinalRecord.php` | data mode's `fsig_fin_v1_` record of the host's final PDF hash (`attachFinal`) |
| `src/Data/DataTree.php` | the only reads INTO host data: pointer resolution, the `last-word` image check |

## Invariants

- **Cryptographic operations use the standard library.** sodium, `hash`,
  `hash_hmac`, `random_int`, `random_bytes`. The dependency-free fancy-hash-chain
  package supplies the shared canonical bytes and generic chain walk. Signing
  keeps its event types, payload fields and envelope-scope checks.
- **Secrets are stored hashed.** Link tokens and session tokens as SHA-256;
  codes as `HMAC-SHA256(app key, envelope|signer|purpose|code)`. A code goes to
  the mailer and nowhere else: never an event, a log or a response.
  `HttpTest` pins that the stored rows never contain the code or the token.
- **Codes are consumed by pull.** `Repository::pullOtp()` removes the row in the
  same operation that reads it. A wrong guess puts it back with one more
  attempt; at the limit it stays, locked. The accept code is checked LAST in
  `sign()`, so a request refused for another reason does not burn it.
- **Redaction.** Unknown, expired and wrong codes are all `otp_invalid` on the
  wire; the reason is in the `otp.failed` event. Only `otp_locked` differs.
- **Order of the ceremony**: view code, consent, document opened, then sign.
  `consent_required` and `not_viewed` enforce it.
- **Canonical JSON refuses floats.** Anything hashed (event data, the
  completion record, the mark) holds integers or strings. A drawn mark is
  quantised to integers on `Renderer::GRID` before it is stored or hashed.
  Placement rects (floats) live on the envelope and never in an event.
- **Host data is checked before anything changes.** `CanonicalJson` throws raw
  exceptions, and an operation that has spent a code or saved a status by then
  cannot take it back. `Support\HostData` refuses the same values first:
  step-up evidence before `consumeCode()`, the actor at the top of every sender
  method that changes something before its event, text at `validated()`, a void reason before the status is saved. The
  check in `Signing::event()` is a net for what has nothing before it (the
  consent version, `attachFinal`'s actor), never a replacement. `HostDataTest` compares the whole store
  before and after. It never runs on stored rows, so it cannot stop old evidence
  verifying.
- **Storage widths are checked on new writes, not old evidence.**
  `StorageBounds` follows every bounded string column in the migrations.
  Actors are at most 191 UTF-8 characters, organisation ids at most 64; indexed
  text cannot contain NUL. Both shipped stores enforce these constraints.
  Envelope status writes run inside their event's append callback. A custom
  repository must roll back callback writes if the append fails. The additive
  `AtomicRepository` interface groups completion's events and final state in
  one transaction; both shipped stores implement it. A rollback removes only
  that batch from the held host notifications. Earlier committed events stay.
- **The verifier does not claim an event list is whole.** The sealed head is
  `envelope.completed`; a list cut after it verifies, by fancy-conformance
  `sign/completion` `0010`, and because a v0.7.0 host listener could store such
  a list. Requiring `seal.applied` is a contract change, not a fix.
- **`page.viewed` and `document.rendered` are the only client-sourced
  events** (`EventChain::CLIENT_TYPES`), and `EventChain::append` refuses any
  other pairing. Show them labelled as browser-reported.
- **Data mode (CC-fancy-0052) is primitives, never a workflow.** `send()`
  mails no one; only `invite()` mints a link; `inviteNextGroup()` flips the next
  group to `pending` WITHOUT mail; nothing follows completion. A change that
  makes the package decide when someone is invited, or what happens after a
  signature, is outside the CC.
- **`attachFinal` decides "already attached" from the CHAIN, inside the
  append.** `Signing::event()`'s `guard` reads the chain for a
  `document.finalized` under the store's lock, and its `after` stores the
  final record with the event, so two concurrent calls cannot both attach and
  the event never lands without its record. `AttachFinalTest` proves it with a
  store whose envelope reads are stale; a check on `envelope.final` fails it.
- **Data mode never reaches `buildAsSent()`.** No as-sent or final blob, no
  PDF; `preview()`/`previewDocument()` go through `pdfPreviewEnvelope()`, which
  refuses a data envelope. `DataModeTest` asserts the only blob is `data/{id}`.
- **Data arrives as JSON text or stdClass, never an assoc array**, and the
  HTTP routes read `data` from the raw body (`SenderController::input()`):
  `$request->only()` decodes with `assoc: true`. `DataHttpTest` fails against
  the `only()` version (verified when it was written). The required
  `data_sha256` catches any drift at create time.
- **Floats are refused everywhere except `fsig-data-1`.** The data itself is
  the only hashed thing that may hold floats; records, events and marks keep
  `CanonicalJson`.
- **pdf mode is 0.6.0 byte for byte.** `PdfModeUnchangedTest`, the
  conformance goldens, `SigningOrderTest` and `FinalPageTest` pin it. The data
  branches key on `document.mode` (`isData()`), and an envelope stored without
  it is pdf.
- **The ceremony is live:** nothing presentational is stored on a data
  envelope or put in its SignerView. `LiveCeremonyTest` holds allow-lists of
  keys; a new key there is a decision.
- **The as-sent PDF is a byte-for-byte prefix of the final one.** The final
  PDF is made only by fine-print's `Incremental::overlay`. `as_sent_bytes` is in
  the sealed record, so the prefix check needs no file of ours.
- **Field placement comes from fine-print.** Node fields by id; the final-page
  fields are `final-signature-{signer}` and `final-date-{signer}`; per-page
  marks fold into one `every-page-{kind}-{signer}` field with many placements.
- **One build-then-render path for the as-sent document.** `Renderer::build()`
  makes the model, `Renderer::render()` makes the PDF; `send()`, `preview()`
  and `previewDocument()` all go through `Signing::buildAsSent()`. Never render
  the as-sent document any other way.
- **`final_page: always` is 0.4.0 byte for byte.** `Renderer::section(flow:
  false)` must stay identical to the blocks fine-print's `Signable` makes for a
  signature page; `FinalPageTest` compares against `Signable::write` with
  0.4.0's options. A fine-print change to that page shows up there first.
- **`auto` is measured, never estimated:** the section flows only when
  rendering it after the content adds no page; otherwise it is the signature
  page. Without a section, the reference and hash are a footer line drawn by
  `Incremental::overlay`, so the as-sent prefix property still holds.
- **`settings.order: parallel` is 0.5.0 exactly.** Signer `order` input is
  read only under `sequential`; under `parallel` it stays the list position.
  `SigningOrderTest` pins the 0.5.0 chain for a two-signer run, and the
  conformance goldens (`sign/*` scenarios) must not move. A `waiting` signer
  has no link; `openLink()` refuses one anyway (`not_your_turn`) before any
  event, so a planted or replayed link reveals nothing.
- **Every chain event goes through `Signing::event()`**, which tells the host
  hook (`tell()`) after the store returns. Never append to a chain any other
  way, or the host silently misses an event. Inside `holdingEvents()` (all of
  `sign()`, and so every completion) the telling is HELD until the operation's
  writes are saved, so a listener on `envelope.completed` or `seal.applied`
  reads a completed envelope with its completion and may call `attachFinal()`;
  `HostHookAfterSaveTest` fails if an event reaches the host before its save.
  Holding changes when the host hears, never the chain. The hook can never fail the
  request: `tell()` swallows, and the Laravel bridge's `QueuedSignListener`
  catches and reports; each guard has a test that throws through it
  (`SignListenerTest`, `HostHookTest`). The event carries no `data`, so nothing
  secret leaves the chain through it.
- **The sealed record has a closed key set** (`Completion::KEYS`,
  `SIGNER_KEYS`); `wellFormed()` refuses anything else.
- **Legal claims.** The plan's section 10 wording only. `ClaimsTest` greps the
  README, `AGENTS.md`, this file, the changelog and composer.json for forbidden
  phrases.

## Conformance (`sign/*` in fancy-conformance)

This package is the REFERENCE for the five `sign/*` suites a port
(fancy-sign-js) is held to. `tests/Conformance/Export.php` authors every row and
computes every golden by running this package; `composer conformance:export`
writes them into `../fancy-conformance/suites/sign/`. `ConformanceTest` replays
the installed rows; `DriftTest` re-exports to a temporary directory and fails if
a byte moved.

- **Append rows, never insert.** Ids are never renumbered.
- **A red DriftTest is a contract change**, not a test to fix: re-export, review
  the diff in fancy-conformance, release it, and move the exact pin in
  `require-dev`.
- **Nothing platform-dependent reaches a golden:** no PDF bytes (zlib), no
  rects (floats), no random ids. Placement is pinned as page numbers.
- **`sign/stored-chain` is the one suite `Export.php` never writes.** It holds
  rows the released v0.7.1 stored on SQLite, and `StoredChainTest` requires
  their exact head hash and row count. Red there means evidence already in a
  host's database stopped verifying: fix the code, never the fixture. Any change
  to `EventChain`, `CanonicalJson` or `DatabaseRepository` has to keep it green.
  That includes integers above 2^53, which v0.7.1 accepted and hashed. MySQL and
  PostgreSQL are not covered.
- Locally the fixture set comes from `../fancy-conformance` through
  `composer.local.json`.

## Traps

- **Working against an unreleased fine-print or fancy-conformance**: install
  with the gitignored `composer.local.json`, which points path repositories at
  `../fine-print` and `../fancy-conformance`:
  `COMPOSER=composer.local.json composer update`. CI resolves the real
  constraints from Packagist.
- **The Laravel suite boots a hand-built kernel** (`tests/Support/TestApp.php`),
  no testbench, on in-memory SQLite with the array mailer.
- **The verify endpoint takes the PDF as a multipart file.** A PDF is binary and
  cannot travel inside a JSON body.

## Changelog

Update `CHANGELOG.md` in the same commit as the change.
