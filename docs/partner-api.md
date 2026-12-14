# FOBTAD Partner API

Request FOBTAD ambulances directly from your hospital's own system (HMS, EMR or dispatch software), and follow each request until the trip is completed.

- **Base URL:** `https://api.fobtad.com/api/v1/partner`
- **Format:** JSON in, JSON out. Send `Accept: application/json` and `Content-Type: application/json`.
- **Billing:** requests are paid from your hospital's FOBTAD wallet (Hospital Portal → Wallet).

## 1. Authentication

An administrator creates an API key in the Hospital Portal under **Integration → API keys**. The key starts with `fbk_live_` and is shown only once, so store it securely on your server. Never put it in a mobile app or a web page.

Send it on every request:

```
Authorization: Bearer fbk_live_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

If a key is lost or exposed, revoke it in the portal and create a new one. Revoking takes effect immediately.

## 2. How billing works

| When | What happens to your wallet |
|---|---|
| You create a request | The fare is **reserved**. It is still in your balance but can't be spent on other requests. |
| The trip is completed | The fare is **charged** and the reserve is released. Waiting time beyond the free allowance at the pickup or destination is added to the fare (see `waiting`). |
| You cancel before a crew is assigned | The reserve is released. **No charge.** |
| You cancel after a crew is assigned | A cancellation fee may be charged (set by FOBTAD); the rest is released. |

- **Emergency** requests go ahead even when your available balance is short, up to the emergency credit limit FOBTAD has agreed with you. Your balance may then go below zero until you top up.
- **Scheduled** and **maternal** requests need the full fare available, otherwise they are refused with `402`.
- Fares come from FOBTAD's hospital rate card and are a flat price per trip: currently ₦165,000 for a BLS (standard) ambulance, including emergency and maternal requests, and ₦220,000 for an ALS (advanced) ambulance. Use `POST /quote` to see the price before you request.

## 3. Endpoints

### `GET /wallet`

```json
{
  "success": true,
  "data": {
    "balance": 500000, "reserved": 165000, "available": 335000,
    "credit_limit": 100000, "currency": "NGN", "status": "active"
  }
}
```

### `POST /quote`

Price a trip without booking it.

| Field | Type | Required | Notes |
|---|---|---|---|
| `type` | string | yes | `emergency`, `scheduled` or `maternal` |
| `ambulance_type` | string | no | `standard`, `advanced` or `wheelchair` |
| `pickup_latitude`, `pickup_longitude` | number | no | Improves the price |
| `destination_latitude`, `destination_longitude` | number | no | For transfers |

```json
{ "success": true, "data": { "fare": 165000, "currency": "NGN", "type": "emergency", "ambulance_type": null } }
```

### `POST /requests`

Request an ambulance.

| Field | Type | Required | Notes |
|---|---|---|---|
| `external_reference` | string | recommended | **Your own ID** for this request (max 100 chars). Sending the same value again returns the original request instead of creating a duplicate, so it is safe to retry after a timeout. |
| `type` | string | yes | `emergency`, `scheduled` or `maternal` |
| `ambulance_type` | string | no | `standard`, `advanced` or `wheelchair` |
| `patient.name` | string | yes | |
| `patient.phone` | string | yes | Nigerian number, e.g. `08031234567` |
| `patient.age` | integer | no | |
| `pickup.address` | string | yes | |
| `pickup.latitude`, `pickup.longitude` | number | strongly recommended | Lets FOBTAD send the nearest crew |
| `destination.address` | string | no | Where the patient is going |
| `destination.latitude`, `destination.longitude` | number | no | |
| `incident_type` | string | no | e.g. `Chest pain`, `Road accident` |
| `weeks_pregnant` | integer | no | Maternal requests |
| `notes` | string | no | Anything the crew should know (max 1000 chars) |
| `scheduled_at` | ISO 8601 | if `scheduled` | Must be in the future |

Example:

```bash
curl -X POST https://api.fobtad.com/api/v1/partner/requests \
  -H "Authorization: Bearer $FOBTAD_KEY" \
  -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{
    "external_reference": "HMS-2026-00123",
    "type": "emergency",
    "patient": { "name": "Tunde Bello", "phone": "08031234567", "age": 54 },
    "pickup": { "address": "12 Allen Avenue, Ikeja", "latitude": 6.6018, "longitude": 3.3515 },
    "incident_type": "Chest pain",
    "notes": "Conscious, history of hypertension"
  }'
