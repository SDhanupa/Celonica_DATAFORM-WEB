# NDI data dictionary

For developers, data stewards and analysts who read the NDI database directly. All tables are in the PostgreSQL schema `ndi`.
The list of columns was taken from the database itself on 2026-12-17; after a migration, check it with `\d ndi.<table>` in `psql`.

## How to read the data

* **Areas** are identified by their P-code: province `LK7`, district `LK72`, DS division `LK7218`, GN division `LK7218060`.
* **Administration items** are identified by `ceycode`. The master itself is `public.administrations`; NDI reads it and never writes to it.
* **Periods** are text: a year (`2026`) or a month (`2026-05`).
* **No value is not zero.** When there is no answer, the value is empty and `missing_reason` says why: `not_applicable`, `no_data` or `not_collected`.
* **Current rows only:** use `WHERE is_current AND status <> 'rejected' AND status <> 'draft'` on `observations` and `item_facts`. Older versions stay in the table.
* **Percentages** must not be averaged. `indicator_results` already holds the right figure for every area, calculated from the counts behind it.
* **Access classes:** `public`, `internal`, `restricted`, `confidential`. An export must respect them. The application does; a direct query does not unless it
  runs as the role `ndi_web` with the session settings that the application uses.
* **People** appear as `*_sub`, the account id in Keycloak, next to the name at that time.
* Columns ending in `_en`, `_si` and `_ta` hold the same text in English, Sinhala and Tamil.
* `created_at` and `updated_at` are the times a row was first written and last changed. They are left out below.

A `●` means the column must have a value. `→` names the table it refers to.

## Geography and the Administration master

### `geo_units`

Provinces, districts, DS divisions, GN divisions and the country as one list, with the parent of each. Built from CEYSTEM's own location tables; refreshed by `ndi:refresh-geography`.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `level` | text |  |  |
| `code` | text |  |  |
| `parent_code` | text |  |  |
| `name_en` | text |  |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `gn_count` | whole number |  |  |

### `gn_units`

Every GN division on one row with its DS division, district and province.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `gn_code` | text |  |  |
| `ccode` | text |  |  |
| `name_en` | text |  |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `ds_code` | text |  |  |
| `ds_en` | text |  |  |
| `ds_si` | text |  |  |
| `ds_ta` | text |  |  |
| `district_code` | text |  |  |
| `dis_en` | text |  |  |
| `dis_si` | text |  |  |
| `dis_ta` | text |  |  |
| `province_code` | text |  |  |
| `pro_en` | text |  |  |
| `pro_si` | text |  |  |
| `pro_ta` | text |  |  |

### `gn_shapes`

GN boundaries, simplified for the web map.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `gn_code` | text, 20 | ● |  |
| `geom_coarse` | JSON | ● |  |
| `geom_detail` | JSON | ● |  |
| `centroid_lat` | number | ● |  |
| `centroid_lng` | number | ● |  |
| `min_lat` | number | ● |  |
| `max_lat` | number | ● |  |
| `min_lng` | number | ● |  |
| `max_lng` | number | ● |  |
| `built_at` | date and time | ● |  |
| `geom` | geometry(MultiPolygon,4326) |  |  |

### `boundary_overlaps`

Pairs of GN divisions whose mapped areas cover the same ground.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `gn_a` | text, 20 | ● |  |
| `gn_b` | text, 20 | ● |  |
| `share` | number | ● | share > 0 and share ≤ 1 |
| `checked_at` | date and time | ● |  |

### `boundary_decisions`

Which of two overlapping divisions keeps the shared ground on the NDI map.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `gn_a` | text, 20 | ● |  |
| `gn_b` | text, 20 | ● |  |
| `keeps` | text, 20 | ● |  |
| `note` | text | ● | not empty |
| `decided_by_sub` | text, 64 | ● |  |
| `decided_by_name` | text |  |  |
| `decided_at` | date and time | ● |  |

### `admin_item_refs`

Every version of each Administration item that NDI has seen, so that old links stay readable.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `admin_id` | whole number | ● |  |
| `version` | whole number | ● | version ≥ 1 |
| `ceycode` | text, 6 |  |  |
| `parent_ceycode` | text, 6 |  |  |
| `section` | text, 40 | ● |  |
| `code` | text, 64 |  |  |
| `level` | text, 20 |  |  |
| `cey_level` | whole number |  |  |
| `name_en` | text |  |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `change_type` | text, 10 | ● | `added`, `changed`, `removed`, `restored` |
| `changed_fields` | text[] |  |  |
| `valid_from` | date and time | ● |  |
| `valid_to` | date and time |  |  |
| `sync_id` | whole number | ● | → `admin_ref_syncs` |

### `admin_ref_syncs`

Each comparison with the Administration master, and what it found.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `started_at` | date and time | ● |  |
| `finished_at` | date and time |  |  |
| `source_version` | text |  |  |
| `rows_seen` | whole number | ● |  |
| `added` | whole number | ● |  |
| `changed` | whole number | ● |  |
| `removed` | whole number | ● |  |
| `restored` | whole number | ● |  |
| `duplicate_ceycodes` | whole number | ● |  |
| `actor_sub` | text, 64 |  |  |
| `actor_name` | text |  |  |

### `factor_aliases`

Other names people use for an Administration item.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `ceycode` | text, 6 | ● |  |
| `alias` | text | ● | not empty |
| `language` | text, 2 | ● | `en`, `si`, `ta` |
| `created_by_sub` | text, 64 | ● |  |
| `created_by_name` | text |  |  |

### `classification_proposals`

Items people propose for the Administration master. They are exported to its maintainers; NDI never adds them itself.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `section` | text, 20 | ● | `Location`, `Person`, `Organisation`, `Goods`, `Services`, `Knowledge`, `Process`, `Time`, `Management` |
| `parent_ceycode` | text, 6 |  |  |
| `parent_proposal_id` | whole number |  | → `classification_proposals` |
| `cey_level` | whole number | ● | cey_level ≥ 1 and cey_level ≤ 8 |
| `name_en` | text | ● | not empty |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `definition` | text |  |  |
| `rationale` | text | ● | not empty |
| `evidence` | text |  |  |
| `kb_record_id` | whole number |  | → `kb_records` |
| `status` | text, 10 | ● | `pending`, `approved`, `rejected`, `added` |
| `proposed_by_sub` | text, 64 | ● |  |
| `proposed_by_name` | text |  |  |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |
| `exported_at` | date and time |  |  |
| `added_ceycode` | text, 6 |  |  |

## Frameworks and links

### `capitals`

The Eight Capitals.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 32 | ● |  |
| `name_en` | text | ● |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `description` | text |  |  |
| `sort_order` | whole number | ● |  |
| `framework_version` | text, 40 | ● | where the names come from |
| `ref_code` | text |  | code of the guideline: `CAP-01`, `PIL-01` and so on |
| `active` | yes/no | ● |  |

### `pillars`

The Six Development Pillars.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 32 | ● |  |
| `name_en` | text | ● |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `description` | text |  |  |
| `sort_order` | whole number | ● |  |
| `framework_version` | text, 40 | ● | where the names come from |
| `ref_code` | text |  | code of the guideline: `CAP-01`, `PIL-01` and so on |
| `active` | yes/no | ● |  |

### `sdg_goals`

The 17 Sustainable Development Goals.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● | id ≥ 1 and id ≤ 17 |
| `title_en` | text | ● |  |
| `title_si` | text |  |  |
| `title_ta` | text |  |  |

### `sdg_targets`

Their official targets.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `goal_id` | whole number | ● | → `sdg_goals` |
| `code` | text, 10 | ● |  |
| `description_en` | text | ● |  |
| `description_si` | text |  |  |
| `description_ta` | text |  |  |

### `sdg_indicators`

Their official indicators, with method, tier and the direction that counts as progress.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `target_id` | whole number | ● | → `sdg_targets` |
| `code` | text, 16 | ● |  |
| `description_en` | text | ● |  |
| `unit` | text |  |  |
| `custodian` | text |  |  |
| `direction` | text, 14 | ● | `higher_better`, `lower_better`, `maintain` |
| `calculation_method` | text |  |  |
| `disaggregation` | text |  |  |
| `tier` | text, 8 |  |  |

### `sdg_monitoring`

