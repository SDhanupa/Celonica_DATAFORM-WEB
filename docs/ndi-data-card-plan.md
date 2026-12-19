# Universal Data Card: requirements, logic and implementation

For the CEYSTEM client and the developers who maintain the card.

Sources: `CEYSTEM_UI_UX_Developer_Guideline_Sinhala.docx` (called *the guideline* below, § = its section) and the client's two messages about the card.

## 1. What the client asked for

1. **A Data Card is a small intelligence dashboard, not a name on a card.** Every dimension of one data component, its geographic profile, its classification and its links to development can be explored in one interface.
2. **Three buttons on the card of a location: Yes, No, Not sure.**
3. **The same card is used for Rapid Fire.**

The guideline adds the rule everything else depends on (§6, §21): geography and field are **two independent dimensions**, and a card shows only what matches **both**. Data of another place or another subject is never shown instead.

## 2. The flow

```mermaid
flowchart TD
    A[Open Data Cards] --> B[Choose a place: Sri Lanka, province, district, DS, GN]
    A --> C[Choose a subject: Level 1 to 8 of one component]
    B --> D{Place AND subject}
    C --> D
    D -- no subject yet --> E[List of items that have something recorded in the place]
    E --> F
    D -- subject chosen --> F[Data Card of the item in that place]
    F --> G[Header: picture, name, codes, both paths, data status]
    F --> H{Location item, and a GN division chosen?}
    H -- yes --> I[Yes / No / Not sure]
    F --> J[Eight tabs, each loaded when opened]
    I --> K[(One answer per person, village and topic)]
    R[Rapid Fire round] --> K
    K --> L[A moderator checks it]
    L --> M[Counted on the card and in the list]
    R -- results --> F
```

The address of the page holds the item, the place and the open tab, so a card can be shared exactly as it is seen.

## 3. The rules

### Which records belong to a card

| Choice | What the card shows |
|---|---|
| A GN division and an item | Records of that item and the items below it, in that division only |
| A wider place and an item | The same for every GN division inside the place |
| An item that is itself a place (a district, for example), seen from a wider place | The records of that place |
| The same item, seen from a place that does not contain it | Nothing. The card says that the item lies elsewhere and offers to go there |
| No records | "Not recorded", naming the place. Never 0, and never data of a neighbour |

Links to components, Capitals, Pillars, SDG targets and laws describe the item itself, so they are the same in every place. A law linked to a group also applies to the items below it; the card says which item it comes from.

Choosing another place keeps the item, and choosing another item keeps the place. Choosing a wider place drops the narrower one. Opening a branch of a tree does not choose it. Each choice can be removed alone; *Reset all* removes both.

### The state of the data (§12)

| State shown | When |
|---|---|
| Not applicable | The item lies outside the chosen place, or this kind of record does not apply to it |
| Not recorded | Nobody has recorded anything. This is different from a confirmed 0 |
| Pending | Records or answers exist, and none has been checked |
| Available | Some have been checked, or residents' checked answers exist |
| Verified | Every record has been verified |
| Needs update | The newest figures are older than their reporting cycle allows, even if they were verified once |

Records this account may not see are never counted, and the card says so above the table. It does not say whether such records exist, because that is itself not public. Single fields and figures that are restricted are marked "Restricted".

### Yes, No, Not sure

* The buttons stand on items of the **Location** component that residents can be asked about. These are exactly the Rapid Fire topics: the last level of the category list.
* An answer belongs to a GN division. When a wider place is chosen, the card first asks for the division.
* A person has **one** answer for each item and village. It can be changed on either screen; a changed answer is checked again.
* An answer counts after a moderator approved it. Answers given too fast in Rapid Fire never count.
* A division "has" the item when more of its checked answers say yes than no.
* Answers on the Data Card earn no points. Only the first answer to a topic in Rapid Fire does, so points cannot be collected twice.

### Pictures (§7)

The main picture is the first of these that exists:

1. an approved picture of the item;
2. the picture of its category, drawn for CEYSTEM (100 categories);
3. a photo found in an open catalogue, with the note "not checked yet";
4. the picture of its group or of the group above that, named as the group's picture. Not from further away, because a wrong picture would mislead the people who answer, and never for plants, because one plant would pass for another.

Otherwise the card shows the one standard placeholder.

* Each picture has a description for people who cannot see it, its owner, its licence and its source. Owner and licence stand beside it, also in Rapid Fire.
* **Photos of plants** are looked up by the scientific name at the start of the item's name. The name must be exactly one taxon in Wikidata; a common name such as "Red rice" is never guessed. The photo is one that iNaturalist users confirmed for that taxon, or else the one Wikidata shows for it.
* **Photos of groups** of places and activities were chosen by hand from Wikimedia Commons: `backend/database/data/ndi_group_pictures.txt`.
* Only public domain, CC0, CC BY and CC BY-SA photos are taken, and they are stored in CEYSTEM, so a visitor's browser never contacts another site.
* A picture sent by a person is seen by others only after the national data steward approves it. The steward checks all pictures under *Administration → Pictures to check*, many at a time, and can withdraw an approved one.
* The first approved picture becomes the main one; the steward can choose another.
* The browser shrinks a picture before sending it, which also removes the position where it was taken. The server refuses a JPG that still carries one.

### Laws (§9)

* A law is linked to a group of items and then counts for everything below it.
* 54 main laws and 108 links to groups come from `backend/database/data/ndi_laws.txt`. Number, year, title, purpose and date of force were read from the published text of each law.
* The links wait for the national data steward. Until then only the steward and people who may propose links see them. Several can be approved at once under *Administration → Links to review*.

### Parents that the master leaves out