```

Returns `201 Created` with the request (see [The request object](#4-the-request-object)). Returns `200` with the existing request if `external_reference` was used before.

### `GET /requests`

Your requests, newest first. Query parameters: `status` (comma-separated, e.g. `pending,en_route`), `per_page` (max 100), `page`.

```json
{ "success": true, "data": { "items": [ { "...": "request objects" } ], "page": 1, "per_page": 20, "total": 42, "last_page": 3 } }
```

### `GET /requests/{reference}`

One request, by FOBTAD `reference` (e.g. `EME-2026-84929`) **or** your `external_reference`. Poll this (every 15–30 seconds while a trip is active) to follow progress.

### `POST /requests/{reference}/cancel`

Optional body: `{ "reason": "Patient stabilised" }`. You can cancel while a request is `awaiting_dispatch`, `pending`, `accepted` or `assigned`. Once the crew is `en_route` or has `arrived`, call FOBTAD to cancel.

## 4. The request object

```json
{
  "reference": "EME-2026-84929",
  "external_reference": "HMS-2026-00123",
  "status": "en_route",
  "type": "emergency",
  "ambulance_type": null,
  "fare": 165000,
  "currency": "NGN",
  "payment_status": "unpaid",
  "waiting": null,
  "pickup": { "address": "12 Allen Avenue, Ikeja", "latitude": 6.6018, "longitude": 3.3515 },
  "destination": null,
  "assigned_hospital": { "name": "Lagoon Hospital", "phone": "0800 000 0002" },
  "crew": {
    "paramedic": "Mary Okafor",
    "phone": "08090000000",
    "ambulance": { "plate_number": "LAG-123-AB", "type": "standard" }
  },
  "scheduled_at": null,
  "accepted_at": "2026-12-08T18:37:10+01:00",
  "completed_at": null,
  "cancelled_at": null,
  "cancellation_reason": null,
  "created_at": "2026-12-08T18:35:02+01:00"
}
```

**`status`**

| Value | Meaning |
|---|---|
| `awaiting_dispatch` | FOBTAD is finding an ambulance |
| `pending` | Sent to a partner ambulance team, waiting for them to accept |
| `accepted` / `assigned` | A crew and ambulance are assigned (`crew` is filled in) |
| `en_route` | The crew is on the way |
| `arrived` | The crew is at the pickup |
| `completed` | Trip finished; the fare has been charged |
| `cancelled` | Cancelled; see `cancellation_reason` |

**`waiting`:** `null`, or once the trip is completed with chargeable waiting, `{ "pickup_minutes": 45, "destination_minutes": 10, "charge": 16500 }`. The charge is already included in `fare`.

**`payment_status`:** `unpaid` (fare reserved), `paid` (charged), `waived` (cancelled with no charge).

## 5. Errors

Errors return `"success": false` and a readable `message`. Validation errors also include `errors` by field.

| Code | Meaning |
|---|---|
| `401` | Missing, wrong or revoked API key |
| `402` | Not enough in your wallet (or credit limit) for this request. Top up in the Hospital Portal. |
| `403` | Your hospital account is not active on FOBTAD |
| `404` | No request with that reference belongs to your hospital |
| `409` | The request can't be cancelled in its current status |
| `422` | Invalid fields (see `errors`) |
| `429` | Too many requests. Limits: 120 calls a minute per key, 30 new requests a minute. |

## 6. Good practice

- Always send an `external_reference` and retry with the same value after a timeout or network error.
- For a life-threatening emergency, if you get any error other than `422`, **phone FOBTAD as well** on 0702 664 9796. Don't wait on the API.
- Keep your key on your server only, and give each system its own key so you can revoke one without affecting the others.