A national or local target for an SDG indicator: baseline, target value and year.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `sdg_indicator_id` | whole number | ● | → `sdg_indicators` |
| `geo_level` | text, 10 | ● | `national`, `province`, `district`, `ds`, `gn` |
| `geo_code` | text, 20 | ● |  |
| `indicator_id` | whole number |  | → `indicators` |
| `baseline_value` | number | ● |  |
| `baseline_year` | whole number | ● | baseline_year ≥ 1990 and baseline_year ≤ 2100 |
| `baseline_source` | text | ● | not empty |
| `target_value` | number | ● |  |
| `target_year` | whole number | ● | target_year ≥ 1990 and target_year ≤ 2100 |
| `current_value` | number |  |  |
| `current_period` | text, 7 |  | `2026` or `2026-05` |
| `current_source` | text |  |  |
| `responsible_organization_id` | whole number |  | → `organizations` |
| `responsible_agency` | text |  |  |
| `limitations` | text |  |  |
| `created_by_sub` | text, 64 | ● |  |

### `sdg_observations`

Figures entered for such a target.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `monitoring_id` | whole number | ● | → `sdg_monitoring` |
| `period` | text, 7 | ● | `2026` or `2026-05` |
| `value` | number | ● |  |
| `source` | text | ● | not empty |
| `recorded_by_sub` | text, 64 | ● |  |
| `recorded_by_name` | text |  |  |

### `factor_mappings`

Links from an Administration item to a Capital, a Pillar, an SDG target, another component, an indicator or an official document, with reason, evidence, decision and end date.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `ceycode` | text, 6 | ● |  |
| `target_type` | text, 12 | ● | `capital`, `pillar`, `sdg_target`, `component`, `indicator`, `document` |
| `capital_id` | whole number |  | → `capitals` |
| `pillar_id` | whole number |  | → `pillars` |
| `sdg_target_id` | whole number |  | → `sdg_targets` |
| `relation_type` | text, 10 | ● | `direct`, `indirect`, `enabling` |
| `relevance` | text, 6 | ● | `high`, `medium`, `low` |
| `rationale` | text | ● | not empty |
| `evidence` | text |  |  |
| `status` | text, 10 | ● | `pending`, `approved`, `rejected` |
| `proposed_by_sub` | text, 64 | ● |  |
| `proposed_by_name` | text |  |  |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |
| `valid_from` | date | ● |  |
| `valid_to` | date |  |  |
| `suggested` | yes/no | ● |  |
| `confidence` | number |  |  |
| `suggestion_method` | text, 40 |  |  |
| `suggestion_run_id` | whole number |  | → `ai_suggestion_runs` |
| `target_ceycode` | text, 6 |  |  |
| `assessed_on` | date | ● |  |
| `indicator_id` | whole number |  | → `indicators` |
| `governance_document_id` | whole number |  | → `governance_documents` |

### `media_register`