* The master gives no parent for 132 Location items below Level 1. Five of them are the plant groups; they open at the top of the tree.
* For 125 of them CEYSTEM keeps the parent beside the master, in `ndi.factor_parents`: where exactly one item has the code above, or from the hand-made list `backend/database/data/ndi_parent_choices.txt`, which gives the reason for each choice.
* The master itself is not changed. The card says that the parent was found from the code. As soon as the master names a parent, that one counts.

## 4. How it is built

| Part | Where |
|---|---|
| Context, counts, state, pictures, laws, list | `backend/app/Services/Ndi/DataCards.php` |
| Addresses of the card | `backend/app/Http/Controllers/Ndi/NdiCardController.php` |
| Saving an answer, for both screens | `backend/app/Services/RapidFire/VillageAnswers.php` |
| Table `ndi.media_register`; links from items to official documents | Migration `2026_12_26_000001_ndi_data_cards.php` |
| Workspace with both navigators | `frontend/src/ndi/pages/ExplorerPage.tsx`, `GeographyTree.tsx`, `ClassificationTree.tsx` |
| The card and its tabs | `frontend/src/ndi/components/DataCard.tsx`, `CardHead.tsx`, `CardFacts.tsx`, `CardLegal.tsx`, `CardEvidence.tsx`, `CardPictures.tsx` |
| Card face and buttons shared with Rapid Fire | `frontend/src/components/dataCard/CardFace.tsx`, `AnswerButtons.tsx` |

Both filters and all access rights are applied on the server (§15): `GET /api/ndi/data-cards/{ceycode}?geography_id=&field_id=`. The addresses are listed in [the API guide](ndi-api.md#data-cards).

The Administration master (`public.administrations`) is only read. No table was added for the answers; they stay in the existing Rapid Fire table `village_topic_answers`.

The guideline's table names (§15) are suggestions. Most of them exist under other names:

| Guideline | CEYSTEM |
|---|---|
| `administration_items`, `classification_tree` | `public.administrations` |
| `geographic_units`, `geographic_relationships` | `ndi.geo_units`, `ndi.gn_units` |
| `component_records` | `ndi.item_facts`, `resource_assets`, `community_organizations`, `risk_profiles` |
| `factor_observations` | `ndi.observations` |
| `component_relationships` and the Capital, Pillar, SDG and legal mappings | `ndi.factor_mappings`, many to many, each with its reason and review |
| `legal_master` | `ndi.governance_documents` |
| `evidence_register` | `ndi.evidence`, `ndi.evidence_links` |
| `media_register` | `ndi.media_register` (new) |

## 5. Phases

| Phase (§20) | Contents | State |
|---|---|---|
| 1 Foundation | Both navigators, panels on a computer, drawers on tablet and phone | Built |
| 2 Card core | Header, picture, paths, overview, eight tabs | Built |
| 3 Filters and API | Place AND subject on the server, search, chips, reset | Built |
| 4 Intelligence | Components, Capitals, Pillars, SDGs, Legal, Projects, Evidence | Built. How full they are depends on reviewed links and records |
| 5 Responsive and QA | Three languages, three screen sizes, acceptance list | Tested on a copy of the database, see below |
| 6 Release | Backup, database update, new build | **Waiting for approval** |
| 7 Pilot | A few Location, Goods, Person and Organisation items, as §20 recommends | With the client |

## 6. Acceptance list (§19)

Tested on 2026-12-17 on a copy of the live database, with 27 automatic checks for the card and in the browser.

| Requirement | Result |
|---|---|
| Two separate navigators | Yes |
| Place filters, subject filters, both together filter with AND | Yes, on the server |
| A GN division shows only its own data | Yes |
| The parent places are a path, not extra records | Yes |
| Only levels that exist are shown | Yes |
| Picture or placeholder on every card | Yes |
| Changing the tab keeps place and subject | Yes, all eight tabs |
| Components shown as they apply | Yes |
| Capitals and Pillars many to many, with the reason | Yes |
| SDG, Legal, Projects and Evidence links | Yes |
| Not recorded, 0 and not applicable are told apart | Yes |
| Computer, tablet and phone | Yes: 1440, 1200, 1024, 390 and 360 px |
| Search, reset, open and close, tabs, pages | Yes |
| Loading, empty, error and restricted states | Loading, empty and error seen in the browser; access rights checked automatically |
| Sinhala, Tamil and English do not break the layout | Yes. A native reader still has to approve the wording |
| Tabs loaded when opened, long lists in pages | Yes |

The guideline's example, marine ornamental fish farming (`LFO00I`, Level 5), opens with its complete path. The master gives no parent for the group above it, `LMA02I`, so the card takes that path from the classification code, and the tree lists the group among the items without a parent. The master was not changed.

## 7. Decisions taken

The client left these open, so the project decided them. Each can be changed later without new code, except the first two.

| Question | Decision | Where to change it |
|---|---|---|
| Which cards get the three buttons? | Only Location items that Rapid Fire asks about, as the client wrote | Code |
| Order of the buttons | Yes, No, Not sure, as in the client's message. Swiping right still means Yes | Code |
| Who supplies the pictures? | Open catalogues, with owner and licence; people can add better ones | *Pictures to check* |
| Which laws belong to which items? | The 54 main laws are proposed for the groups they govern; the steward decides | *Links to review* |
| Names of the Eight Capitals and Six Pillars | Capitals: the guideline (§10). Pillars: Circular PS/DASA/Circular/7/2025, section 7.2.3, because it is the official source. Codes `CAP-01` to `CAP-08` and `PIL-01` to `PIL-06` | *Capitals and Pillars* |
| Location items without a parent in the master | Parents kept beside the master, see section 3 | `ndi_parent_choices.txt`, or the master |

Still needed from people: the steward's review of the photos and law links, and native readers for the Sinhala and Tamil texts.
