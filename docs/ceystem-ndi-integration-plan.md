# CEYSTEM National Development Intelligence (NDI): integration plan

Status: this is the plan of 14 December 2026, kept as the record of what was decided and why. The system has since been built and differs in places:
it has its own pages under `/ndi`. The addresses suggested by the UI specification (`/intelligence`, `/explorer`, `/geography`, `/resources`, `/plans`,
`/projects`, `/government`) lead there. For the system as it is, read the [API](ndi-api.md), the [data dictionary](ndi-data-dictionary.md),
the [operations guide](ndi-operations-guide.md) and the [training guide](ndi-training-guide.md). The questions in section 8 are still the client's to answer.

Sources: the three documents in `Intergration Proposol/`:
- **Proposal**: *CEYSTEM Integrated National Development Database and Geographic Visualization System*, CDIC to the Praja Shakthi Secretariat, v1.0
- **DB spec**: *Database Architecture*, v1.0, 08 Dec 2026
- **UI spec**: *Web UI/UX Design Specification*, v1.0, 08 Dec 2026

The DB spec says its authors never inspected the real CEYSTEM schema (DB spec §14). This plan fills that gap: every "existing" item below was checked against this repo and the local database `ceylonica_live_20261102`.

---

## 1. What the documents ask for, in one page

The proposal turns GN-level baseline data into a five-level (GN → DS → District → Province → National) development-intelligence system. It is built **on top of** the existing Administration master and never replaces it.

| Layer | What it holds | Source document |
|---|---|---|
| Master classification | The 9 Administration components (Location, Person, Organisation, Goods, Services, Knowledge, Process, Time, Management) with their existing codes, levels and parent-child links, unchanged | Proposal §4, DB spec §1 |
| Geography | GN → DS → District → Province → National, kept separate from classification level | Proposal §5, §11 |
| Observations | One value per item × geo unit × period, with unit, source, verification status, evidence and access level. Stored at GN level only; higher levels are calculated | Proposal §5, App. 2; DB spec §5 |
| Village Resource Profile | Standard questionnaire in 10 categories (natural, physical, human, financial, social, institutional, cultural, food security/care, risk, identification), plus a resource asset register | Proposal App. 4 |
| Frameworks | Eight Capitals, Six Development Pillars, SDG 17 Goals / 169 Targets / Indicators | Proposal §7–9 |
| Mappings | Many-to-many links between Administration items and Capitals, Pillars and SDG targets. Each link has a relation type (direct / indirect / enabling), rationale, evidence, validity dates and approval | Proposal §9, DB spec §6 |
| Planning & governance | VDP 2027–2031, projects (budget, activities, schedule, indicators), CDC register (members, meetings, decisions, subcommittees, social audits), Praja Shakthi circular coordination | Proposal §6 |
| Analytics | Per-indicator aggregation rules: never sum percentages, coverage and sample size always shown | Proposal §11, DB spec §8 |
| Access | Role + organisation + subject scope + geographic scope + data class (public / internal / restricted / confidential) + time validity, enforced in the API, not just hidden in the UI | DB spec §11, UI spec §8, §16 |
| Quality & audit | 5 verification states, append-only verification log, audit log of every change (old value, new value, who, why) | Proposal §14 |
| UI | Administration Explorer centred on one factor with tabs (Overview, Capitals, Pillars, SDG, Resources, Projects, Risks, Evidence), national dashboard, map drill-down, Government Portal, reports, restricted admin console | UI spec |

Hard acceptance rules to design against (DB spec §13, UI spec §18):
1. No existing Administration code, label, level or parent link is changed.
2. Every mapping points at a real Administration record and has a rationale and status.
3. A government organisation can only reach its own subject and geographic scope, in the UI, the API and exports alike.
4. Every published value shows period, unit, rule, sample size or coverage, and quality status. A missing value is never shown as 0.
5. Everything works in Sinhala, Tamil and English.

---

## 2. What already exists in this application