Pictures of Administration items. Everybody sees an approved one and one from an open catalogue; another waiting one is seen by the person who added it and the national data steward.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `ceycode` | text, 6 | ● |  |
| `path` | text, 120 | ● | file below `uploads/` |
| `sha256` | text, 64 | ● | once for each item, rejected ones aside |
| `mime` | text, 20 | ● | `image/jpeg`, `image/png`, `image/webp` |
| `width`, `height`, `size_bytes` | whole number | ● | above 0 |
| `alt_text` | text | ● | 3 to 300 characters |
| `owner` | text | ● | photographer or owner |
| `source` | text |  |  |
| `licence` | text, 16 | ● | `own_work`, `permission`, `government`, `public_domain`, `cc_by`, `cc_by_sa` |
| `licence_version` | text |  | as its owner states it, such as `CC BY-SA 4.0` |
| `licence_url` | text |  | text of the licence |
| `origin` | text | ● | `person`, `catalogue` |
| `basis` | text |  | how it was found; needed for `catalogue` |
| `status` | text, 10 | ● | `pending`, `approved`, `rejected` |
| `is_primary` | yes/no | ● | one for each item, approved only |
| `added_by_sub` | text, 64 | ● |  |
| `added_by_name` | text |  |  |
| `reviewed_by_sub`, `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  | needed once decided |
| `review_note` | text |  | needed when rejected |
| `created_at` | date and time | ● |  |

### `factor_parents`

Parents of Location items for which the master gives none. The view `factor_links` joins them to the parents of the master; `by_code` tells them apart.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `ceycode` | text, 6 | ● | one parent for each item |
| `parent_ceycode` | text, 6 | ● |  |

### `ai_suggestion_runs`

Each request for AI suggestions: what was asked, which model answered, what it used.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `ceycode` | text, 6 | ● |  |
| `method` | text, 40 | ● |  |
| `model` | text, 80 | ● |  |
| `input_hash` | character(64) | ● |  |
| `status` | text, 20 | ● | `ok`, `refused`, `truncated`, `invalid`, `error` |
| `suggestions` | JSON | ● |  |
| `dropped` | JSON | ● |  |
| `error` | text |  |  |
| `input_tokens` | whole number |  |  |
| `output_tokens` | whole number |  |  |
| `cache_read_tokens` | whole number |  |  |
| `cache_write_tokens` | whole number |  |  |
| `duration_ms` | whole number |  |  |
| `actor_sub` | text, 80 |  |  |
| `actor_name` | text, 200 |  |  |

## Questionnaire and answers

### `resource_categories`

Headings of the Village Resource Profile questionnaire.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 40 | ● | a fixed pattern |
| `section` | text, 24 | ● | `identification`, `natural`, `physical`, `human`, `financial`, `social`, `institutional`, `cultural`, `food_security`, `risk` |
| `name_en` | text | ● |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `capital_id` | whole number |  | → `capitals` |
| `pillar_id` | whole number |  | → `pillars` |
| `ceycode` | text, 6 |  |  |
| `status` | text, 20 | ● | `defined`, `awaiting_definition` |
| `sort_order` | whole number | ● |  |

### `indicators`

Every question and calculated indicator: unit, kind of answer, limits, how it is added up, who may see it, what it is linked to.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 40 | ● | a fixed pattern |
| `name_en` | text | ● |  |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `definition` | text |  |  |
| `unit` | text, 40 |  |  |
| `value_type` | text, 12 | ● | `number`, `percent`, `boolean`, `category`, `text` |
| `direction` | text, 14 | ● | `higher_better`, `lower_better`, `neutral` |
| `aggregation` | text, 16 | ● | `sum`, `count_true`, `mean`, `median`, `weighted_mean`, `ratio`, `distribution`, `none` |
| `numerator_id` | whole number |  | → `indicators` |
| `denominator_id` | whole number |  | → `indicators` |
| `weight_id` | whole number |  | → `indicators` |
| `profile_section` | text, 24 |  | `identification`, `natural`, `physical`, `human`, `financial`, `social`, `institutional`, `cultural`, `food_security`, `risk` |
| `ceycode` | text, 6 |  |  |
| `capital_id` | whole number |  | → `capitals` |
| `pillar_id` | whole number |  | → `pillars` |
| `sdg_indicator_id` | whole number |  | → `sdg_indicators` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `min_public_sample` | whole number | ● | min_public_sample ≥ 1 |
| `frequency` | text, 10 | ● | `annual`, `monthly`, `once` |
| `active` | yes/no | ● |  |
| `question_en` | text |  |  |
| `question_si` | text |  |  |
| `question_ta` | text |  |  |
| `required` | yes/no | ● |  |
| `options` | JSON |  | `array` |
| `show_if` | JSON |  | `object`, `indicator_code` |
| `sort_order` | whole number | ● |  |
| `calculation_method` | text |  |  |
| `denominator_note` | text |  |  |
| `disaggregation` | text |  |  |
| `data_owner` | text |  |  |
| `verifying_authority` | text |  |  |
| `rule_version` | whole number | ● |  |
| `category_id` | whole number |  | → `resource_categories` |
| `min_value` | number |  |  |
| `max_value` | number |  |  |
| `evidence_required` | yes/no | ● |  |

### `aggregation_rules`

Every version of how the answers of GN divisions become the figure of a larger area. Written by the database when the rule of an indicator changes;
a new version starts as proposed. The current one has no `valid_to`.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `indicator_id` | whole number | ● | → `indicators` |
| `version` | whole number | ● | version > 0 |
| `method` | text, 16 | ● | as `indicators.aggregation` |
| `numerator_id` | whole number |  | an indicator |
| `denominator_id` | whole number |  | an indicator |
| `weight_id` | whole number |  | an indicator |
| `min_sample` | whole number | ● |  |
| `approval_status` | text, 8 | ● | `proposed`, `approved` |
| `approved_by_sub` | text, 64 |  |  |
| `approved_by_name` | text |  |  |
| `approved_at` | date and time |  |  |
| `approval_note` | text |  | the decision it rests on |
| `valid_from` | date | ● |  |
| `valid_to` | date |  | valid_to ≥ valid_from |

### `village_profiles`

One profile per GN division and period, and its state.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `period` | text, 7 | ● | `2026` or `2026-05` |
| `life_code` | text, 40 |  |  |
| `status` | text, 20 | ● | `draft`, `submitted`, `community_validated`, `verified`, `needs_correction` |
| `organization_id` | whole number |  | → `organizations` |
| `created_by_sub` | text, 64 | ● |  |
| `submitted_by_sub` | text, 64 |  |  |
| `submitted_by_name` | text |  |  |
| `submitted_at` | date and time |  |  |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |

### `observations`

Every answer, with source, collector and state. A corrected answer is a new row; `supersedes_id` points to the old one and `is_current` marks the valid one.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `indicator_id` | whole number | ● | → `indicators` |
| `gn_code` | text, 20 | ● |  |
| `period` | text, 7 | ● | `2026` or `2026-05` |
| `value_numeric` | number |  |  |
| `value_text` | text |  |  |
| `missing_reason` | text, 16 |  | `not_applicable`, `no_data`, `not_collected` |
| `unit` | text, 40 |  |  |
| `source` | text | ● | not empty |
| `method` | text, 24 | ● | `survey`, `field_visit`, `administrative_record`, `census`, `community_meeting`, `import` |
| `status` | text, 24 | ● | `draft`, `unverified`, `community_verified`, `officially_verified`, `expert_verified`, `rejected` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `organization_id` | whole number |  | → `organizations` |
| `collected_by_sub` | text, 64 | ● |  |
| `collected_by_name` | text |  |  |
| `collected_on` | date |  |  |
| `notes` | text |  |  |
| `is_current` | yes/no | ● |  |
| `supersedes_id` | whole number |  | → `observations` |
| `source_table` | text, 64 |  |  |
| `source_key` | text, 64 |  |  |
| `source_id` | whole number |  | → `data_sources` |
| `respondent_role` | text, 20 |  | `household`, `resident`, `farmer`, `community_leader`, `cdc_member`, `gn_officer`, `field_officer`, `institution`, `other` |
| `lower_bound` | number |  |  |
| `upper_bound` | number |  |  |

### `item_facts`

Details about one Administration item in one GN division (the item page), versioned in the same way.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `ceycode` | text, 6 | ● |  |
| `gn_code` | text, 20 | ● |  |
| `field_key` | text, 40 | ● | a fixed pattern |
| `value_text` | text |  | not empty |
| `value_numeric` | number |  | value_numeric ≥ 0 |
| `latitude` | number |  | latitude ≥ 5.8 and latitude ≤ 10.0 |
| `longitude` | number |  | longitude ≥ 79.4 and longitude ≤ 82.0 |
| `unit` | text, 40 |  |  |
| `missing_reason` | text, 16 |  | `not_applicable`, `no_data`, `not_collected` |
| `source_id` | whole number |  | → `data_sources` |
| `source_note` | text |  |  |
| `method` | text, 24 | ● | `survey`, `field_visit`, `administrative_record`, `census`, `community_meeting`, `import` |
| `status` | text, 24 | ● | `unverified`, `community_verified`, `officially_verified`, `expert_verified`, `rejected` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `organization_id` | whole number |  | → `organizations` |
| `collected_by_sub` | text, 64 | ● |  |
| `collected_by_name` | text |  |  |
| `collected_on` | date |  |  |
| `notes` | text |  |  |
| `is_current` | yes/no | ● |  |
| `supersedes_id` | whole number |  | → `item_facts` |

### `indicator_results`

Results for every area and period, calculated from the answers by `ndi:aggregate`.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `indicator_id` | whole number | ● | → `indicators` |
| `period` | text, 7 | ● |  |
| `basis` | text, 8 | ● | `all`, `verified` |
| `geo_level` | text, 10 | ● |  |
| `geo_code` | text, 20 | ● |  |
| `value_numeric` | number |  |  |
| `distribution` | JSON |  |  |
| `sample_size` | whole number | ● |  |
| `expected_units` | whole number | ● |  |
| `coverage_pct` | number | ● |  |
| `verified_share` | number |  |  |
| `method` | text, 16 | ● |  |
| `calculated_at` | date and time | ● |  |
| `rule_version` | whole number | ● |  |
| `na_units` | whole number | ● | na_units ≥ 0 |
| `numerator` | number |  |  |
| `denominator` | number |  |  |

### `coverage_areas`

Other GN divisions that an answer, resource, risk or organisation also covers.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `observation_id` | whole number |  | → `observations` |
| `asset_id` | whole number |  | → `resource_assets` |
| `community_organization_id` | whole number |  | → `community_organizations` |
| `gn_code` | text, 20 | ● |  |
| `note` | text |  |  |
| `created_by_sub` | text, 64 | ● |  |

### `import_batches`

Each spreadsheet that was imported, with its checksum and result.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `file_name` | text | ● |  |
| `sha256` | character(64) | ● |  |
| `source_id` | whole number | ● | → `data_sources` |
| `rows_total` | whole number | ● | rows_total ≥ 0 |
| `rows_saved` | whole number | ● | rows_saved ≥ 0 |
| `rows_unchanged` | whole number | ● | rows_unchanged ≥ 0 |
| `created_by_sub` | text, 64 | ● |  |
| `created_by_name` | text |  |  |

## Village registers

### `resource_assets`

Resources of a village: place, quantity, condition, owner.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `ceycode` | text, 6 |  |  |
| `section` | text, 24 | ● | `natural`, `physical`, `human`, `financial`, `social`, `institutional`, `cultural`, `food_security`, `risk` |
| `asset_type` | text, 40 | ● |  |
| `name` | text | ● | not empty |
| `description` | text |  |  |
| `quantity` | number |  | quantity ≥ 0 |
| `unit` | text, 40 |  |  |
| `condition` | text, 12 | ● | `good`, `fair`, `poor`, `unusable`, `unknown` |
| `ownership` | text, 16 | ● | `public`, `community`, `private`, `religious`, `state_enterprise`, `cooperative`, `unknown` |
| `capacity` | text |  |  |
| `operating_status` | text, 20 | ● | `operational`, `partly_operational`, `not_operational`, `under_construction`, `unused`, `unknown` |
| `latitude` | number |  | latitude ≥ 5.8 and latitude ≤ 10.0 |
| `longitude` | number |  | longitude ≥ 79.4 and longitude ≤ 82.0 |
| `location_name` | text |  |  |
| `location_verified` | yes/no | ● |  |
| `status` | text, 24 | ● | `unverified`, `community_verified`, `officially_verified`, `expert_verified`, `rejected` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `source_id` | whole number |  | → `data_sources` |
| `source_note` | text |  |  |
| `organization_id` | whole number |  | → `organizations` |
| `collected_by_sub` | text, 64 | ● |  |
| `collected_by_name` | text |  |  |
| `collected_on` | date |  |  |
| `verified_by_sub` | text, 64 |  |  |
| `verified_by_name` | text |  |  |
| `verified_at` | date and time |  |  |
| `active` | yes/no | ● |  |
| `geom` | geometry(Point,4326) |  |  |
| `area_geom` | geometry(MultiPolygon,4326) |  | the drawn outline |
| `area_ha` | number |  | hectares, calculated from `area_geom` by the database |

### `resource_asset_attributes`

Further measured features of a resource.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `asset_id` | whole number | ● | → `resource_assets` |
| `code` | text, 40 | ● | a fixed pattern |
| `value` | text | ● |  |
| `unit` | text, 40 |  |  |

### `community_organizations`

Community organisations.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `org_type` | text, 24 | ● | `funeral_aid`, `farmer`, `water_user`, `women`, `youth`, `elders`, `producer`, `cooperative`, `savings_credit`, `village_development`, `disaster_response`, `volunteer`, `religious`, `disability`, `dispute_resolution`, `other` |
| `name` | text | ● | not empty |
| `description` | text |  |  |
| `registration_no` | text, 60 |  |  |
| `registered_with` | text |  |  |
| `established_on` | date |  | established_on ≤ CURRENT_DATE |
| `members_total` | whole number |  | members_total ≥ 0 |
| `members_female` | whole number |  | members_female ≥ 0 |
| `members_youth` | whole number |  | members_youth ≥ 0 |
| `activity_status` | text, 16 | ● | `active`, `partly_active`, `inactive`, `unknown` |
| `last_meeting_on` | date |  |  |
| `services` | text |  |  |
| `cdc_id` | whole number |  | → `cdcs` |
| `linkage` | text |  |  |
| `ceycode` | text, 6 |  |  |
| `status` | text, 24 | ● | `unverified`, `community_verified`, `officially_verified`, `expert_verified`, `rejected` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `source_id` | whole number |  | → `data_sources` |
| `source_note` | text |  |  |
| `organization_id` | whole number |  | → `organizations` |
| `collected_by_sub` | text, 64 | ● |  |
| `collected_by_name` | text |  |  |
| `collected_on` | date |  |  |
| `verified_by_sub` | text, 64 |  |  |
| `verified_by_name` | text |  |  |
| `verified_at` | date and time |  |  |
| `active` | yes/no | ● |  |

### `community_organization_roles`

Who holds which position in them, and when. Names are personal data.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `community_organization_id` | whole number | ● | → `community_organizations` |
| `role` | text | ● | not empty |
| `holder_name` | text | ● | not empty |
| `started_on` | date |  |  |
| `ended_on` | date |  |  |

### `risk_profiles`

Hazards of a GN division in a period: severity, likelihood, households, protection.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `period` | text, 7 | ● | `2026` or `2026-05` |
| `hazard_type` | text, 32 | ● | `drought`, `flood`, `landslide`, `cyclone`, `coastal_erosion`, `human_elephant_conflict`, `other_wildlife_conflict`, `price_fluctuation`, `input_shortage`, `disease_outbreak`, `fire`, `other` |
| `hazard_detail` | text |  |  |
| `micro_location` | text |  |  |
| `latitude` | number |  | latitude ≥ 5.8 and latitude ≤ 10.0 |
| `longitude` | number |  | longitude ≥ 79.4 and longitude ≤ 82.0 |
| `exposed_sectors` | text[] | ● |  |
| `severity` | text, 10 | ● | `low`, `medium`, `high`, `critical` |
| `likelihood` | text, 16 | ● | `rare`, `possible`, `likely`, `almost_certain` |
| `households_exposed` | whole number |  | households_exposed ≥ 0 |
| `mitigation_infrastructure` | text |  |  |
| `response_capacity` | text |  |  |
| `action_status` | text, 12 | ● | `none`, `planned`, `in_progress`, `in_place` |
| `ceycode` | text, 6 |  |  |
| `status` | text, 24 | ● | `unverified`, `community_verified`, `officially_verified`, `expert_verified`, `rejected` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `source_id` | whole number |  | → `data_sources` |
| `organization_id` | whole number |  | → `organizations` |
| `collected_by_sub` | text, 64 | ● |  |
| `collected_by_name` | text |  |  |
| `verified_by_sub` | text, 64 |  |  |
| `verified_by_name` | text |  |  |
| `verified_at` | date and time |  |  |
| `active` | yes/no | ● |  |
| `geom` | geometry(Point,4326) |  |  |
| `location_verified` | yes/no | ● |  |
| `area_geom` | geometry(MultiPolygon,4326) |  | the drawn outline |
| `area_ha` | number |  | hectares, calculated from `area_geom` by the database |

### `community_feedback`

What people say about a record, and the answer they got.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `target_type` | text, 12 | ● | `observation`, `item_fact`, `asset`, `risk`, `organization`, `profile`, `plan`, `project` |
| `target_id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `kind` | text, 12 | ● | `comment`, `confirm`, `dispute`, `correction` |
| `body` | text | ● | not empty |
| `proposed_value` | text |  |  |
| `participant_role` | text, 16 | ● | `resident`, `cdc_member`, `gn_officer`, `officer`, `other` |
| `author_sub` | text, 64 | ● |  |
| `author_name` | text |  |  |
| `status` | text, 10 | ● | `open`, `accepted`, `rejected`, `resolved` |
| `resolution_note` | text |  |  |
| `resolved_by_sub` | text, 64 |  |  |
| `resolved_by_name` | text |  |  |
| `resolved_at` | date and time |  |  |

