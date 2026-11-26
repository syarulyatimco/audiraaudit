# AUDIRA — Architectural Decision Records

Format: context → decision → consequences. Newest last.

## ADR-001 Modular monolith on Laravel 12 (2026-11-13)
**Context.** CLAUDE.md §10 prescribes Laravel, Blade, Alpine, Tailwind, PostgreSQL, Redis.
**Decision.** One Laravel application, modules separated by namespace (`app/Services/<Module>`,
controllers per module folder), shared services used by both web UI and future REST API.
**Consequences.** Single deployable, single transaction boundary; module boundaries enforced by review now and an architecture test from Phase 2.

## ADR-002 Shared-schema multi-tenancy with defence in depth (2026-11-13)
**Context.** Strict isolation between audit firms is non-negotiable; small firms make
database-per-tenant operationally expensive.
**Decision.** `firm_id` on every tenant row + application `FirmScope` (fail-closed) + PostgreSQL
RLS (enabled **and forced**) keyed on `app.firm_id`, with the app connecting as a
`NOSUPERUSER NOBYPASSRLS` role. System mode (`TenantContext::runAsSystem`) is the only bypass and its call sites are enumerated in SECURITY.md.
**Consequences.** A missing `where firm_id` in application code cannot leak data. Every new tenant table must be added to an RLS migration (checklist item in TESTING.md). `set_config` values follow transaction rollback semantics — the middleware re-syncs at request boundaries.

## ADR-003 Users are not globally tenant-scoped (2026-11-13)
**Context.** Authentication must load a user before the tenant is known.
**Decision.** `users` has no global scope or RLS; controllers resolve users through
`$firm->staff()` or explicit `firm_id` checks (404 on mismatch). Email is globally unique (case-insensitive index), so one person = one firm account.
**Consequences.** A user cannot belong to two firms. If cross-firm consultants are needed later, introduce a `firm_memberships` table.

## ADR-004 Generic approvals engine (2026-11-13)
**Context.** CLAUDE.md §9 lists ten human-approval gates across many modules.
**Decision.** One polymorphic `approvals` table + `ApprovalService` + `Approvable` contract.
Segregation of duties enforced in the service *and* by a DB CHECK (`decided_by <> requested_by`).
One pending request per subject/type (partial unique index). Decisions are immutable rows.
**Consequences.** New modules (materiality, sampling, sign-off) only implement `Approvable` and add a decider rule in `config/audira.php`.

## ADR-005 Superadmin has no access to tenant audit data (2026-11-13)
**Context.** Audit files are confidential; platform staff need firm/billing administration only.
**Decision.** Superadmin is a separate user type with its own routes running in system mode,
limited to firms, plans and subscriptions. Firm routes reject platform users.
**Consequences.** Support cases that need data access require a future break-glass flow (Phase 10).

## ADR-006 Prices in integer sen with subscription snapshots (2026-11-13)
**Decision.** `price_per_user_sen` integers; subscriptions snapshot price and minimum users so a Superadmin price change never alters a running period.

## ADR-007 Front-end build without Vite/npm at runtime (2026-11-13)
**Context.** The build sandbox has no npm registry access; CLAUDE.md asks for Blade + Alpine + Tailwind.
**Decision.** Tailwind 3.4 standalone CLI compiles `resources/css/app.css` → `public/css/app.css`;
Alpine 3.15 is served from `public/js/alpine.min.js` (built from upstream source). Compiled assets are committed so the app runs without Node. `package.json` lets developers rebuild with npm normally (`npm install && npm run build`).
**Consequences.** No HMR; acceptable for a server-rendered app. Revisit Vite if JS grows substantially.

## ADR-008 Dependencies sourced from upstream git in the build sandbox (2026-11-13)
**Context.** Packagist was unreachable from the development sandbox.
**Decision.** Phase 1 was built and tested against packages cloned from their official GitHub
repositories at tagged releases (Laravel 12.72, PHPUnit 11.5). `composer.lock` is **not** shipped;
run `composer update` on a normal network to produce a lock file from Packagist.
**Consequences.** First install resolves fresh versions within the same constraints; rerun the test suite after installing.

## ADR-009 Sign-offs attest to a content hash (2026-11-14)
**Context.** A review sign-off is worthless if the paper can change afterwards.
**Decision.** Each `wp_signoffs` row stores the SHA-256 of everything it attests to (title, objective, work, conclusion, linked evidence *versions*, citations; for B1 the understanding sections). Any change recomputes the hash; active sign-offs are invalidated (never deleted) and the paper returns to draft. Uploading a new version of linked evidence also invalidates.
**Consequences.** Reviewers can always prove what they approved; teams must re-sign after edits.

