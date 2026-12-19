# NDI API

For developers who read or write NDI data from another program. The website uses the same API.
Setting up another system step by step is in [the integration guide](ndi-integration-guide.md).
Every table and value is described in [the data dictionary](ndi-data-dictionary.md).

## Basics

* Base address: `https://<site>/api/ndi`. Bodies and answers are JSON in UTF-8.
* Send `Authorization: Bearer <token>`, where the token is an access token from the CEYSTEM sign-in server.
* For public data only, get a guest token from `GET /api/guest-token` and send it the same way.
* `Accept-Language: si` or `ta` gives refusals in Sinhala or Tamil. English is the default. Build on the status number, not on the words.
* Dates are `2026-05-31`. Periods are `2026` or `2026-05`. Times carry their zone.
* Long lists come in pages: `?page=2`. The answer has `data`, `current_page`, `last_page`, `per_page` and `total`.
* The long lists can be sorted: `?sort=name`, or `?sort=-name` for the other direction. Empty values come last. An unknown column is ignored.

| Status | Meaning |
|---|---|
| 200, 201 | Done |
| 401 | No token, or it has expired |
| 403 | The account may not do this here |
| 404 | It does not exist, or the account may not know that it does |
| 409 | It clashes with what is there, for example a second registration |
| 422 | Something in the request is wrong. `errors` names each field |
| 429 | Too many requests. Wait for the seconds given in `Retry-After` |
| 503 | `/health` only: a part of the system is not working |

Limits per account and minute: 240 requests in all, 60 for writing data, 10 for exports and imports.

## Who sees and does what

Every request is checked against the roles of the account: what it may do, in which area, on which subject and up to which access class.
Nothing outside that is returned. `GET /me` shows what the account may do.

## Reading results

`GET /analytics/indicators/{id}?period=2024&level=ds&code=LK7218` gives one indicator for an area, for each area below it, and over time.
`basis=verified` counts only verified records. `GET /indicators` lists the ids; `has_data` says whether an indicator has any figure yet.

`GET /signals?level=ds&code=LK7218&period=2024` says what is worth noticing in an area: `standouts` (rates of the areas inside it that lie far from the typical one; needs 5 areas, each with half of its GN divisions reporting), `changes` (the two newest periods, when the figure moved by 5% or more) and `risks` (recorded hazards). A GN division is compared with the others of its DS division; an area with fewer than 5 parts is compared one level further down (`peer_level`).

A result is never just a number:

```json
{ "state": "value", "value": 2139, "coverage_pct": 100, "verified_share": 0,
  "sample_size": 1, "expected_units": 1, "na_units": 0, "calculated_at": "2026-12-14 20:37:11+00" }
```

| `state` | Meaning |
|---|---|
| `value` | There is a figure. Show `coverage_pct` with it: the share of GN divisions that answered |
| `no_data` | Nobody has answered. This is not zero |
| `not_applicable` | The question does not apply there |
| `restricted` | There may be a figure, but this account may not see it, or too few divisions answered to publish it |

Never add or average results yourself. Ask for the area you need.

## Sending an answer

```http
POST /api/ndi/observations
{ "indicator_id": 46, "gn_code": "LK7218060", "period": "2026", "value": 512,
  "source": "GN office register 2026", "source_id": 2, "method": "administrative_record", "collected_on": "2026-11-30" }
```

* Without a value, send `"missing_reason"`: `not_applicable`, `no_data` or `not_collected`. Do not send 0.
* The record starts as `unverified`. A person from another account verifies it.
* Sending the same question, division and period again makes a new version. The earlier one stays in the history.
* `POST /observations/batch` takes up to 400 `answers` for one division and period. Each is saved on its own: `saved` lists the new ids,
  and `errors` gives the reason for each `indicator_id` that was refused.
* `POST /imports` takes a spreadsheet of up to 2,000 rows (form fields `file`, `source_id`, `method`, and `check_only=1` to try it first).
  It is saved as a whole or not at all. `GET /imports/template?level=gn&code=LK7218060&period=2026&section=human` gives the file to fill in.

## Addresses

Paths are below `/api/ndi`. Where POST creates, PUT with the id changes.

### General

| Path | What |
|---|---|
| `GET /health` | Is the system working? No token needed |
| `GET /me` | The account, its roles and what it may do |
| `GET /config?lang=si` | Settings, periods with data, and the words for stored codes |

### Areas