## Evidence, checking and quality

### `evidence`

Uploaded files: checksum, type, access class, key id. The file itself is stored encrypted.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `original_name` | text | ● |  |
| `storage_path` | text | ● |  |
| `sha256` | character(64) | ● |  |
| `mime` | text, 120 | ● |  |
| `size_bytes` | whole number | ● | size_bytes > 0 |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `uploaded_by_sub` | text, 64 | ● |  |
| `encryption` | text, 20 |  |  |
| `key_id` | character(16) |  |  |
| `gn_code` | text, 20 |  |  |
| `title` | text |  |  |
| `evidence_type` | text, 12 | ● | `photo`, `document`, `survey_form`, `certificate`, `minutes`, `map`, `dataset`, `other` |
| `source_id` | whole number |  | → `data_sources` |
| `document_date` | date |  |  |
| `uploaded_by_name` | text |  |  |
| `verified_by_sub` | text, 64 |  |  |
| `verified_by_name` | text |  |  |
| `verified_at` | date and time |  |  |

### `evidence_links`

Which records a file supports. One file can support several.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `evidence_id` | whole number | ● | → `evidence` |
| `observation_id` | whole number |  | → `observations` |
| `item_fact_id` | whole number |  | → `item_facts` |
| `asset_id` | whole number |  | → `resource_assets` |
| `risk_id` | whole number |  | → `risk_profiles` |
| `community_organization_id` | whole number |  | → `community_organizations` |
| `project_id` | whole number |  | → `projects` |
| `project_report_id` | whole number |  | → `project_reports` |
| `social_audit_id` | whole number |  | → `social_audits` |
| `governance_document_id` | whole number |  | → `governance_documents` |
| `relation_type` | text, 12 | ● | `supports`, `contradicts`, `context` |
| `linked_by_sub` | text, 64 | ● |  |
| `linked_by_name` | text |  |  |
| `work_task_id` | whole number |  | → `work_tasks` |

### `verification_log`

Each decision about a record: who, for which organisation, from which state to which, with what note.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `observation_id` | whole number |  | → `observations` |
| `from_status` | text, 24 |  |  |
| `to_status` | text, 24 | ● |  |
| `actor_sub` | text, 64 | ● |  |
| `actor_name` | text |  |  |
| `organization_id` | whole number |  | → `organizations` |
| `comment` | text |  |  |
| `item_fact_id` | whole number |  | → `item_facts` |
| `asset_id` | whole number |  | → `resource_assets` |
| `risk_id` | whole number |  | → `risk_profiles` |
| `community_organization_id` | whole number |  | → `community_organizations` |

### `data_sources`

Registered sources, with owner, licence and how often they are updated.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 40 | ● | a fixed pattern |
| `name` | text | ● |  |
| `source_type` | text, 24 | ● | `census`, `survey`, `administrative`, `document`, `partner_system`, `community`, `field_collection`, `other` |
| `owner` | text |  |  |
| `uri` | text |  |  |
| `licence` | text |  |  |
| `source_version` | text, 40 |  |  |
| `active` | yes/no | ● |  |
| `needs_agreement` | yes/no | ● | data from this source needs a data-sharing agreement in force |

### `data_agreements`