## ADR-010 Platform-wide, immutable Audit Library (2026-11-14)
**Decision.** Library tables have no `firm_id` (shared, Superadmin-curated, read-only to firms). Versions move draft → published → superseded; one published version per standard (partial unique index). A DB trigger blocks any change to paragraphs of non-draft versions. Citations reference paragraph ids, so they keep pointing at the exact text relied on. Each version records its authorised source (title, URL and/or file with SHA-256). Only framework *structure* is seeded; no standard text is generated.
**Consequences.** Firm-specific methodology content will need a separate firm-scoped library extension (future).

## ADR-011 Pluggable malware scanning (2026-11-14)
**Decision.** `MalwareScanner` interface with `ClamdScanner` (production) and `BasicSignatureScanner` (development: EICAR, executable/script signatures). Scans run on the `documents` queue with tenant context restored; downloads require `clean`. Upload validation also checks the content-sniffed MIME type against a per-extension allow-list.

## ADR-012 TOTP MFA without an external IdP (2026-11-14)
**Decision.** In-app TOTP (RFC 6238) using `pragmarx/google2fa`, secrets in encrypted casts, last-used time step stored to stop replay, recovery codes stored as SHA-256 hashes. Mandatory roles configurable (`audira.mfa.required_for`). SSO/SAML can be added later for larger firms.

## ADR-013 Two-step trial balance import with immutable lines (2026-11-15)
**Decision.** Upload stores the file as a Document (hashed, scanned evidence) and parses rows into a pending import; the user confirms the header row and columns against a preview; activation validates strictly and writes `tb_lines`, which a trigger makes immutable. Active imports must balance (CHECK). A new import for the same period supersedes the previous one rather than editing it.
**Consequences.** Every figure in a lead schedule traces to an immutable line and to the exact source file. Corrections are re-imports or adjustments, never edits.

## ADR-014 Mapping keyed by account code; suggestions never auto-applied (2026-11-15)
**Decision.** `account_mappings` is unique per (engagement, account_code) so it survives re-imports and covers both years. Suggestions come from (1) the same client's earlier engagements and (2) ordered name rules in `config/audira.php`; a rule may target `null` to force manual judgement (e.g. borrowings current/non-current, overdrafts). Rules targeting an FSLI that the engagement does not use fall through to the next rule. Each mapping records its source (manual / carried_forward / rule / ai).

## ADR-015 Adjustment journal with segregation and frozen posting (2026-11-15)
**Decision.** Adjustments are balanced journals validated against the current TB. Posting requires engagement partner or manager and a person other than the preparer (service check + DB CHECK `posted_by <> prepared_by`). A trigger blocks changes to lines once posted or voided. Voiding is recorded, not deleted. Posting/voiding invalidates affected lead-schedule sign-offs.
**Consequences.** Corrected/uncorrected classification and approval against materiality are added in Phase 8 on top of this journal.

## ADR-016 FSLI templates are presentation captions, not standards content (2026-11-15)
**Decision.** Platform templates contain generic financial statement captions used to group a TB (corporate; strata for JMB/MC, selected automatically by client entity type). They do not encode disclosure requirements; those come from the Audit Library. Engagements copy a template and adapt it.

## ADR-017 Provider-independent LLM gateway (2026-11-16)
**Context.** CLAUDE.md requires that AUDIRA is not tied to one AI vendor; firms may need a regional or self-hosted model.
**Decision.** Agents and the runtime use a canonical message format (text, tool_use, tool_result blocks) and the `LlmClient` interface. Drivers translate to the Anthropic Messages API and the OpenAI Chat Completions API (which also covers Azure OpenAI and local OpenAI-compatible servers via `OPENAI_BASE_URL`). Models are chosen by task tier through `config/ai.php`, never named in agent code. Transport failures (connection, 429, 529, 5xx) are retryable; other 4xx are not.
**Consequences.** Adding a provider is one driver class. Provider-specific features (prompt caching, batch) are opt-in per driver later.

## ADR-018 Agent tools = agent allow-list ∩ requesting user's permissions (2026-11-16)
**Context.** An agent must never be able to do more than the person who started it, nor more than its role.
**Decision.** Each agent declares a tool allow-list in `config/ai.php`; each tool declares the permission it needs and runs only inside the run's engagement via `ToolContext`. At run time the model is offered, and may call, only tools in the intersection. Calls outside it are refused and logged as `tool_denied`. Phase 4 tools are read-only; agents produce suggestions that a person accepts through the normal services.
**Consequences.** Write-capable tools (drafting risks, procedures) in later phases must write *drafts* only and keep human approval gates (CLAUDE.md §9).