| Path | What |
|---|---|
| `GET /geo?level=&code=`, `GET /geo/search?q=` | An area with the areas below it, and search by name or code |
| `GET /area/{level}/{code}` | Everything about one area |
| `GET /village/{gn}` | Public data of one village |
| `GET /village/{code}/summary` | For the main site, by P-code or CCODE: names, DS division, district and province, `area_km2`, `outline` (MultiPolygon coordinates, longitude first; null for the few divisions without one), and the number of public and verified records |
| `GET /area-status` | State of data collection per area |
| `GET /map/shapes`, `/map/points`, `/map/locate`, `/map/nearest` | Boundaries, resources as points, the division at a position, resources nearby |
| `GET /map/land?level=&code=&period=` | Hectares of each kind of land (`land`) and under each hazard (`hazards`), measured from the drawn outlines |

### Administration items and links

| Path | What |
|---|---|
| `GET /factors?parent=&q=&offset=`, `GET /factors/{ceycode}` | Items of the Administration master. Long lists continue with `offset` |
| `GET /factors/{ceycode}/components` | The same item in the other components |
| `GET /factors/{ceycode}/quality`, `/knowledge` | Links, sources and data held for it; facts collected from the web |
| `GET /items/{ceycode}/gn/{gn}` | The item in one village, `POST …/facts` to add a detail |
| `GET, POST /mappings` | Links to Capitals, Pillars, SDG targets and components. `POST /mappings/review` with `ids` (up to 100), `status` and `note` decides |
| `GET, POST /classification-proposals` | Items proposed for the master |
| `GET /frameworks`, `GET /frameworks/sdg/{goal}/targets` | Capitals, Pillars and SDGs |

### Data cards

A Data Card is one Administration item in one place. [The plan of the card](ndi-data-card-plan.md) explains the rules.

| Path | What |
|---|---|
| `GET /data-cards?geography_id=&field_id=&section=&page=` | Items that have something recorded in a place. `geography_id` is a P-code, `field_id` a CEYCODE, `section` a component |
| `GET /data-cards/{ceycode}?geography_id=&field_id=` | The card: names, pictures, `context` (both paths), `answers`, `summary` for each kind of record, `quality`. `context.mismatch` is `geography` or `field` when place and subject exclude each other |
| `GET /data-cards/{ceycode}/legal` | Official documents linked to the item or to a group it belongs to, and laws named by the web research |
| `GET /data-cards/{ceycode}/evidence?geography_id=&page=` | Files behind the records of the card |
| `POST /data-cards/{ceycode}/media` | Sends a picture (`image`, `alt_text`, `owner`, `licence`, `source`) for approval |
| `GET /media?status=&origin=&q=` | The steward's list of pictures. `origin` is `person` or `catalogue` |
| `POST /media/review` | The steward approves, rejects or withdraws pictures: `ids` (up to 100), `status`, `note` |
| `POST /media/{id}/primary` | The steward makes an approved picture the main one |
| `POST /api/rapid-fire/items/{ceycode}/answer` | `{"ccode": "…", "answer": "yes"}`: `yes`, `no` or `unsure`. Needs a personal sign-in. The same answer as in Rapid Fire |

These lists have `data`, `total`, `page`, `page_size` and `has_more`.

### Data and evidence

| Path | What |
|---|---|
| `GET /analytics/overview`, `/analytics/indicators/{id}`, `/analytics/frameworks/{type}/{id}` | Results |
| `GET, POST /observations`, `POST /observations/{id}/verify` | Answers and their verification |
| `GET, POST /profiles`, `POST /profiles/{id}/submit`, `/review` | Village Resource Profiles |
| `GET, POST /assets`, `/risks`, `/community-organizations` | Village registers |
| `GET, POST /evidence`, `GET /evidence/{id}` | Files |
| `GET, POST /feedback` | Community validation |
| `GET /quality-flags`, `GET /insights` | Figures and findings for a person to decide |

**Drawn areas.** `POST` and `PUT` on `/assets` and `/risks` take `area`, a GeoJSON `Polygon` or `MultiPolygon` with the longitude first.
Send `null` to remove it. The server measures the size and answers with `area_ha`; a size that is sent is not used. An outline is refused when it
crosses itself, has more than 5,000 points, covers less than 10 m², or lies more than 1 km outside the GN division and the divisions it serves.
In `/map/land`, `ha` counts ground claimed by several records once, `overlap_ha` is what they claim together, and `not_drawn` is the number of records without an outline.
Readers without access to the exact position get the outline rounded to about 100 m.

