# Ceylonica

<!-- impeccable:product-schema 1 -->

## Platform

web

Ceylonica is a geographic and Grama Niladhari (GN) data application with authenticated management screens. Its source includes GN divisions and mapping, administrator accounts, approvals, questions, surveys, and category records. No target demographic is established by this documentation.

## Current delivery

The `/admins` route opens `AdminWorkspacePage`, protected for the `super_admin` realm role. Its URL-backed views are Overview, All tools, Data collections, Location API, and Administrators (`view=overview|tools|data|api|accounts`, with Overview as the default). The Administrators view retains `AdminsPage` and its existing account operations.

The searchable catalogue contains 23 tools grouped into Review, Content, Locations, People, Contribute, and Explore, with role-based visibility. The super-admin rail has nine core destinations; All tools exposes the complete catalogue. The placeholder Users and Reports modules are described as unavailable and their routes remain intact. Static notifications are no longer advertised in the main interface. Visibility is not authorization: route and backend checks remain authoritative.

Overview and Data collections use aggregate totals, review queues, and category collection counts from `GET /api/admin/workspace`. The endpoint requires `super_admin`, returns no record payloads, and uses a read-only, repeatable-read transaction on PostgreSQL. Unknown counts are null and display as a dash; a numeric zero means an empty result. Collection links open the existing category records tool with a `category` query parameter.

The Location API view (`/admins?view=api`) lets super administrators create project keys with fixed `gn:read` scope and explicit Never expires or 7/30/90-day expiry, inspect usage/status, and revoke access. Creation still defaults to 30 days. Active keys can change expiry without changing their secret through the super-admin-only `PATCH /api/admin/location-api/keys/{id}/expiry`; timed durations start when saved. Expired or revoked keys cannot be revived this way. `expires_at: null` means no automatic expiry, while revocation remains effective. The raw secret appears once; only its hash is stored. Admin-session previews support GN code and coordinates. Partner endpoints return an allowlisted set of multilingual GN names, codes, and province/district/division hierarchy. Coordinate matching uses stored boundary polygons and exact official-code mapping; it does not guess names or call an external geocoder. Unknown fields remain null. The feature adds a local `location_api_keys` table without altering GN/content data. The subsequent nullable-expiry migration preserves existing expiry dates. Temporary test keys are rolled back; user-created keys are retained, including the existing key explicitly set to Never expires locally as requested by the user. Deployment and production changes were not performed. See `docs/location-api.md` for the API contract and integration instructions.
Preserve Keycloak authentication and GraphQL administrator operations: register, update role, activate, and deactivate. Preserve existing data, working functions, routes, role checks, loading/error feedback, and account state handling. The user forbids data/function deletion and production modifications. This delivery is local only: no Git push and no production writes.

The visual direction is white rounded cards, a pale gray canvas, emerald accents, compact navigation, and actual data summaries. The public site retains `frontend/src/theme/theme.ts`; `frontend/src/theme/adminTheme.ts` applies through the shared `AdminLayout`.

## CEYSTEM National Development Intelligence (NDI)

NDI is part of Ceylonica, not a separate product. It lives at `/ndi` (frontend `frontend/src/ndi`, API `/api/ndi`, database schema `ndi`) and implements the CEYSTEM integration proposal in `Intergration Proposol/` (Proposal, Database Architecture, Web UI/UX). Those three documents are a proposal that may still change, not an approved specification; treat their requirements as the current direction and record open decisions rather than hard-coding them as final.

NDI keeps the CEYSTEM Administration master (`public.administrations`, nine components, CEYCODE hierarchy) unchanged and links everything to it by CEYCODE. On top of it: GN-level observations with verification tiers and audit logs; aggregation to DS, district, province and national by each indicator's own rule (never averaging percentages); the village resource profile questionnaire from proposal Appendix 4; Eight Capitals, Six Development Pillars and SDG mappings; village development plans (VDP), projects and CDC records; scoped organisation access with an active `super_admin` as national data steward.

The Universal Data Card (client guideline, 2026-12) is the centre of `/ndi/explorer`: one Administration item in one place, filtered by place AND subject on the server, with eight tabs that are never hidden. Location items that Rapid Fire asks about carry Yes / No / Not sure, saved as the same answer, and Rapid Fire shows the same card face. Pictures come from open catalogues with owner and licence and say "not checked yet" until the steward approves them; laws are proposed for groups of items and count after approval; parents missing in the master are kept beside it. Rules, acceptance list and decisions: `docs/ndi-data-card-plan.md`.

Open product decisions, per the proposal: the official Eight Capitals list (the documents disagree), the meaning of the LIFe code, Six Pillar definitions, indicator owners and units, and the Process, Time and Management components (absent from the Administration data). The circular and the council guideline were supplied on 2026-12-17 and their rules are in `CdcRules.php`. The client's work breakdown for councils and village plans (44 steps, supplied 2026-12-17) is in `ndi_work_breakdown.txt`; `PlanSteps.php` counts where a plan stands in it. It cites `VDP (suggestions) (2)(2).pdf`, which was not supplied, so the plan's fields follow the workbook and `PlanReadiness.php` holds our own checklist. Sinhala and Tamil wording is a working translation until a native reader has approved it. Primary NDI users are not yet confirmed.

Guides: `docs/ndi-operations-guide.md` (install, backup, restore), `docs/ndi-training-guide.md`, `docs/ndi-integration-guide.md`, `docs/ndi-api.md`, `docs/ndi-data-dictionary.md` and `docs/ndi-data-card-plan.md`. After an update, run the migrations and then `php artisan ndi:setup`.

## Evidence

Verified in `frontend/src/App.tsx`, `frontend/src/pages/AdminWorkspacePage.tsx`, `frontend/src/config/adminTools.ts`, `frontend/src/components/Sidebar.tsx`, `frontend/src/pages/AdminsPage.tsx`, `frontend/src/pages/BulkDataPage.tsx`, `frontend/src/pages/LocationApiPage.tsx`, `docs/location-api.md`, and `backend/app/Http/Controllers/AdminWorkspaceController.php`. The user supplied the visual reference and preservation/local-only constraints.