## ADR-019 Guardrails: schema, business rules and unverified figures (2026-11-16)
**Context.** Model output can be malformed, refer to non-existent accounts, or invent numbers.
**Decision.** Final output must match the task's JSON schema (one repair turn). Each agent's `guard()` removes items that fail business rules (unknown accounts/FSLIs, duplicates) and records violations. For narrative output, amounts ≥ 1,000 that do not appear in the data the tools returned are flagged as `unverified_figures` and shown to the user. Any violation ends the run as `needs_review`, never silently `completed`.
**Consequences.** Users see exactly what was removed or doubted. The citation guardrail (paragraph ids must resolve in the Audit Library) joins this layer with RAG in Phase 5.

## ADR-020 AI usage metered in credits against a plan allowance (2026-11-16)
**Decision.** Every model call writes an `ai_usage` row (tokens, provider cost in micros when prices are configured, credits = ceil(tokens / 1,000)). A firm's monthly allowance is `plans.ai_credits_per_user` × billable users; runs are refused once used. Both the allowance and prices are configuration, not code.
**Consequences.** Pricing can be tuned without deployment; cost visibility per firm is available to the Superadmin. Placeholder allowances must be set before launch.

## ADR-021 AI is off until a firm admin opts in (2026-11-16)
**Context.** Sending client data to an external provider is a confidentiality and PDPA decision for each firm.
**Decision.** `firms.ai_enabled` defaults to false. Enabling requires a firm admin and an explicit acknowledgement of what data is sent; who enabled it and when is stored and logged. Firms can disable individual agents. AI is also unavailable while no provider key is configured on the installation.
**Consequences.** No AI call is ever made for a firm that has not opted in; tests assert this.

## ADR-022 Materiality is computed, versioned and frozen (2026-11-17)
**Context.** CLAUDE.md §6: four materiality levels, rationale and approval history; never imply a fixed ISA percentage.
**Decision.** `materiality_assessments` holds one row per version (planning → revised → final). The benchmark amount is taken from AUDIRA's adjusted TB (or a manual basis with a mandatory explanation); overall, performance and clearly trivial amounts are computed on the server from the percentages the team enters. A DB trigger freezes approved versions (only approved → superseded is allowed); approving a revision supersedes the previous version in the same transaction. Partial unique indexes allow one approved and one open version per engagement. Percentages carry no defaults and the UI states that no standard prescribes them.
**Consequences.** Later modules read `Engagement::currentMateriality()`. Firm methodology ranges can be added as guidance without changing the model.

## ADR-023 Engagement-scoped approvals belong to the engagement partner (2026-11-17)
**Context.** Firm-role checks alone let any firm partner approve another partner's engagement.
**Decision.** `approvals.engagement_id` is set from `Approvable::approvalEngagement()`. Deciders need the firm role in `approval_deciders` **and** an engagement role in `approval_engagement_roles` (engagement partner for materiality, significant risks, conclusions and reporting; partner or manager for sampling plans). A request is refused if no one other than the requester could decide it, so the engagement partner cannot submit what only they may approve. Approval lists show engagement approvals only to people who can see the engagement.
**Consequences.** A sole practitioner needs a second team member to prepare and submit items for approval, which matches the segregation intent.

## ADR-024 Risk register: significance is approved, risks are withdrawn not deleted (2026-11-17)
**Decision.** Risks record level, FSLIs (pivot), assertions and inherent risk factors (validated enum arrays), likelihood × magnitude (a spectrum display, not a formula for significance), fraud and controls reliance. `is_significant` is the team's judgement; `significance_status` tracks partner approval and resets when substantive fields change. The two presumed fraud risks are keyed by `presumed_key`: management override is always significant and cannot be withdrawn; the revenue presumption can only be rebutted with recorded reasons. Withdrawn risks remain in the file with the reason.

## ADR-025 Planning working papers attest to planning data (2026-11-17)
**Decision.** Following B1 and lead-schedule papers, A1 / C1 / D1 are system working papers whose content hash includes the strategy, the risk register and the materiality in force. Sign-off gates replace the free-text conclusion requirement: D1 needs approved materiality; C1 needs both presumed risks addressed and all significant risks approved; A1 needs its required sections, approved materiality and approved significant risks. Any later change invalidates sign-offs.

## ADR-026 Agents cite only what they retrieved from the published library (2026-11-17)
**Context.** CLAUDE.md §4 forbids fabricated standards or paragraphs; the library may hold licensed text only.
**Decision.** `LibraryRetriever` searches published versions only (PostgreSQL full-text; plus pgvector similarity merged by reciprocal rank fusion when `AI_RAG_DRIVER=hybrid`, embeddings from an OpenAI-compatible endpoint). The `library_search` tool returns paragraph ids, citations and short excerpts. Guardrails keep a citation only if that paragraph was returned by `library_search` in the same run and is still published; anything else is removed and reported. Wording that presents a percentage as required by a standard is flagged.
**Consequences.** With an empty library, agents cite nothing rather than inventing references. The vector path requires pgvector in production and is untested in the build sandbox.