| Proposal concept | What we already have | Gap |
|---|---|---|
| Administration master | `administrations` table: `ceycode` (6-char), `parent_ceycode`, `cey_level`, `namespace`, `section`, `level`, `parent`, tri-lingual names, `verification_status` (Pending / Needs Review / Verified), `verified_by`. Admin UI at `/administration-data`; CSV import via `php artisan administrations:import` | Only **6 of 9** components (Process, Time, Management missing). **The table is empty locally**, because the source CSV isn't in the repo. `--replace` import deletes and re-inserts, so **row ids are not stable** (see §4.1) |
| Data-collection taxonomy | `categories` (3,112 rows, all under `1` = Location), linked from `administrations.category_id` by `AdministrationCategoryLink` | Only Location has categories |
| Geography | `grama_niladharis` (14,044 GNs with `PCCODE`/`DCCODE`/`DSCCODE`/`CCODE` and tri-lingual province, district and DS names), `p_province` (9), `p_district` (25), `p_srilanka` (1), `gn_divisions` (14,051 GN polygons as JSON + bbox). `GnCode` handles case-sensitive CCODEs. Location API v1 for partners | No DS table (DS exists only as columns). No PostGIS. Administration GN rows and `grama_niladharis` are two geography sources, reconciled by `AdministrationGnSync` |
| Baseline observations | `category_data_<slug>` tables (one per leaf category, with `status` and `contributor_sub`), `village_topic_answers` (rapid-fire answers: `ccode`, `category_id`, `answer`, `quantity`, `status`), `p_gns` demographics (population by sex and age), housing/economy tables, `industry_surveys` | No common shape: no period, unit, source, evidence or access level. Housing tables are empty locally |
| Questionnaires | `questions` (6,559) + `/survey/:slug`, industry survey, external form builder (`ResearchFormsController`, app.ceylonica.org) | No link from a question to an indicator or unit, and no N/A-vs-0 distinction |
| Verification | Approvals for category data and rapid fire, and Administration "Verified" | Only 3 states. No append-only log and no evidence |
| Identity & roles | Keycloak realm `celonica-admin`; roles `super_admin`, `admin`, `moderator`, `user`; `users.keycloak_sub` | No organisations, no geographic or subject scope, no data classes |
| UI shell | React 18 + Vite + MUI, route code-splitting, `LanguageContext` (si/ta/en), `@mui/x-charts`, `@mui/x-data-grid`, `maplibre-gl` + `leaflet`, `VillageMap3D`, GN page, contributor shell `/user`, admin workspace `/admins` with tool catalogue | No NDI pages |
| Audit / evidence | Laravel logs, `uploads` volume | No audit table, no private evidence storage with checksums |
| Analytics | Village progress, leaderboard (`ContributionScoring`) | No aggregation rules or results table |

Bottom line: the **master data, geography, contributor flow, approvals, trilingual UI and maps exist**. What's missing is everything the proposal calls "linked layers": frameworks, mappings, a unified observation model, org/scope access, planning/CDC, aggregation and the NDI screens.

---

## 3. Architecture decisions

