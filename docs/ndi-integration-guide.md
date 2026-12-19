# Connecting another system to NDI

For the technical staff of an organisation that wants to send data to NDI, or read from it, and for the CEYSTEM administrator who sets
this up. There are two ways.

| | Spreadsheet | Program |
|---|---|---|
| Good for | Data that arrives now and then | Data that changes often |
| Needs | A person with the role *Data contributor* | A service account, set up once |
| Where | *Records and verification → Import a file* | [The API](ndi-api.md) |

In both cases the same rules apply as for people: the sender may only write about its own areas and subjects, every answer names its
source, and somebody else verifies it.

## Before you start

1. **Agree on the data.** Who owns it, how often it changes, which access class it has, and whether it contains personal data. Names of people,
   telephone numbers and identity card numbers do not belong in answers.
2. **Register the source** under *Administration → Data sources*: name, owner, licence, how often it is updated. Note its number; it is the `source_id`.
3. **Match the questions.** Each of your fields needs an indicator code from *Administration → Indicators*. Check that the unit is the same.
   If a field has no indicator, the national data steward adds one.
4. **Match the places.** NDI uses the P-code of the GN division, for example `LK7218060`. Do not match by name: different divisions share names.
   `GET /geo/search` finds divisions by P-code, CCODE or name.

## Setting up a service account

Done by the CEYSTEM administrator.

1. In the Keycloak console, in the CEYSTEM realm, create a client, for example `water-board-sync`:
   *Client authentication* on, *Service accounts roles* on, and every other flow off.
2. In *Client scopes* of that client, open its dedicated scope and add a mapper of the type *Audience* with the custom audience `ceylonica-api`,
   for the access token.
3. On the server, add the client to the root `.env`. Several are separated by commas:

   ```sh
   KEYCLOAK_INTEGRATION_CLIENTS=water-board-sync
   ```

   Then run `docker compose up -d`. This opens `/api/ndi` to the client and nothing else in CEYSTEM.
4. In *Administration → Organisations*, make sure that the organisation exists and has the right areas, subjects and access class.
5. Give the service account a role. Its id is in Keycloak under *Users*, on the page of `service-account-water-board-sync`. The national
   data steward sends:

   ```http
   POST /api/ndi/admin/organizations/{id}/members
   { "keycloak_sub": "<id of the service account>", "display_name": "Water Board system", "role": "contributor" }
   ```

   Use `contributor` for sending and `viewer` for reading. Never give a program the role `verifier`.
6. Hand the client secret over in person or through a password manager, not by e-mail. Replace it every year and when a member of staff leaves.

To stop access at once, remove the client from `KEYCLOAK_INTEGRATION_CLIENTS` and run `docker compose up -d`.

## Calling the API

Get a token. It is valid for a few minutes; ask for a new one when it runs out.

```sh
curl -s https://<sign-in server>/realms/<realm>/protocol/openid-connect/token \
  -d grant_type=client_credentials -d client_id=water-board-sync --data-urlencode client_secret="$SECRET"
```

Check what the account may do, then send answers:

```sh
curl -s https://<site>/api/ndi/me -H "Authorization: Bearer $TOKEN"

curl -s https://<site>/api/ndi/observations/batch -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "gn_code": "LK7218060", "period": "2026", "source": "Water Board connections register", "source_id": 4,
  "method": "administrative_record", "collected_on": "2026-11-30",
  "answers": [ { "indicator_id": 46, "value": 512 }, { "indicator_id": 51, "missing_reason": "no_data" } ] }'
```

## Rules for a reliable connection

* **Send only what changed.** Each time you send an answer it becomes a new version that has to be verified again. Read the current one first.
* **Look at `errors`.** In a batch, some answers can be saved and others refused. Correct the refused ones; do not send the whole batch again.
* **On 429 or 503, wait and try again,** longer each time. On 403 or 422, stop and tell a person: repeating will not help.
* **Large amounts:** use the spreadsheet import. It calculates the totals once at the end.
* **Try it first** on a test installation, with one GN division, and compare the result on the screen.

## Reading NDI from a statistics or mapping program

Use a service account with the role `viewer` and ask for results by area. For occasional work, *Reports → Export* gives an Excel file.
Do not connect a program directly to the database: that goes around the access rules and the audit log.