## ADR-027 Sampling: documented formulas, firm factors as inputs (2026-11-18)
**Context.** CLAUDE.md §7 forbids arbitrary sample sizes and representing judgemental selection as statistical.
**Decision.** Statistical sizes and bounds use the Poisson distribution, computed numerically (`SamplingMath::poissonUpperLimit`) rather than copied from a published table: MUS n = ⌈V·UL(0,c)/(TM − EM·EF)⌉, attributes = smallest n with UL(k,c)/n ≤ TDR, MUS evaluation by the cell method, attributes by the upper deviation limit. Factors that belong to a firm's methodology — the MUS expansion factor and the non-statistical assurance factor — have no defaults and must be entered with a rationale. Judgemental and haphazard selection are non-statistical by database constraint, have no computed size and require a reason per item; their projections are labelled indicative. Tolerable misstatement cannot exceed performance (or specific) materiality.
**Consequences.** Sizes may differ slightly from binomial or AICPA tables; the working paper shows the formula and every input.

## ADR-028 Approved sampling plans are frozen; selection is reproducible (2026-11-18)
**Decision.** Approval (engagement partner or manager, never the requester) must precede selection. Triggers freeze the population and parameters of approved plans and make the selection log immutable except for results. Selection uses PHP MT19937 seeded with a stored random seed over the population in upload order; the population SHA-256 and algorithm name are stored, and the plan page re-performs the selection to prove it.
**Consequences.** Changing a population after approval requires a new plan; reviewers and inspectors can re-perform any statistical selection.

## ADR-029 Client portal on the same tenant, separate surface (2026-11-19)
**Decision.** Client contacts are `users` of type `client` with `firm_id` and `client_id` (DB check), so RLS and tenant context work unchanged. They use `/portal` routes behind `portal` middleware; every firm route redirects them to the portal. Portal controllers re-check that the engagement belongs to the user's client (404 otherwise) and expose only PBC items in requested/submitted/accepted/returned states and sent messages. Portal users are free and excluded from billing.
**Consequences.** One identity system; a client contact belongs to one client of one firm (email unique), like staff (ADR-003).

## ADR-030 Nothing reaches the client without a person (2026-11-19)
**Context.** ROADMAP risk #2: AI client communication vs untrusted client messages.
**Decision.** Outbound messages are drafts until sent by a team member with `engagement.message_client`; a DB check requires `sent_by`/`sent_at` for sent messages and a trigger freezes them. AI drafts are stored with `author_type = agent` and `ai_run_id` and still need a person to send. Inbound client messages and document text are passed to agents only as labelled untrusted data. Email notifications contain a subject line and a portal link, never audit content.

## ADR-031 Material adjustments: firm-chosen basis, approval bound to the lines (2026-11-20)
**Context.** CLAUDE.md §9 requires human approval of material adjustments but does not define "material".
**Decision.** An adjustment is material when its total debits are at or above `audira.material_adjustment.basis` of the approved materiality (`om`, `pm` default, `ct`, or `all`); with no approved materiality, every adjustment is material. Approval (engagement partner, never the requester) snapshots a SHA-256 of the journal lines; posting requires an approved approval whose hash matches the current lines, and editing after a decision clears it. Preparer ≠ poster still applies.
**Consequences.** The basis is a firm-methodology choice (open decision for firms); a conservative default avoids silently posting large journals before planning is approved.

## ADR-032 Summary of audit differences informs, never concludes (2026-11-20)
**Decision.** Misstatement amounts are stored as recorded − audited per FSLI. Items below the approved clearly-trivial amount are listed but not accumulated. Uncorrected misstatements are compared individually, per FSLI (specific materiality where set, else overall) and in aggregate (both net and gross, the larger used for flags) with overall and performance materiality. The page states facts and flags; materiality of uncorrected misstatements and the effect on the opinion remain the engagement partner's judgement (completion approvals, Phase 9). Profit-effect netting across FSLIs is not attempted because direction on profit depends on the double entry, which findings do not record.
**Consequences.** Gross aggregation is conservative; the team can explain offsets in the completion memo.

## ADR-033 AI-drafted test results must quote verifiable evidence (2026-11-20)
**Decision.** The Testing & Evidence agent only sees untested items of the sample the user chose, with excerpts of engagement documents that mention each item reference. The guard keeps a result only if the quote is a verbatim substring of an excerpt offered for that item and (monetary tests) the amount relied on appears in the quote. Accepting records the result with the evidence link, and the accepting auditor becomes `tested_by`. The Findings agent may only use misstatement amounts AUDIRA computed for a sample (exception, factual total, projected remainder); judgemental amounts that cannot be traced are flagged for verification.
**Consequences.** Without extractable text (scanned images, OCR not configured) the agent drafts nothing for that item — a safe failure.