Agreements under which an organisation shares data. One in force needs its signed document; one about personal data needs a legal basis.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `reference` | text, 60 | ● | unique |
| `title` | text | ● | not empty |
| `source_id` | whole number |  | → `data_sources` |
| `organization_id` | whole number |  | → `organizations` |
| `document_id` | whole number |  | → `governance_documents` |
| `provider` | text | ● | not empty |
| `recipient` | text | ● | not empty |
| `purpose` | text | ● | not empty |
| `data_covered` | text | ● | not empty |
| `personal_data` | yes/no | ● |  |
| `legal_basis` | text |  |  |
| `max_access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `frequency` | text, 10 | ● | `once`, `monthly`, `quarterly`, `annual`, `continuous` |
| `starts_on` | date | ● |  |
| `ends_on` | date |  | ends_on ≥ starts_on |
| `status` | text, 9 | ● | `draft`, `active`, `suspended`, `ended` |
| `created_by_sub` | text, 64 | ● |  |
| `created_by_name` | text |  |  |

### `quality_flags`

Figures the rules found unusual, and what a person decided.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `observation_id` | whole number | ● | → `observations` |
| `flag_type` | text, 20 | ● | `outlier`, `sudden_change`, `stale`, `inconsistent`, `duplicate_pattern` |
| `confidence` | number | ● | confidence ≥ 0 and confidence ≤ 1 |
| `detail` | JSON | ● |  |
| `status` | text, 10 | ● | `open`, `confirmed`, `dismissed` |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |

### `insights`

Trends and concentrations of risk found in the data, and what a person decided.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `kind` | text, 8 | ● | `trend`, `risk` |
| `indicator_id` | whole number |  | → `indicators` |
| `hazard_type` | text, 32 |  |  |
| `geo_level` | text, 10 | ● | `national`, `province`, `district`, `ds`, `gn` |
| `geo_code` | text, 20 | ● |  |
| `period` | text, 7 | ● |  |
| `assessment` | text, 12 | ● | `improving`, `worsening`, `stable`, `elevated`, `high` |
| `confidence` | number | ● | confidence ≥ 0 and confidence ≤ 1 |
| `method` | text, 40 | ● |  |
| `evidence` | JSON | ● |  |
| `status` | text, 10 | ● | `open`, `confirmed`, `dismissed` |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |

## Plans, projects and councils

### `development_plans`

Village Development Plans and their state.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `cdc_id` | whole number |  | → `cdcs` |
| `period_start` | whole number | ● | period_start ≥ 2000 and period_start ≤ 2100 |
| `period_end` | whole number | ● |  |
| `title` | text | ● |  |
| `vision` | text |  |  |
| `baseline_summary` | text |  |  |
| `context_history` | text |  |  |
| `participation_process` | text |  |  |
| `resource_mobilisation` | text |  |  |
| `implementation_arrangements` | text |  |  |
| `mel_framework` | text |  |  |
| `status` | text, 20 | ● | `draft`, `community_validated`, `submitted`, `approved`, `active`, `closed` |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `organization_id` | whole number |  | → `organizations` |
| `created_by_sub` | text, 64 | ● |  |
| `approved_by_sub` | text, 64 |  |  |
| `approved_by_name` | text |  |  |
| `approved_at` | date and time |  |  |
| `risk_sustainability` | text |  |  |
| `version` | whole number | ● | version > 0 |
| `first_approved_at` | date and time |  | stays when the plan is updated |

### `plan_capital_assessments`

Assessment of each Capital in a plan.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `plan_id` | whole number | ● | → `development_plans` |
| `capital_id` | whole number | ● | → `capitals` |
| `score` | whole number |  | score ≥ 1 and score ≤ 5 |
| `strengths` | text |  |  |
| `gaps` | text |  |  |
| `needs` | text |  |  |
| `evidence` | text |  |  |
| `assessed_on` | date |  |  |

### `plan_issues`

Problems, risks and opportunities in a plan.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `plan_id` | whole number | ● | → `development_plans` |
| `kind` | text, 12 | ● | `problem`, `opportunity`, `risk` |
| `title` | text | ● |  |
| `description` | text |  |  |
| `capital_id` | whole number |  | → `capitals` |
| `ceycode` | text, 6 |  |  |
| `priority` | whole number | ● | priority ≥ 1 and priority ≤ 99 |
| `evidence` | text |  |  |
| `source_kind` | text, 16 |  | `observation`, `asset`, `risk`, `organization`, `feedback`, `capital_gap` |
| `source_id` | whole number |  |  |
| `poverty_dimension` | text, 16 |  | `living_standard`, `education`, `health` |
| `affected_households` | whole number |  | affected_households ≥ 0 |
| `root_causes` | text |  |  |
| `affected_groups` | text |  |  |

### `plan_objectives`

Objectives of a plan with outcome, target, year and responsible body.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `plan_id` | whole number | ● | → `development_plans` |
| `pillar_id` | whole number | ● | → `pillars` |
| `issue_id` | whole number |  | → `plan_issues` |
| `baseline` | text |  |  |
| `strategic_objective` | text | ● |  |
| `expected_outcome` | text |  |  |
| `indicator_id` | whole number |  | → `indicators` |
| `target_value` | number |  |  |
| `target_year` | whole number |  | target_year ≥ 2000 and target_year ≤ 2100 |
| `responsible_organization_id` | whole number |  | → `organizations` |
| `responsible_text` | text |  |  |
| `approach` | text, 11 |  | `empowerment`, `protection` |
| `baseline_value` | number |  | the measured starting point |
| `baseline_year` | whole number |  | baseline_year ≥ 1990 and baseline_year ≤ 2100 |

### `plan_objective_capitals`

Which Capitals an objective builds on.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `objective_id` | whole number | ● | → `plan_objectives` |
| `capital_id` | whole number | ● | → `capitals` |

### `plan_objective_targets`

The target of an objective for each year before its final target.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `objective_id` | whole number | ● | → `plan_objectives` |
| `year` | whole number | ● | year ≥ 2000 and year ≤ 2100 |
| `target_value` | number | ● |  |

### `plan_versions`

A plan as it was approved, kept when it is reopened after an annual review. The public reads the latest one until the update is approved.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `plan_id` | whole number | ● | → `development_plans` |
| `version` | whole number | ● | version > 0 |
| `content` | structured data | ● | the plan with everything below it |
| `approved_by_name` | text |  |  |
| `approved_at` | date and time | ● |  |
| `reason` | text | ● | at least 5 characters |
| `replaced_by_sub` | text, 64 | ● |  |
| `replaced_by_name` | text |  |  |
| `replaced_at` | date and time | ● |  |

### `work_items`

The official work breakdown of councils and village plans: 1 programme, 5 processes, 18 activities, 17 actions and 3 suggested tasks, from the client's workbook
`CDC_VDP_Process_Activity_Action_Database`. Loaded by `ndi:work-breakdown`. A `work_id` is internal; it is not a CEYCODE.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `work_id` | text, 10 | ● | such as `ACN-010` |
| `work_type` | text, 10 | ● | `programme`, `process`, `activity`, `action`, `task` |
| `parent_id` | text, 10 |  | → `work_items`; empty only for the programme |
| `name_en` | text | ● |  |
| `name_si` | text | ● |  |
| `name_ta` | text |  | a working translation |
| `functional_area` | text |  | in Sinhala, as in the workbook |
| `source_document` | text |  | empty = suggested in the workbook, not taken from a document |
| `source_pages` | text, 20 |  |  |
| `note` | text |  |  |
| `sort_order` | whole number | ● |  |

### `work_tasks`

One step given to a person or organisation, with a due date. Names people: never public.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `work_id` | text, 10 | ● | → `work_items` |
| `gn_code` | text, 20 | ● |  |
| `plan_id` | whole number |  | → `development_plans` |
| `project_id` | whole number |  | → `projects` |
| `title` | text | ● | not empty |
| `responsible_organization_id` | whole number |  | → `organizations` |
| `responsible_sub` | text, 64 |  | the account, when the person has one |
| `responsible_name` | text |  |  |
| `start_date` | date |  |  |
| `due_date` | date |  | due_date ≥ start_date |
| `status` | text, 11 | ● | `not_started`, `in_progress`, `on_hold`, `completed`, `cancelled` |
| `completed_on` | date |  | set exactly when the status is `completed` |
| `budget_lkr` | number |  | budget_lkr ≥ 0 |
| `beneficiaries` | text |  |  |
| `output` | text |  |  |
| `note` | text |  |  |
| `evidence_url` | text |  | a web address |
| `created_by_sub` | text, 64 | ● |  |
| `created_by_name` | text |  |  |

### `plan_reports`

Monthly, quarterly and annual progress reports of a plan, with the figures as they stood that day.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `plan_id` | whole number | ● | → `development_plans` |
| `kind` | text, 9 | ● | `monthly`, `quarterly`, `annual` |
| `period_from` | date | ● |  |
| `period_to` | date | ● |  |
| `figures` | structured data | ● |  |
| `achievements` | text | ● | not empty |
| `issues` | text |  |  |
| `next_steps` | text |  |  |
| `submitted_by_sub` | text, 64 | ● |  |
| `submitted_by_name` | text |  |  |
| `missed_targets` | text |  | an annual report must have it |
| `lessons` | text |  | an annual report must have it |

### `projects`

Projects and programmes.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 40 | ● |  |
| `title` | text | ● |  |
| `description` | text |  |  |
| `status` | text, 10 | ● | `proposed`, `approved`, `active`, `paused`, `completed`, `cancelled` |
| `start_date` | date |  |  |
| `end_date` | date |  |  |
| `budget` | number |  | budget ≥ 0 |
| `currency` | character(3) | ● |  |
| `lead_organization_id` | whole number |  | → `organizations` |
| `created_by_sub` | text, 64 | ● |  |
| `plan_id` | whole number |  | → `development_plans` |
| `objective_id` | whole number |  | → `plan_objectives` |
| `beneficiaries` | whole number |  | beneficiaries ≥ 0 |
| `beneficiary_note` | text |  |  |
| `access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `outputs` | text |  |  |
| `outcomes` | text |  |  |
| `capital_formation` | text |  |  |
| `partners` | text |  |  |
| `reporting_frequency` | text, 9 |  | `monthly`, `quarterly`, `annual` |
| `plan_priority` | whole number |  | plan_priority ≥ 1 and plan_priority ≤ 99 |