| # | Decision | Why |
|---|---|---|
| A1 | **New PostgreSQL schema `ndi` in the same database**, created by ordinary Laravel migrations. UUID primary keys for new tables, `timestamptz`, snake_case. Nothing in `public` is altered, except the import fix in A2 | DB spec §3, §9. Keeps the "additive only" acceptance rule testable: the migration diff never touches `public` tables |
| A2 | **Reference Administration by CEYCODE, not by `administrations.id`.** `ndi.admin_item_ref` stores `ceycode` (the stable key) plus `administration_id` as a cached pointer, refreshed by a sync command. Change `administrations:import` from delete-and-insert to an **upsert keyed on `ceycode`** before any mapping is created | `--replace` currently gives every row a new id. Any FK to `administrations.id` would silently point at the wrong factor after the next import |
| A3 | **Geography = a view `ndi.geo_unit`** built from `p_srilanka` / `p_province` / `p_district` / distinct DS from `grama_niladharis` / `grama_niladharis`, keyed by the official codes (`PCCODE`, `DCCODE`, `DSCCODE`, `CCODE`) with level and parent code. Materialise it only if it gets slow | The DB spec forbids a second geography tree. `CCODE` is already the key used everywhere (GN page, rapid fire, Location API) |
| A4 | **PostGIS deferred to Phase 5**, and done as a dump/restore into `postgis/postgis:16-3.4`, never a volume swap | Current maps run on `gn_divisions.polygons` JSON. PostGIS is only needed for spatial aggregation of land areas and asset geometry. The current image is Alpine (musl) and the PostGIS image is Debian (glibc); reusing the data directory risks broken text indexes |
| A5 | **Observations: new canonical tables plus adapters, no data migration.** `ndi.observation` / `observation_value` / `observation_geo` hold new NDI data. Existing sources (`category_data_*`, `village_topic_answers`, `p_gns`) are exposed through adapter jobs that write observations with `source_record_ref` back to the original row | DB spec L2 "source lineage". The live contributor flow keeps working unchanged |
| A6 | **Keep Keycloak as the only identity provider.** Add realm roles for actions (`ndi_viewer`, `ndi_contributor`, `ndi_verifier`, `ndi_analyst`, `ndi_org_admin`, `ndi_steward`). Organisation membership and scope live in `ndi` tables keyed by `keycloak_sub` | DB spec §11 says not to build a parallel account system. Roles say *what* you may do; the `ndi` scope tables say *where* and *on which subjects* |
| A7 | **Scope enforced server-side in one place**: an `NdiScope` service + middleware that turns the caller's scopes into a query constraint, used by every NDI read, write and export. PostgreSQL RLS later, as defence in depth | UI spec §16: unauthorised data must never reach the browser. Same single-rule pattern as `GnRecordScope` |
| A8 | **REST under `/api/ndi/...`**, not `/api/v1/...` | `/api/v1` is already the partner Location API behind `LocationApiKey`. Reusing it would mix API-key and Keycloak auth |
| A9 | **Aggregation is precomputed** by a queued job (Redis is already in the stack) into `ndi.indicator_result`, per indicator, using its rule. Dashboards read results only | Proposal §11: traceable rule, inputs, period and coverage. Keeps dashboards fast at 14k GNs |
| A10 | **Village Resource Profile questionnaire built natively** (new `ndi.questionnaire_field` linked to `ndi.indicator`), reusing SurveyPage / SurveyKit UI parts. Not the external form builder | Each answer must carry indicator, unit, N/A vs blank vs 0, evidence and verification. The form builder stays for free-form research forms |
| A11 | **Frontend: new lazy-loaded route groups**, reusing `LanguageContext`, `@mui/x-charts`, `maplibre-gl`, the admin theme for console screens, and the existing GN page as the GN/Village profile | Spec route `/reports` already exists as a placeholder and is replaced. `/village/:adminRef` becomes tabs on `/gnpage/:gnName/:ccode` instead of a duplicate page |
| A12 | **No AI in scope** until Phase 7. When it arrives, every AI suggestion is stored as a *pending* mapping with a confidence score and evidence, never auto-approved | Proposal §16 |

---

## 4. Data model (schema `ndi`)

Names follow the DB spec. "→" means foreign key.

### 4.1 Reference & integration
- `integration_source`: registry of sources (CEYSTEM admin CSV, SDG tracker, VDP template, rapid fire, category data, resource profile).
- `admin_item_ref`: `ceycode` UNIQUE, `administration_id` (cached), `section`, `cey_level`, `parent_ceycode`, names si/en/ta, `valid_from` / `valid_to`, `source_version`. Filled by `php artisan ndi:sync-admin-refs`, which reconciles counts and code uniqueness and reports orphans.
- `source_record_ref`: (`source_id`, table, primary key) for lineage from adapters.

### 4.2 Frameworks (loaded from approved masters only)
- `capital` (8), `pillar` (6): code, names si/en/ta, description, `framework_version`, active.
- `sdg_goal` (17) → `sdg_target` (169) → `sdg_indicator`.
- `indicator`: code, names, definition, unit, data type, **direction** (higher-is-better / lower-is-better / neutral, per Proposal §9), frequency, `aggregation_method`, denominator indicator, access class.

### 4.3 Mappings (all have `relation_type` direct/indirect/enabling, `relevance`, `rationale`, `evidence_required`, `status` pending/approved/rejected, `proposed_by`, `approved_by`, `valid_from` / `valid_to`)
- `admin_capital_map`, `admin_pillar_map`, `admin_sdg_target_map`, `admin_indicator_map`, `project_*_map`.