## ADR-034 Completion is staged: conclusions → EQR → completion (2026-11-21)
**Decision.** One `engagement_completions` row per engagement carries the final conclusions (hash-bound `final_conclusions` approval), the EQR record and the `completion` approval. Each stage has explicit gates computed live (and snapshotted into the approval request). The EQR, when an EQR reviewer is assigned, is recorded after the conclusions are approved; changing the conclusions after a decision clears both the approval and the EQR. The checklist locks once conclusions are submitted.
**Consequences.** The completion approval cannot be obtained while any working paper is unreviewed or any review note is open — the file is complete before the opinion is considered.

## ADR-035 The opinion is the partner's; the wording is the firm's (2026-11-21)
**Context.** CLAUDE.md: AI never issues or signs an opinion; never fabricate standards text.
**Decision.** The team records a proposed opinion; the engagement partner decides it through the `audit_opinion` approval and signs through `report_signoff`, both requiring password (and MFA code if enrolled) at the moment of approval (`audira.reauth_approval_types`). AUDIRA ships no auditor's-report wording: firms maintain templates per opinion type with placeholders; without a template a headings-only skeleton containing "[Insert …]" markers is generated, and sign-off is blocked until no placeholders or markers remain. Sign-off stores the body hash and an FS snapshot, freezes the report by trigger and sets the engagement to signed off (locking every module through `EngagementGuard`). No agent has a tool or output field for the opinion; the Completion agent's guard removes opinion wording.
**Consequences.** Firms must load their approved wording before the first sign-off (open item for onboarding).

## ADR-036 Financial statements in Phase 9 are primary statements only (2026-11-21)
**Decision.** AUDIRA presents the SOFP and SOPL from the adjusted TB by FSLI classification with prior year and balance checks; notes, policies, SOCE, cash flows and framework-specific formats (MFRS/MPERS/MPSAS, JMB/MC, cooperatives) remain team-prepared documents linked as evidence. The figures used at sign-off are snapshotted on the report.
**Consequences.** A full FS generator with notes per framework is a future module once firms supply templates.

## ADR-037 Gateway-agnostic invoicing; no tax assumed (2026-11-22)
**Context.** ROADMAP risk #5: gateway and tax treatment not specified.
**Decision.** AUDIRA issues its own invoices (numbering, amounts, frozen by trigger) and treats payment collection as a pluggable `PaymentGateway`. Only the `manual` driver (bank transfer + staff-recorded payment) is implemented; adding a hosted-checkout provider (e.g. an FPX/card provider) means a new driver with verified webhooks — no card data in AUDIRA. Tax is applied only when `AUDIRA_TAX_NAME` and `AUDIRA_TAX_RATE` are set; nothing is assumed about SST or other taxes.
**Consequences.** Billing works end to end today with manual collection; online payment and the tax position remain open decisions for the business.

## ADR-038 Monitoring is rules first, AI second (2026-11-22)
**Decision.** Health alerts come from deterministic rules evaluated daily per firm in tenant context (one open alert per rule, partial unique index), so they are reproducible and free. The Monitoring agent only summarises alerts and progress on request and has no write tools. Notifications go to the engagement partner and manager for new alerts only.
**Consequences.** No credits are consumed by scheduled monitoring; thresholds live in `audira.monitoring`.

## ADR-039 Break-glass support: firm-granted, time-boxed, metadata-only (2026-11-22)
**Context.** ROADMAP risk #7: support needs vs client confidentiality.
**Decision.** Platform staff have no standing access to firm data. A firm admin grants access with a reason for at most 72 hours (DB check), one grant at a time, revocable. The support view is a separate read-only admin page that renders metadata only (users and MFA state, engagement codes/statuses/dates, audit-trail event names) — never documents, working papers, correspondence, client names in engagement lists or figures — and logs every view to the firm's audit trail with a view counter.
**Consequences.** Support for content-level problems happens with the firm on a call; the firm keeps full control and evidence of access.

## ADR-041 Methodology is AUDIRA's own wording; firms own their copies (2026-11-14)
AUDIRA ships one methodology template written in its own words. Steps name the standard they respond to (e.g. "ISA 505") but quote nothing and leave paragraph numbers out, so no standards text is reproduced (consistent with ADR-010); the firm's reviewer adds paragraph references from its licensed copy. The template (firm_id NULL) is readable by every firm and writable only by platform seeding — enforced by the `SharedWithFirms` trait and split RLS policies (SELECT allows NULL firm_id; INSERT/UPDATE/DELETE require the tenant). Engagements receive a **snapshot** of a library when it is applied; later library edits never change an engagement under way.