### `project_activities`

Planned activities, dates, outputs and progress.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number | ● | → `projects` |
| `title` | text | ● |  |
| `responsible` | text |  |  |
| `start_date` | date |  |  |
| `end_date` | date |  |  |
| `status` | text, 12 | ● | `planned`, `in_progress`, `completed`, `delayed`, `cancelled` |
| `progress_pct` | whole number | ● | progress_pct ≥ 0 and progress_pct ≤ 100 |
| `completed_on` | date |  |  |
| `sort_order` | whole number | ● |  |

### `project_budget_years`

Budget per year.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `project_id` | whole number | ● | → `projects` |
| `year` | whole number | ● | year ≥ 2000 and year ≤ 2100 |
| `amount` | number | ● | amount ≥ 0 |

### `project_expenditures`

Money spent, with receipt number.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number | ● | → `projects` |
| `activity_id` | whole number |  | → `project_activities` |
| `spent_on` | date | ● |  |
| `amount` | number | ● | amount > 0 |
| `description` | text | ● |  |
| `reference` | text, 80 |  |  |
| `recorded_by_sub` | text, 64 | ● |  |
| `recorded_by_name` | text |  |  |

### `project_factors`

Administration items a project works on.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `project_id` | whole number | ● | → `projects` |
| `ceycode` | text, 6 | ● |  |

### `project_funding`

Money promised and received, by source.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number | ● | → `projects` |
| `source_type` | text, 20 | ● | `central_government`, `provincial_council`, `local_authority`, `community`, `donor`, `private`, `ngo`, `other` |
| `funder` | text | ● |  |
| `contribution_type` | text, 10 | ● | `cash`, `in_kind`, `labour` |
| `amount` | number | ● | amount ≥ 0 |
| `status` | text, 10 | ● | `pledged`, `committed`, `received` |
| `received_on` | date |  |  |

### `project_indicators`

Results a project is measured by.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number | ● | → `projects` |
| `indicator_id` | whole number | ● | → `indicators` |
| `period` | text, 7 | ● | `2026` or `2026-05` |
| `baseline` | number |  |  |
| `target_value` | number |  |  |
| `achieved_value` | number |  |  |

### `project_links`

Capitals, Pillars and SDG targets a project serves.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number | ● | → `projects` |
| `target_type` | text, 12 | ● | `capital`, `pillar`, `sdg_target` |
| `capital_id` | whole number |  | → `capitals` |
| `pillar_id` | whole number |  | → `pillars` |
| `sdg_target_id` | whole number |  | → `sdg_targets` |
| `relation_type` | text, 10 | ● | `direct`, `indirect`, `enabling` |

### `project_locations`

GN divisions a project covers, and the share of it in each.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `project_id` | whole number | ● | → `projects` |
| `gn_code` | text, 20 | ● |  |
| `coverage_share` | number | ● | coverage_share > 0 and coverage_share ≤ 1 |

### `project_reports`

Progress reports and their review.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number | ● | → `projects` |
| `period_from` | date | ● |  |
| `period_to` | date | ● |  |
| `physical_progress_pct` | whole number | ● | physical_progress_pct ≥ 0 and physical_progress_pct ≤ 100 |
| `spent_to_date` | number | ● | spent_to_date ≥ 0 |
| `achievements` | text | ● | not empty |
| `issues` | text |  |  |
| `next_steps` | text |  |  |
| `status` | text, 10 | ● | `submitted`, `accepted`, `returned` |
| `submitted_by_sub` | text, 64 | ● |  |
| `submitted_by_name` | text |  |  |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |

### `social_audits`

Social audits by the community and their follow-up.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `project_id` | whole number |  | → `projects` |
| `cdc_id` | whole number |  | → `cdcs` |
| `audit_date` | date | ● |  |
| `participants` | whole number |  | participants ≥ 0 |
| `findings` | text | ● |  |
| `recommendations` | text |  |  |
| `rating` | text, 20 | ● | `satisfactory`, `needs_improvement`, `unsatisfactory` |
| `follow_up_status` | text, 8 | ● | `open`, `closed` |
| `evidence_note` | text |  |  |
| `recorded_by_sub` | text, 64 | ● |  |
| `recorded_by_name` | text |  |  |
| `stage` | text, 6 |  | `during`, `after` |
| `satisfaction_pct` | whole number |  | satisfaction_pct ≥ 0 and satisfaction_pct ≤ 100 |

### `cdcs`

Community Development Councils.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `gn_code` | text, 20 | ● |  |
| `name` | text | ● |  |
| `established_on` | date |  |  |
| `status` | text, 10 | ● | `proposed`, `active`, `inactive` |

### `cdc_roles`

Positions and advisers of a council.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 24 | ● | a fixed pattern |
| `name_en` | text | ● | not empty |
| `name_si` | text |  |  |
| `name_ta` | text |  |  |
| `responsibility` | text | ● | not empty |
| `term_months` | whole number |  | term_months ≥ 1 and term_months ≤ 120 |
| `max_holders` | whole number |  | max_holders > 0 |
| `source_document_id` | whole number |  | → `governance_documents` |
| `source_provision` | text |  |  |
| `status` | text, 10 | ● | `proposed`, `verified` |
| `active` | yes/no | ● |  |
| `member_group` | text, 10 |  | `executive`, `community`, `strategic` |

### `cdc_members`

Who holds which position, and when. Names are personal data.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `cdc_id` | whole number | ● | → `cdcs` |
| `member_name` | text | ● |  |
| `role` | text | ● |  |
| `role_status` | text, 10 | ● | `proposed`, `verified` |
| `appointed_on` | date |  |  |
| `ended_on` | date |  |  |
| `role_id` | whole number |  | → `cdc_roles` |
| `person_ref` | text, 40 |  | a fixed pattern |
| `gender` | text, 6 |  | `female`, `male`, `other` |
| `birth_year` | whole number |  | birth_year ≥ 1900 and birth_year ≤ 2100 |
| `resident` | yes/no |  |  |
| `village` | text |  |  |
| `represents` | list | ● |  |
| `letter_on` | date |  |  |
| `letter_ref` | text |  |  |
| `end_reason` | text, 24 |  | `collective_responsibility`, `convicted`, `death`, `resigned`, `moved_away`, `absent`, `term_ended`, `transferred` |
| `end_note` | text |  |  |

### `cdc_meetings`