### 4.4 Observations & resource profile
- `observation`: indicator →, period start/end, observed_at, method, `collector_sub`, `status`, `access_level`, `missing_reason` (blank / not-applicable / no-data), `source_record_ref_id`.
- `observation_value`: one typed value (numeric / text / boolean / json) + unit + bounds. A check constraint ensures exactly one value is set.
- `observation_geo`: observation → `geo_code` + `geo_level`, role, optional geometry (Phase 5).
- `village_profile`: `ccode`, period, LIFe code (inactive until defined), status.
- `questionnaire_section` / `questionnaire_field`: field id, question si/en/ta, type, unit, required, options, indicator →, admin `ceycode`.
- `resource_asset` + `resource_asset_attribute`: name, type, quantity / unit, condition, ownership, operating status, lat/lng, location verification.
- `risk_profile`: hazard, micro-location, exposed sector, mitigation, response capacity, period.

### 4.5 Evidence, verification, audit
- `evidence_record`: file in **private** storage (not `public/`), SHA-256 checksum, access class, metadata.
- `observation_evidence` (many-to-many).
- `verification_log`: append-only; previous and new status, verifier, comment. Statuses: Unverified, Community-verified, Officially-verified, Expert-verified, Rejected/Needs-correction.
- `audit_log`: table, row, old and new JSON, `actor_sub`, reason, approval. Written by a model observer on every `ndi` write. Exports and restricted-record reads are logged too.

### 4.6 Organisation & access
- `organization` (+ type: government institution, DS office, CDC, NGO…), `user_org_role` (`keycloak_sub`, org, role, valid_from / valid_to), `organization_scope` (org, `geo_code` + level with descendants, `subject_ceycode` prefix or indicator group, `access_level`, validity).