## ADR-042 Programme rows: sign-off is the "Done by / Date" columns (2026-11-14)
Done by and Date are not typed — they are written by "Sign done" together with a SHA-256 of the row's typed content. Review needs a prior Done by someone else (DB CHECK) and the hash to still match. Any edit to a signed row clears both sign-offs, logging the cleared values. Signed rows cannot be deleted (trigger). These are working-paper-level sign-offs (like ADR-009), not §9 approvals, so they do not go through ApprovalService; the completion gate requires every row done and reviewed.

## ADR-043 Excel round trip without a spreadsheet library (2026-11-14)
Package installs are not available, and the needs are narrow, so `App\Support\Spreadsheets\XlsxWriter` writes SpreadsheetML directly (inline strings only — nothing a user typed becomes a formula; frozen header; hidden Row ID column). Upload reuses the hardened Phase 3 reader. Rows match on Row ID; rows missing from the file are left untouched (no deletes through Excel); unknown headings become custom columns; sign-off columns in the file are ignored.

## ADR-044 Copy-as-link tokens resolved at display time (2026-11-14)
Shortcuts are stored as plain tokens (`[[step:uuid]]`, `[[doc:uuid]]`) inside the text the auditor writes, and resolved when shown, under the current tenant scope. Renumbering a step or retitling a document therefore never breaks a link; a token from another firm cannot be resolved and shows as a broken link. `/links/…` gives a plain URL form that checks engagement access before redirecting.

## ADR-045 Financial statements are management's, prepared in the client portal (2026-11-14)
**Context.** Preparing the client's financial statements is management's responsibility; an auditor preparing them creates a self-review threat.
**Decision.** The statements and notes live in `client_financial_statements` and can only be written through portal routes by the client's own portal users (service check + portal middleware); no firm route writes them. Each submission is a frozen `client_fs_versions` row (trigger) with its SHA-256 and, when final, the approving directors and date. The audit team reviews: checks, tie-out of SOFP/P&L lines to the audited FSLI figures (auditor-only map), request changes, accept a director-approved version (differences must be explained) or re-open. Report sign-off requires an accepted version and snapshots its id and hash. The former TB-based statements page becomes "Audited figures" — the auditor's tie-out basis, not the financial statements.
**Consequences.** Clients must be invited to the portal before the report can be signed. Layouts contain captions only; applying the framework's disclosure requirements is management's job.

## ADR-046 PDFs from headless Chrome (2026-11-14)
**Decision.** `PdfRenderer` prints self-contained Blade views (inline CSS) with Chrome/Chromium `--print-to-pdf`, a throwaway profile, a dead proxy so documents cannot fetch anything, and a timeout. No PDF library is added. The browser sandbox stays on unless `AUDIRA_PDF_NO_SANDBOX=true` (containers running as root only).
**Consequences.** Production needs Chrome/Chromium installed; without it the PDF buttons are hidden and the routes return 503.

## ADR-047 Programme rows link to risk responses (2026-11-14)
**Decision.** `programme_rows.procedure_id` links a methodology step to a Phase 6 procedure (and so to its sampling plans). The link is part of the row's signed content hash; a linked row cannot be signed done while any of the procedure's sampling plans is not evaluated, mirroring the procedure completion rule.

## ADR-048 General ledger import reconciles to the TB (2026-11-15)
**Decision.** The GL follows the TB pattern: the source file is stored as a hashed, scanned document (or an existing engagement document is chosen), columns are confirmed against a preview, and activation re-reads the stored file and writes immutable `gl_lines`. Each account is reconciled: opening (GL "balance b/f" rows, else prior-year TB for balance-sheet accounts, nil for P&L) + movements = current TB closing. Differences are shown, not blocked — they are audit evidence to explain.

## ADR-049 Journal entry testing criteria are the team's choice (2026-11-15)
**Decision.** AUDIRA offers characteristics (weekend, flagged dates, period-end window, round amounts, threshold, users, infrequent users, journal types, keywords, accounts) and selects entries meeting a minimum number of them. No criteria set or threshold is presented as required. A saved test freezes the selection (max 500 entries), records a result per entry (exceptions need an explanation) and requires all results before the conclusion.

## ADR-050 Ageing buckets carry their starting age (2026-11-15)
**Decision.** Ageing listings differ between clients, so each bucket column is stored with a label and a "from (days)" value (guessed from the heading, confirmed by the team). Every row's buckets must add up to its total. Overdue analysis uses the bucket ages; the listing is reconciled to its FSLI's unadjusted TB balance.