Meetings, attendance and minutes.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `cdc_id` | whole number | ● | → `cdcs` |
| `meeting_date` | date | ● |  |
| `agenda` | text |  |  |
| `decisions` | text |  |  |
| `responsible` | text |  |  |
| `status` | text, 9 | ● | `planned`, `held`, `cancelled` |
| `kind` | text, 8 | ● | `regular`, `special` |
| `start_time` | time |  |  |
| `venue` | text |  |  |
| `venue_type` | text, 16 |  | `community_hall`, `school`, `society_hall`, `multipurpose`, `government`, `temporary`, `other` |
| `others_present` | whole number |  | others_present ≥ 0 |
| `members_total` | whole number |  | members_total ≥ 0 |
| `members_present` | whole number |  | members_present ≥ 0 |
| `quorate` | yes/no |  |  |

### `cdc_decisions`

Decisions of a meeting and whether they were carried out.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `meeting_id` | whole number | ● | → `cdc_meetings` |
| `decision` | text | ● |  |
| `responsible` | text |  |  |
| `due_date` | date |  |  |
| `status` | text, 12 | ● | `open`, `in_progress`, `done`, `dropped` |
| `completed_on` | date |  |  |

### `cdc_subcommittees`

Subcommittees.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `cdc_id` | whole number | ● | → `cdcs` |
| `name` | text | ● |  |
| `scope` | text |  |  |
| `reporting` | text |  |  |
| `status` | text, 10 | ● | `proposed`, `verified` |

### `cdc_subcommittee_members`

Their members.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `subcommittee_id` | whole number | ● | → `cdc_subcommittees` |
| `member_id` | whole number | ● | → `cdc_members` |

### `cdc_proposals`

Proposals to or from a council.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `cdc_id` | whole number | ● | → `cdcs` |
| `title` | text | ● |  |
| `description` | text |  |  |
| `submitted_on` | date | ● |  |
| `status` | text, 10 | ● | `submitted`, `approved`, `rejected`, `converted` |
| `project_id` | whole number |  | → `projects` |
| `decision_note` | text |  |  |

### `cdc_attendance`

Who came to a meeting, who excused themselves and who was absent.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `meeting_id` | whole number | ● | → `cdc_meetings` |
| `member_id` | whole number | ● | → `cdc_members` |
| `attendance` | text, 8 | ● | `present`, `excused`, `absent` |

### `cdc_nominations`

People put forward for a council, with the recommendation and the decision. Personal data.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `cdc_id` | whole number | ● | → `cdcs` |
| `gn_code` | text, 20 | ● |  |
| `member_group` | text, 10 | ● | `community`, `strategic` |
| `person_name` | text | ● | not empty |
| `gender` | text, 6 |  | `female`, `male`, `other` |
| `birth_year` | whole number |  | birth_year ≥ 1900 and birth_year ≤ 2100 |
| `resident` | yes/no | ● |  |
| `village` | text |  |  |
| `represents` | list | ● |  |
| `reason` | text | ● | not empty |
| `status` | text, 16 | ● | `received`, `recommended`, `not_recommended`, `appointed`, `declined` |
| `submitted_by_sub` | text, 64 | ● |  |
| `submitted_by_name` | text |  |  |
| `committee_by_sub` | text, 64 |  |  |
| `committee_by_name` | text |  |  |
| `committee_at` | date and time |  |  |
| `committee_note` | text |  |  |
| `decided_by_sub` | text, 64 |  |  |
| `decided_by_name` | text |  |  |
| `decided_at` | date and time |  |  |
| `decision_note` | text |  |  |
| `member_id` | whole number |  | → `cdc_members` |

### `cdc_complaints`

Complaints about a council. One sent without a name keeps nothing that points to the sender.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `reference` | text, 12 | ● |  |
| `cdc_id` | whole number | ● | → `cdcs` |
| `gn_code` | text, 20 | ● |  |
| `body` | text | ● | not empty |
| `submitted_by_sub` | text, 64 |  |  |
| `submitted_by_name` | text |  |  |
| `status` | text, 9 | ● | `open`, `in_review`, `resolved`, `dismissed` |
| `action_taken` | text |  |  |
| `reply` | text |  |  |
| `handled_by_sub` | text, 64 |  |  |
| `handled_by_name` | text |  |  |
| `handled_at` | date and time |  |  |

## Organisations and cooperation

### `organizations`

Government organisations and councils that work in NDI. The type decides how their verification counts.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 40 | ● |  |
| `name` | text | ● |  |
| `org_type` | text, 24 | ● | `national_agency`, `provincial_council`, `district_secretariat`, `divisional_secretariat`, `gn_office`, `government_institution`, `cdc`, `expert_panel`, `ngo`, `other` |
| `active` | yes/no | ● |  |

### `org_members`

Which account has which role in which organisation, with dates.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `organization_id` | whole number | ● | → `organizations` |
| `keycloak_sub` | text, 64 | ● |  |
| `display_name` | text |  |  |
| `role` | text, 16 | ● | → `roles` |
| `valid_from` | date | ● |  |
| `valid_to` | date |  |  |
| `created_by_sub` | text, 64 |  |  |

### `org_scopes`

Areas, subjects and highest access class of an organisation.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `organization_id` | whole number | ● | → `organizations` |
| `geo_level` | text, 10 | ● | `national`, `province`, `district`, `ds`, `gn` |
| `geo_code` | text, 20 | ● |  |
| `subject_prefix` | text, 6 |  |  |
| `max_access_level` | text, 12 | ● | `public`, `internal`, `restricted`, `confidential` |
| `valid_from` | date | ● |  |
| `valid_to` | date |  |  |
| `indicator_group` | text, 24 |  | `identification`, `natural`, `physical`, `human`, `financial`, `social`, `institutional`, `cultural`, `food_security`, `risk` |

### `roles`

Roles.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `code` | text, 16 | ● | a fixed pattern |
| `name` | text | ● |  |
| `description` | text | ● |  |
| `sort_order` | whole number | ● |  |

### `permissions`

The seven things a role can allow.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `code` | text, 16 | ● |  |
| `description` | text | ● |  |
| `sort_order` | whole number | ● |  |

### `role_permissions`

Which role allows what.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `role_code` | text, 16 | ● | → `roles` |
| `permission_code` | text, 16 | ● | → `permissions` |

### `data_requests`

Requests from one organisation to another, with due date and answer.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `kind` | text, 12 | ● | `data`, `referral`, `correction` |
| `from_organization_id` | whole number | ● | → `organizations` |
| `to_organization_id` | whole number |  | → `organizations` |
| `geo_level` | text, 10 | ● | `national`, `province`, `district`, `ds`, `gn` |
| `geo_code` | text, 20 | ● |  |
| `subject_ceycode` | text, 6 |  |  |
| `indicator_id` | whole number |  | → `indicators` |
| `title` | text | ● | not empty |
| `description` | text | ● |  |
| `due_date` | date |  |  |
| `status` | text, 12 | ● | `open`, `accepted`, `in_progress`, `fulfilled`, `declined`, `withdrawn` |
| `response` | text |  |  |
| `requested_by_sub` | text, 64 | ● |  |
| `requested_by_name` | text |  |  |
| `responded_by_sub` | text, 64 |  |  |
| `responded_by_name` | text |  |  |
| `responded_at` | date and time |  |  |

### `coordination_bodies`

Coordination committees and who leads them.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `name` | text | ● |  |
| `body_type` | text, 16 | ● | `committee`, `coordination_unit`, `task_force`, `council`, `secretariat`, `other` |
| `geo_level` | text, 10 | ● | `national`, `province`, `district`, `ds`, `gn` |
| `geo_code` | text, 20 | ● |  |
| `organization_id` | whole number |  | → `organizations` |
| `mandate` | text |  |  |
| `reports_to_id` | whole number |  | → `coordination_bodies` |
| `source_reference` | text |  |  |
| `status` | text, 10 | ● | `proposed`, `verified`, `inactive` |

### `governance_documents`

Circulars, guidelines and other official documents.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `code` | text, 60 | ● | not empty |
| `title` | text | ● | not empty |
| `doc_type` | text, 12 | ● | `circular`, `guideline`, `act`, `gazette`, `policy`, `agreement`, `other` |
| `issued_by` | text |  |  |
| `issued_on` | date |  |  |
| `effective_from` | date |  |  |
| `effective_to` | date |  |  |
| `amends_id` | whole number |  | → `governance_documents` |
| `summary` | text |  |  |
| `uri` | text |  | a fixed pattern |
| `status` | text, 12 | ● | `proposed`, `verified`, `superseded` |
| `created_by_sub` | text, 64 |  |  |
| `created_by_name` | text |  |  |
| `verified_by_sub` | text, 64 |  |  |
| `verified_by_name` | text |  |  |
| `verified_at` | date and time |  |  |