Sortable: `/assets` (`name`, `quantity`, `area`, `condition`, `operating`, `status`), `/risks` (`hazard`, `severity`, `likelihood` and more),
`/community-organizations` (`name`, `members`, `women`, `activity`, `status`), `/observations` (`indicator`, `gn`, `period`, `value`, `status`, `by`),
`/plans` (`title`, `gn`, `years`, `status`), `/projects` (`title`, `status`, `budget`, `start`, `end`).

### Plans, projects and councils

| Path | What |
|---|---|
| `GET, POST /plans`, `POST /plans/{id}/status` | Village Development Plans, with `/capitals`, `/issues`, `/objectives` and `/reports` below each. `readiness` lists what the plan still needs |
| `GET /plans/{id}/steps` | Where the plan stands in the official work steps: `recorded`, `partly` or `none`, counted from the records, with the tasks given out for each step |
| `GET /plans/{id}/versions/{n}` | An earlier version of a plan. Moving a plan in force back to `draft` needs an annual report and a note; the version is kept and stays public until the update is approved |
| `GET /work-items` | The work breakdown: programme, processes, activities, actions and suggested tasks, with document and page |
| `GET, POST /tasks`, `GET, PUT /tasks/{id}` | Steps given to a person or organisation. Filters: area, `status` (also `open` and `overdue`), `work_id` with everything below it, `plan_id`, `project_id`, `organization_id`, `mine=1`, `q` |
| `POST /tasks/{id}/progress` | How far a task is. `on_hold` and `cancelled` need a note |
| `GET /tasks/people`, `GET /tasks/export` | Who can be given a task in a division; the list as an Excel file |
| `GET, POST /projects`, `GET /projects/portfolio` | Projects, with `/activities`, `/funding`, `/expenditures` and `/reports` below each |
| `GET, POST /cdcs` | Councils, with `/members`, `/meetings`, `/subcommittees`, `/proposals`, `/nominations` and `/complaints` below each. `rules` compares the council with the guideline |
| `PUT /cdc-meetings/{id}` | A planned meeting held, changed or cancelled, with `attendance` |
| `POST /cdc-nominations/{id}/recommend`, `/decide` | The two steps of a nomination |
| `POST /cdc-complaints/{id}/handle` | What was done about a complaint |
| `POST /social-audits` | Social audits |
| `GET, POST /sdg/monitoring`, `POST /sdg/monitoring/{id}/observations` | SDG targets and figures |

### Organisations and reports

| Path | What |
|---|---|
| `GET /portal` | The caller's own work and area |
| `GET, POST /requests`, `POST /requests/{id}/respond` | Requests between organisations |
| `GET, POST /sources`, `/governance-documents`, `/coordination-bodies` | Registers |
| `GET /reports/build/{kind}?format=json` or `xlsx` | Ready reports: `village`, `factor`, `capital`, `pillar`, `sdg`, `organization`, `quality`, `plan` |
| `GET /exports/observations` | Answers as Excel. Every export is recorded |
| `POST /boundary-decisions`, `DELETE /boundary-decisions/{a}/{b}` | Which division keeps shared ground on the NDI map (steward) |
| `/admin/...` | Administration, for the national data steward |

### Programme decisions and help

Everybody who is signed in can read the rules and the pilot areas; members of an organisation can read the agreements. Only the national data steward changes them.

| Path | What |
|---|---|
| `GET /aggregation-rules?status=&method=&q=` | How each indicator is added up, with its approval. `?indicator_id=` gives every version of one rule |
| `POST /admin/aggregation-rules/approve` | `ids` and a `note` naming the decision. 409 when one of them changed in the meantime |
| `GET /pilot-areas`, `POST /admin/pilot-areas`, `POST /admin/pilot-areas/{id}/end` | Pilot areas and how ready their divisions are |
| `POST /admin/measures/baselines` | Today's values become the baseline of measures that have none. `scope` is `national` or `pilot` |
| `PUT /admin/measures/{scope}/{measure}` | Baseline, target, date and the decision behind it |
| `GET /agreements`, `POST /admin/agreements`, `PUT /admin/agreements/{id}` | Data-sharing agreements |
| `GET, POST /support`, `GET /support/{id}` | Requests for help. `?box=desk` lists those the caller may answer |
| `POST /support/{id}/replies`, `POST /support/{id}/close` | Answer or close a request |

At most 10 requests for help per hour and account.

The full list with the exact rules is in `backend/routes/api.php`, section "CEYSTEM National Development Intelligence".