## ADR-051 The audit team may edit management's draft; only management submits (2026-11-15)
**Context.** Clients asked for the audit team to be able to add rows and amounts to the draft statements with them (e.g. during the close meeting). ADR-045 kept all writes in the portal.
**Decision.** Amends ADR-045. The working draft (`client_financial_statements`) can be started and edited (statements, notes, Excel upload) by the client's portal users **or** by firm users holding `engagement.edit_client_fs` (engagement partner, manager, senior) through firm routes under Completion › Management FS › Working draft. Submitting a version and recording the directors' approval remain portal-only (`ClientFsService::assertClient`); accepted statements are frozen for everyone until re-opened; submitted versions stay immutable. Every save is logged as `client_fs.edited` with the side (client/firm) and rows added/removed/changed (no-op saves are not logged), and both sides see the same change history.
**Consequences.** Management's ownership is evidenced by its submission and directors' approval, and audit-team edits are visible to management. The engagement partner should consider the self-review threat when the team drafts content (ISQM/ethics) — the history makes the extent of audit-team involvement reviewable.

## ADR-040 Browser hardening baseline (2026-11-22)
**Decision.** All web responses carry a same-origin CSP, `frame-ancestors 'none'`, nosniff, strict referrer and permissions policies, COOP and HSTS on TLS; authenticated responses are `no-store`. Scripts still allow `'unsafe-inline'`/`'unsafe-eval'` because the standard Alpine build evaluates inline expressions.
**Consequences.** Moving to the Alpine CSP build with nonces is the next tightening step (SECURITY.md checklist).

## ADR-052 Audira Reader is an Office.js add-in served by AUDIRA (2026-11-26)
**Context.** Auditors build most working papers in Excel and want to open, save and sign them off without downloading and re-uploading files. Options were an Office.js (web) add-in, a VSTO/COM add-in for Windows, or embedding Excel for the web through Microsoft's WOPI programme.
**Decision.** An Office.js task-pane add-in ("Audira Reader", approved by the product owner 2026-11-26). It is not a separate application: the pane (`/reader/taskpane`), its plain JavaScript (`public/reader/js`, no build step) and the manifest (`/reader/manifest.xml`, generated from `APP_URL`) are served by the Laravel app, and the pane calls a stateless JSON API under `/api/reader`. Office.js itself loads from Microsoft's CDN, which add-ins require. Requirement set ExcelApi 1.8 (Excel 2019+, Microsoft 365, Excel on the web, Mac). Firms deploy it through Microsoft 365 centralised deployment.
**Consequences.** No new server stack and no installer; one codebase for Windows, Mac and web. Only `.xlsx` workbooks open in Excel (Office.js `Excel.createWorkbook`). The pane and its dialog pages are the only pages that may be framed (by Office hosts) and that load a third-party script; they carry their own CSP without `'unsafe-eval'`. Behaviour inside real Excel must be verified on Windows, Mac and the web before release (cannot be automated in CI).

## ADR-053 Excel sign-in: browser-approved pairing with PKCE, short-lived bearer tokens (2026-11-26)
**Context.** The pane runs inside Excel, where AUDIRA's session cookies are third-party (Excel on the web) and the login page's COOP header can cut the link between an Office dialog and the pane. Passwords must never be typed into the add-in, and MFA must still apply.
**Decision.** Modelled on the OAuth device grant with PKCE. The pane creates a pairing with `code_challenge = base64url(SHA-256(verifier))` and shows a short code (e.g. `KQ7M-4TZP`). The user approves on `/reader/connect/{pairing}` in a dialog or browser, behind the normal `auth` + `mfa` + `firm.active` middleware, after comparing the code. The pane polls `/api/reader/token` with the verifier; only the pane that started the pairing can redeem it, and the verifier is checked before any status is revealed. Pairings last 10 minutes and are single use. Tokens are `ar_` + 48 random characters, stored as SHA-256 only, valid 12 hours (`AUDIRA_READER_TOKEN_HOURS`), listed and revocable under Account & security, revoked on sign-out and on password change. Each request re-checks that the user is active, a firm user and that the firm is not suspended, then binds the tenant exactly as for browser sessions. Portal (client) users cannot use the reader.
**Consequences.** Works whether the dialog keeps its link to Excel or not (polling). The token sits in the pane's `localStorage`; the pane's strict CSP, short lifetime and revocation limit the impact of theft. Pairing rows exist before a tenant is known, so `ReaderAuthService` is a documented system-mode call site.