### 4.7 Planning & governance
- `development_plan` (VDP per GN, 2027–2031), `plan_capital_assessment`, `plan_problem_opportunity`, `plan_strategic_outcome` (pillar →).
- `development_project` (status: proposed / approved / active / paused / completed / cancelled), `project_location` (+ `coverage_share`, so budgets spanning several GNs aren't double-counted), `project_indicator` (baseline / target / achieved), `project_activity`, `project_budget`, `project_funding`, `expenditure_record`.
- `cdc` (GN →, established, status), `cdc_member` (person ref, role, appointment and end dates; roles start as **Proposed/Verify** until checked against the official guideline), `cdc_meeting`, `cdc_decision`, `cdc_subcommittee`, `social_audit`.

### 4.8 Analytics
- `aggregation_rule` (indicator, geo level, method SUM / COUNT / weighted mean / ratio-of-sums / median / category distribution / spatial union, formula JSON, min sample, version, approval).
- `indicator_result` (indicator, `geo_code`, period, value, sample size, coverage %, rule version, `calculated_at`, quality status). Each run records which inputs it used.

Person-level data (CDC members, beneficiaries) goes in its own tables with `access_level = confidential` by default, and is masked in every aggregate. Public aggregates suppress small counts (threshold set at Phase 0).

---

## 5. API (`/api/ndi`, Keycloak bearer, scope-filtered)

| Endpoint | Purpose | Permission |
|---|---|---|
| `GET /factors?q=&section=&level=` | Search by CEYCODE or si/en/ta name, with classification path | public (public fields) |
| `GET /factors/{ceycode}` / `/children` | Factor header + tree | public |
| `GET /factors/{ceycode}/profile?geo=&period=` | Tab data: mappings (approved only, unless reviewer), indicators, results | read + scope |
| `GET /geo/{code}` / `/children` | Geography navigation, limited to permitted areas | read + scope |
| `GET /observations` · `POST /observations` | Query or submit | collect + assigned geography |
| `POST /observations/{id}/verify` | State change, appends to log | verifier + scope |
| `POST /evidence` · `GET /evidence/{id}` | Upload / signed download | by access class |
| `GET /analytics/indicators/{code}?geo=&period=` | Result + rule + coverage | analytics |
| `GET /frameworks/{capitals\|pillars\|sdg}` | Masters | public |
| `GET/POST /mappings` · `POST /mappings/review` | Mapping workflow | steward |
| `GET /me/scope` | The caller's orgs, roles and scopes | authenticated |
| `GET/POST /plans`, `/projects`, `/cdc` | Planning & governance | scope |
| `GET /exports/{report}` | Same scope as on screen, logged | export |

Every list endpoint is paginated. Responses always include `period`, `unit`, `status` and `coverage` when they carry values.

---

## 6. Frontend

| Route | Screen | Notes |
|---|---|---|
| `/intelligence` (+ `/sdg`, `/capitals`, `/pillars`) | National dashboard: KPI cards, Sri Lanka map, pillar / capital / SDG summaries, regional table, data-gap alerts | Map selection drives every panel |
| `/explorer`, `/explorer/factor/:ceycode` | Administration Explorer: search, classification tree, factor header (code, path, level, status), geography selector, tabs | The core screen (UI spec §5–6) |
| `/geography/:level/:code` | DS / District / Province / National aggregate profiles | GN level reuses the GN page |
| `/gnpage/:gnName/:ccode` | Existing GN page + new tabs: Resource Profile, Capitals, Plans, Projects, CDC, Evidence | Instead of a new `/village/:adminRef` |
| `/resources` | Questionnaire workspace, resource register, community validation, profile report | Reuses SurveyKit / SurveyProgress parts |
| `/plans`, `/projects` | VDP editor and project registry | |
| `/government` (+ `/subjects`, `/reports`) | Organisation workspace: my scope, subject dashboard, data requests, exports | Admin theme |
| `/reports` | Replaces today's placeholder | Indicator / Capital / SDG / Pillar / data-quality reports, PDF + Excel (reuse `SimpleXlsxWriter`) |
| `/admin/mappings`, `/admin/indicators`, `/admin/access`, `/admin/quality`, `/admin/frameworks` | Restricted console, added as tools in `config/adminTools.ts` | Appear in the `/admins` workspace catalogue |

Shared components to build once: `GeoScopeSelector` (cascading, remembers selection across tabs), `ClassificationTree`, `FactorSearch`, `KpiCard` (value, unit, period, coverage, status), `MappingBadge` (direct/indirect/enabling × approved/pending/rejected, text plus colour), `EvidencePanel`, `AuditTimeline`, `DataStateNotice` (no data / N/A / pending / rejected / stale / access denied), and `MapWithTable` (a choropleth with a missing/unverified legend and an accessible table fallback).

Styling follows the existing system: Poppins, `#2d5e41`, admin theme for console and government screens. Public dashboards should follow the GN page style. Every label goes through `LanguageContext`.

---

## 7. Delivery plan

Sizes are relative, for two developers. Real dates depend on the Phase 0 inputs.

### Phase 0: Inputs & groundwork (S)
- Get the missing source files: the Administration CSV/xlsx, the SDG 17/169 tracker (Excel), the VDP 2027–2031 template, the CDC Guideline PS/DAD/PSS/01/25/G, Circular PS/DASA/Circular/7/2025, and *Village resource profile questions EN.docx*. **None of these are in the repo; only the three summary PDFs are.**
- Decisions in §8 signed off.
- Load `administrations` locally and in staging. Change the import to an upsert on `ceycode` and add a test proving ids and codes survive a re-import.
- Allow sections Process / Time / Management in the admin page and import validation.
- **Exit:** the master is loaded and stable, and the source files and decisions are recorded.

### Phase 1: NDI foundation (M)
- `ndi` schema migrations: reference, frameworks, mappings, evidence, verification, audit, organisation/scope (§4.1–4.6).
- `ndi:sync-admin-refs`, the `ndi.geo_unit` view, framework importers (capitals, pillars, SDG from the tracker).
- `NdiScope` service + middleware, audit observer, private evidence disk.
- Keycloak: new realm roles, set up by extending `scripts/local-identity-security.py`.
- Tests: an "additive-only" test (the migration leaves every `public` table untouched), a scope negative test, the import-stability test.
- **Exit:** masters browsable through the API, scope enforced, audit rows written.

### Phase 2: Explorer MVP + mapping workflow (M)
- `/explorer` search / tree / factor profile with Overview + Evidence tabs; Capitals / Pillars / SDG tabs showing approved mappings.
- `/admin/mappings` review queue (propose → approve/reject with rationale), `/admin/frameworks`.
- **Exit:** UI spec checklist items 1–2 and 4 pass for real CEYCODEs in all three languages.

### Phase 3: Observations & Village Resource Profile (L)
- `indicator` registry + `/admin/indicators`. Questionnaire model for the 10 categories, with N/A vs blank vs 0.
- `/resources` workspace: draft, progress, evidence upload, resource register with map pin, community validation, verification queue with all 5 states.
- Adapters: rapid-fire answers, `category_data_*` and `p_gns` demographics become observations with lineage.
- GN page: Resource Profile + Evidence tabs.
- **Exit:** a pilot GN can complete, verify and report a profile end to end.

### Phase 4: Organisations & Government Portal (M)
- Organisation admin (`/admin/access`), membership with validity dates, scope editor.
- `/government` workspace, scoped dashboards, data requests, logged exports.
- **Exit:** positive and negative authorisation tests pass for UI, API and export (out-of-scope GN, subject, expired role, restricted record).

### Phase 5: Aggregation & intelligence dashboards (L)
- `aggregation_rule` per indicator type, the result job, coverage and quality flags, and a validation suite against hand-calculated samples (Proposal §11 table).
- `/intelligence`, `/geography/...`, capital / pillar / SDG dashboards, time series, choropleth with missing and unverified states.
- PostGIS migration (A4) if land-area or asset spatial aggregation is needed by then.
- **Exit:** every displayed value shows rule, period, coverage and status, and the results match the samples.

### Phase 6: VDP, projects & CDC (L)
- VDP editor (baseline pulled from the profile, eight-capital assessment, problems/opportunities, vision, pillar outcomes, project pipeline, 5-year investment plan, MEL).
- Project registry with `coverage_share`, budgets, activities and indicators. CDC register with Proposed/Verify role states, meetings, decisions, subcommittees and social audits.
- Project progress and SDG target progress are reported separately (Proposal §6.4).
- Work breakdown of the client's workbook (44 steps): progress of each plan step by step, tasks with person, due date and status, yearly targets, annual review and plan versions. The workbook cites `VDP (suggestions) (2)(2).pdf`, which was not supplied; the fields follow the workbook's own descriptions.
- **Exit:** a pilot GN's VDP links each project to a pillar, capital, SDG target and indicator, with no double-counted budgets at DS level.

### Phase 7: Pilot, hardening, rollout (M)
- Pilot GNs / DS chosen by the Secretariat; data cleaning; training material; performance at 14k GNs; backup/restore drill; penetration and authorisation testing.
- Optional: AI-assisted classification and anomaly flags as pending suggestions only (A12).

Order relative to the documents: Proposal phases 1–5 map to Phases 0–1 / 3+6 / 2+5 / 5 / 7 above. I've moved the Explorer earlier than the proposal does because the UI spec calls it the core interaction, and it proves the master-data link before observations depend on it.

---

## 8. Decisions and inputs needed before building

1. **Eight Capitals master list.** The proposal names Human, Social, Natural, Physical, Economic, Institutional, Cultural and Technological. The resource profile uses *Financial* (not Economic) and has only seven. App. 4.4 says not to invent an eighth. An approved list is needed.
2. **Six Pillars**: official names and definitions (App. 4.9 flags them as unverified).
3. **SDG indicator set**: global UN indicators or Sri Lanka's national set? Who is the custodian of each?
4. **LIFe Code**: meaning, owner, format. The field stays inactive until then.
5. **Geography authority**: is `grama_niladharis` + `gn_divisions` the official boundary dataset and version, or will the Survey Department supply one?
6. **Organisations**: the initial list and who approves each organisation's scope.
7. **Data classes & small-cell threshold** for public aggregates; legal basis for person/health/welfare data (the `users` table already holds NIC and date of birth).
8. **Pilot GN / DS selection**, hosting (proposal §22: Secretariat server), and whether production stays on this stack.
9. **Where Process / Time / Management come from**: an extension of the CEYCODE workbook, or defined in the system?
10. **Ownership** of the codebase changes between this team and CDIC (Proposal §21).

---

## 9. Risks specific to this codebase

| Risk | Mitigation |
|---|---|
| `administrations:import --replace` regenerates ids, breaking mappings | A2: reference by CEYCODE, upsert import, stability test |
| Two geography sources (Administration GN rows vs `grama_niladharis`) drift | A3 + an `AdministrationGnSync` report as a Phase 1 data-quality check |
| Case-sensitive CCODEs (`VKcAA` ≠ `VKCAA`) | Always go through `GnCode::canonical` |
| Category data tables have drifted schemas | Adapters read through `CategoryDataSchema`, never by raw column assumptions |
| Alpine → PostGIS image collation change | Dump/restore only (A4) |
| `/api/v1` clash with the Location API | A8 |
| Local DB had no Administration data and lost data after 9 Nov | Restore a current dump before Phase 0, and add a scheduled `pg_dump` of the local volume |
| Scope bugs leak restricted data | A7 single enforcement point + negative tests in CI for every endpoint |