### `governance_provisions`

Single provisions of them, referred to by councils and positions.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `document_id` | whole number | ● | → `governance_documents` |
| `provision_no` | text, 40 | ● | not empty |
| `body` | text | ● | not empty |
| `geo_level` | text, 10 |  | `national`, `province`, `district`, `ds`, `gn` |
| `responsible` | text |  |  |
| `status` | text, 10 | ● | `proposed`, `verified` |
| `amended_by_id` | whole number |  | → `governance_provisions` |
| `created_by_sub` | text, 64 | ● |  |
| `verified_by_sub` | text, 64 |  |  |
| `verified_by_name` | text |  |  |
| `verified_at` | date and time |  |  |

## Knowledge collected from the web

### `kb_batches`

Each workbook that was imported.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `file_name` | text | ● |  |
| `sha256` | character(64) | ● |  |
| `imported_by` | text | ● |  |
| `counts` | JSON | ● |  |
| `imported_at` | date and time | ● |  |

### `kb_topics`

Topics that were searched.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `topic_id` | text, 20 | ● |  |
| `batch_id` | whole number | ● | → `kb_batches` |
| `ceycode` | text, 6 |  |  |
| `admin_id` | whole number |  |  |
| `admin_code` | text |  |  |
| `name_en` | text |  |  |
| `name_si` | text |  |  |
| `topic_type` | text |  |  |
| `component` | text |  |  |
| `geo_level` | text |  |  |
| `scrape_status` | text |  |  |
| `notes` | text |  |  |

### `kb_runs`

Searches per topic.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `run_id` | text, 20 | ● |  |
| `batch_id` | whole number | ● | → `kb_batches` |
| `topic_id` | text, 20 |  |  |
| `ran_at` | text |  |  |
| `model` | text |  |  |
| `prompt_version` | text |  |  |
| `search_query` | text |  |  |
| `domains` | text |  |  |
| `records` | whole number |  |  |
| `gaps` | text |  |  |
| `status` | text |  |  |

### `kb_sources`

Web pages they came from.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `source_id` | text, 20 | ● |  |
| `batch_id` | whole number | ● | → `kb_batches` |
| `source_type` | text |  |  |
| `title` | text |  |  |
| `publisher` | text |  |  |
| `published` | text |  |  |
| `accessed_on` | date |  |  |
| `official` | yes/no | ● |  |
| `url` | text |  | a fixed pattern |
| `language` | text |  |  |
| `jurisdiction` | text |  |  |
| `licence` | text |  |  |
| `reliability` | text |  |  |
| `scrape_method` | text |  |  |
| `run_id` | text, 20 |  |  |
| `notes` | text |  |  |

### `kb_records`

Collected facts, each waiting for a decision. Nothing here counts as data until a person accepts it.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `batch_id` | whole number | ● | → `kb_batches` |
| `record_key` | text, 48 | ● |  |
| `topic_id` | text, 20 | ● | → `kb_topics` |
| `ceycode` | text, 6 |  |  |
| `category` | text, 24 | ● | `subject`, `technical`, `economic`, `location`, `person`, `organisation`, `goods`, `services`, `knowledge`, `process`, `time`, `management`, `legal`, `legal_provision`, `cross_cutting`, `capital_map`, `pillar_map`, `sdg_map`, `admin_link` |
| `title` | text |  |  |
| `body` | text |  |  |
| `attrs` | JSON | ● |  |
| `source_id` | text, 20 |  | → `kb_sources` |
| `evidence_id` | text, 20 |  | → `kb_evidence` |
| `ai_confidence` | number |  | ai_confidence ≥ 0 and ai_confidence ≤ 1 |
| `scraper_status` | text, 24 |  |  |
| `review_status` | text, 10 | ● | `pending`, `accepted`, `rejected` |
| `reviewed_by_sub` | text, 64 |  |  |
| `reviewed_by_name` | text |  |  |
| `reviewed_at` | date and time |  |  |
| `review_note` | text |  |  |
| `mapping_id` | whole number |  | → `factor_mappings` |

### `kb_evidence`

The passage behind each fact.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `evidence_id` | text, 20 | ● |  |
| `batch_id` | whole number | ● | → `kb_batches` |
| `source_id` | text, 20 |  | → `kb_sources` |
| `evidence_type` | text |  |  |
| `title` | text |  |  |
| `locator` | text |  |  |
| `quote` | text |  |  |
| `summary` | text |  |  |
| `supports` | text |  |  |
| `captured_on` | date |  |  |
| `access_class` | text |  |  |

## System

### `pilot_areas`

Areas where the programme is tried first. An area can be in only one open pilot; an ended one stays in the list.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `geo_level` | text, 10 | ● | `province`, `district`, `ds`, `gn` |
| `geo_code` | text, 20 | ● |  |
| `started_on` | date | ● |  |
| `ended_on` | date |  | ended_on ≥ started_on |
| `decision` | text | ● | at least 5 characters |
| `created_by_sub` | text, 64 | ● |  |
| `created_by_name` | text |  |  |

### `measure_targets`

Baseline and target of each success measure, for the whole country and for the pilot areas. A target needs a date and the decision behind it.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `measure` | text, 32 | ● |  |
| `scope` | text, 8 | ● | `national`, `pilot` |
| `baseline_value` | number | ● |  |
| `baseline_on` | date | ● |  |
| `target_value` | number |  |  |
| `target_on` | date |  | target_on > baseline_on |
| `decision` | text |  |  |
| `updated_by_sub` | text, 64 | ● |  |
| `updated_by_name` | text |  |  |

### `support_requests`

Requests for help. Only the sender, the managers of the sender's organisation and the national data steward can read one.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `reference` | text, 12 | ● | unique, such as `H-` and 8 characters |
| `kind` | text, 10 | ● | `question`, `problem`, `access`, `training`, `suggestion` |
| `subject` | text, 200 | ● | at least 5 characters |
| `body` | text | ● | at least 10 characters |
| `page` | text, 300 |  | where the sender was |
| `organization_id` | whole number |  | → `organizations` |
| `status` | text, 8 | ● | `open`, `answered`, `closed` |
| `submitted_by_sub` | text, 64 | ● |  |
| `submitted_by_name` | text |  |  |
| `first_answer_at` | date and time |  |  |

### `support_replies`

The conversation below a request.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `request_id` | whole number | ● | → `support_requests` |
| `body` | text | ● |  |
| `from_desk` | yes/no | ● | yes = an answer, no = the sender |
| `author_sub` | text, 64 | ● |  |
| `author_name` | text |  |  |

### `settings`

Settings changed in *Administration → Settings*.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `key` | text, 40 | ● | a fixed pattern |
| `value` | JSON | ● |  |
| `updated_by_sub` | text, 64 |  |  |
| `updated_by_name` | text |  |  |

### `audit_log`

Who did what and when, with the values before and after. Cannot be changed through the application.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `table_name` | text, 64 | ● |  |
| `record_id` | text, 64 | ● |  |
| `action` | text, 24 | ● |  |
| `old_values` | JSON |  |  |
| `new_values` | JSON |  |  |
| `actor_sub` | text, 64 |  |  |
| `actor_name` | text |  |  |
| `reason` | text |  |  |
| `ip` | text, 64 |  |  |

### `job_runs`

Each run of a routine job and its result.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `id` | whole number | ● |  |
| `job` | text, 24 | ● | a fixed pattern |
| `started_at` | date and time | ● |  |
| `finished_at` | date and time |  |  |
| `status` | text, 8 | ● | `running`, `ok`, `failed` |
| `detail` | JSON | ● |  |

### `request_metrics`

Number of requests, errors and response times per hour. Holds no addresses or names.

| Column | Kind | | Allowed values or reference |
|---|---|---|---|
| `hour` | date and time | ● |  |
| `requests` | whole number | ● |  |
| `errors` | whole number | ● |  |
| `total_ms` | whole number | ● |  |
| `buckets` | integer[] | ● | cardinalitybuckets = 8 |