## ADR-054 Workbook edit locks, base-version saves and stamped copies (2026-11-26)
**Context.** Two people editing the same workbook offline would silently overwrite each other, and a workbook opened in a new Excel window has no link back to AUDIRA.
**Decision.** (1) **Checkout:** editing needs an exclusive lock (`document_checkouts`, one open row per document by partial unique index), held for up to 8 hours (`AUDIRA_READER_CHECKOUT_HOURS`); expired locks close automatically. While a lock is held by someone else, browser uploads of a new version are refused too. The holder may release; partners and managers may force-release (`engagement.release_checkouts`), logged. (2) **Base version:** a save must name the version it was opened from; if any version was added since, it is refused (409 `stale_version`) instead of overwriting. Saving goes through `DocumentService::addVersion`, so hashing, malware scanning and invalidation of linked working-paper sign-offs (ADR-009) apply unchanged, and the pane lists the sign-offs that will be lost before saving. (3) **Stamp:** the copy sent to Excel carries custom document properties (`AudiraHost`, `AudiraEngagement`, `AudiraDocument`, `AudiraVersion`, `AudiraVersionNo`, `AudiraTitle`) written by `WorkbookStamp`; the stored evidence is never modified and its hash is verified before each copy is made. The pane reads the properties to offer "Save to AUDIRA" in that window and updates them after each save.
**Consequences.** Saved versions contain the AUDIRA custom properties (harmless metadata). Workbooks that are not valid Open XML packages are sent unstamped; the pane then offers "Save it to AUDIRA" as a new document.

## ADR-055 Three-level working-paper sign-off with a per-engagement hierarchy (2026-11-27)
**Context.** Firms want papers signed by a preparer, a reviewer and a final reviewer, and want to decide who may sign each level on each engagement (product owner: "based on the hierarchy, up to who set up the file"), with every paper final reviewed.
**Decision.** `working_papers.status` gains `final_reviewed` and `wp_signoffs.role` gains `final_reviewer` (hash-bound like the others, ADR-009). `engagements.signoff_hierarchy` stores, for `prepare`, `review` and `final_review`, which engagement roles may sign; whoever may manage the engagement team (`manageTeam`: engagement partner, manager) sets it, changes are logged and apply to future sign-offs. Default (`config('audira.signoff_hierarchy')`): prepare — partner, manager, senior, staff; review — partner, manager; final review — engagement partner. EQR reviewers never sign papers. Whatever the hierarchy, the three sign-offs must be by three different people. Final review needs status Reviewed and no open review notes. **Return to preparer**: anyone in the review or final-review level (other than the preparer) can return a non-draft paper with a reason; all active sign-offs are invalidated, status → draft, and the reason is stored as an open review note flagged `is_return`. A review note raised on a reviewed or final-reviewed paper withdraws the review and final-review sign-offs (status → prepared). The completion gate requires every paper to be final reviewed.
**Consequences.** One-person reviews are no longer possible: a sole-practitioner engagement needs at least three people on the team to complete. The sign-off permissions in `config/audira.php` (`engagement.prepare_working_papers`, `engagement.review_working_papers`) no longer govern working-paper sign-offs; the hierarchy does (they still govern programme-grid rows).

## ADR-056 Coaching notes are kept in the file and never block (2026-11-27)
**Decision.** `coaching_notes` (tenant table with RLS) hold developmental feedback on a working paper, written by roles with `engagement.write_coaching_notes` (partner, manager, senior) to one team member or the whole team. They are visible to the engagement team, are not part of the signed content hash, do not change the paper's status and do not block any sign-off or completion gate. A database trigger refuses deletes and any change other than recording, once, that the coachee (or, for team notes, any team member other than the author) has read it.
**Consequences.** Coaching notes form part of the archived audit file; partners should keep them professional, as they may be seen by inspectors and the EQR reviewer.

## ADR-057 AUDIRA tab on Excel's ribbon, run in a shared runtime (2026-11-27)
**Context.** Users want the sign-off and note actions on Excel's top ribbon, not only in the side panel.
**Decision.** The manifest (version 1.1.0.0) nests `VersionOverridesV1_1` inside `V1_0`. Hosts with the SharedRuntime 1.1 requirement set get an **AUDIRA** custom tab — Sign-off (Mark prepared, Mark reviewed, Final review, Return to preparer), Notes (Review note, Coaching note), Workbook (Save to AUDIRA, Release lock), AUDIRA (Open panel, Sign in / out) — whose buttons are `ExecuteFunction` commands registered with `Office.actions.associate` in the task-pane page (one shared runtime, so the buttons share the pane's token and state). Older hosts fall back to the single Home-tab button. Each button acts on the working paper linked to the workbook in the window (found from the `Audira*` custom properties, ADR-054); if the workbook supports several papers the panel asks which. One-click actions (sign-offs, release) run and then show the panel with the result; actions that need text (return, review note, coaching note, save confirmation) open the panel with the field ready. Where RibbonApi 1.1 is available, `Office.ribbon.requestUpdate` greys out buttons that do not apply (`lib.js ribbonEnabled`, mirroring `signoffActions`); elsewhere buttons stay clickable and the server's refusal is shown. `window.confirm` is not used anywhere in the pane (not supported in Office add-ins); confirmations are in-pane.
**Consequences.** Firms that deployed the 1.0 manifest must re-upload the 1.1 manifest in the Microsoft 365 admin centre to get the tab. The server remains the only authority: the ribbon state is a display hint.

