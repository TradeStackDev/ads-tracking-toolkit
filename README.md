# 📣 ads-tracking-toolkit

> **Server-side tracking for Meta Conversions API and Google Ads Enhanced Conversions — WordPress plugin + Python backend.**

[![PHP](https://img.shields.io/badge/PHP-8.1+-777bb4?style=flat&logo=php&logoColor=white)](https://php.net)
[![Python](https://img.shields.io/badge/Python-3.11+-3776ab?style=flat&logo=python&logoColor=white)](https://python.org)
[![WordPress](https://img.shields.io/badge/WordPress-6.4+-21759b?style=flat&logo=wordpress&logoColor=white)](https://wordpress.org)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

---

## Overview

Browser-based ad tracking is broken. iOS privacy changes, ad blockers, and cookie restrictions are killing your attribution data — meaning you're flying blind on ad spend.

`ads-tracking-toolkit` moves your conversion tracking server-side, sending events directly from your server to Meta and Google. No browser. No blockers. No lost conversions.

**What this fixes:**
- Meta Pixel events blocked by iOS 14+ or ad blockers ✅
- Google Ads conversions lost due to cookie restrictions ✅
- Inaccurate ROAS caused by under-reporting ✅
- Duplicate events from pixel + server firing together ✅

---

## Architecture

```
Browser                       WordPress                       Event Server                 Ad Platforms
─────────                     ───────────                     ────────────                 ────────────
Meta Pixel (thin)             WooCommerce hooks     ──────►   FastAPI /events    ──────►    Meta CAPI
Google gtag (thin)            REST API /event       ──────►   (dedupe, hash,     ──────►    Google Ads
GTM dataLayer                 (browser/GTM fallback)           retries, log)                Enhanced Conversions
```

WooCommerce hooks send events server-side from WordPress to the FastAPI event server, which normalizes and hashes customer data, deduplicates by `event_id`, retries failed deliveries with exponential backoff, logs the outcome, and forwards to Meta CAPI and Google Ads Enhanced Conversions. The browser pixel and gtag fire with matching event IDs so Meta deduplicates browser + server events, and a REST endpoint (`POST /wp-json/ads-tracking/v1/event`) accepts browser events from GTM or the built-in fallback.

---

## Components

### 1. WordPress Plugin (`/wp-plugin`)
Handles the WordPress-side of tracking:
- Server-side WooCommerce ViewContent, AddToCart, InitiateCheckout and Purchase events
- Browser Meta Pixel + gtag base code and a thin script sharing deterministic event IDs
- Purchase dataLayer push for GTM / GA4 and a REST Purchase fallback
- Customer data hashing (email, phone, name, address) matching the event server
- REST API endpoint (`ads-tracking/v1/event`) that receives browser events from GTM
- Admin dashboard and Event Log showing delivery status per platform

### 2. Python Event Server (`/event-server`)
FastAPI microservice that handles server-to-server delivery:
- Receives events from the WordPress plugin (`POST /events`, optional `X-ATT-Secret`)
- Deduplicates events using `event_id` (unique DB constraint + in-process TTL cache)
- Normalizes and SHA-256 hashes email, phone, name and address data for Meta & Google
- Forwards to Meta CAPI and Google Ads Enhanced Conversions APIs
- Retry logic with exponential backoff on API failures, plus a manual retry endpoint
- Event log, stats and filtering endpoints for delivery status and error tracking

---

## Quick Start

### WordPress Plugin

No build step is required — the plugin loads its PHP classes and vanilla JS/CSS directly.

```bash
git clone https://github.com/TradeStackDev/ads-tracking-toolkit.git
cp -r ads-tracking-toolkit/wp-plugin wp-content/plugins/ads-tracking-toolkit
# Activate "Ads Tracking Toolkit" in WP Admin → Plugins
```

Configure under **Settings → Ads Tracking**:
- Event server URL + shared secret (`X-ATT-Secret`)
- Meta Pixel ID + Conversions API access token
- Google Ads conversion ID + label
- Which WooCommerce events to send (ViewContent, AddToCart, InitiateCheckout, Purchase)

Delivery status is visible under **Ads Tracking → Event Log** in WP Admin.

### Python Event Server

```bash
git clone https://github.com/TradeStackDev/ads-tracking-toolkit.git
cd ads-tracking-toolkit/event-server

pip install -r requirements.txt

cp .env.example .env
# Edit .env with your API credentials

uvicorn app.main:app --host 0.0.0.0 --port 8080
```

Run the test suite (34 tests, no live API credentials needed):

```bash
pytest -q
```

---

## Meta CAPI Integration

```python
import os
import time

from app.capi import MetaCAPIClient
from app.hashing import hash_email, hash_phone

client = MetaCAPIClient(
    pixel_id=os.getenv("META_PIXEL_ID"),
    access_token=os.getenv("META_CAPI_TOKEN"),
)

# Send a Purchase event
await client.send_event({
    "event_name": "Purchase",
    "event_time": int(time.time()),
    "event_id": "order_12345",          # For deduplication with browser pixel
    "action_source": "website",
    "user_data": {
        "em": hash_email("customer@example.com"),
        "ph": hash_phone("+15551234567"),
        "client_ip_address": request.client.host,
        "client_user_agent": request.headers.get("user-agent"),
        "fbp": fbp_cookie,
        "fbc": fbc_cookie,
    },
    "custom_data": {
        "currency": "USD",
        "value": 149.99,
        "contents": [{"id": "SKU-123", "quantity": 1}],
        "order_id": "12345",
    },
})
```

---

## Google Enhanced Conversions

```python
import os

from app.google import GoogleEnhancedConversions
from app.hashing import hash_email, hash_phone

gec = GoogleEnhancedConversions(
    customer_id=os.getenv("GOOGLE_ADS_CUSTOMER_ID"),
    conversion_action_id=os.getenv("GOOGLE_ADS_CONVERSION_ACTION_ID"),
    developer_token=os.getenv("GOOGLE_ADS_DEVELOPER_TOKEN"),
    client_id=os.getenv("GOOGLE_ADS_CLIENT_ID"),
    client_secret=os.getenv("GOOGLE_ADS_CLIENT_SECRET"),
    refresh_token=os.getenv("GOOGLE_ADS_REFRESH_TOKEN"),
)

await gec.upload_conversion({
    "order_id": "12345",
    "conversion_value": 149.99,
    "currency_code": "USD",
    "user_identifier": {
        "hashed_email": hash_email("customer@example.com"),
        "hashed_phone_number": hash_phone("+15551234567"),
    },
})
```

---

## Event Deduplication

Meta deduplicates browser + server events by `event_id` (and Google Ads by `order_id`). The toolkit uses deterministic IDs so the same conversion is never counted twice:

```php
// Deterministic event_id shared by the browser pixel and the server delivery
$event_id = 'purchase_' . $order->get_order_number(); // e.g. purchase_12345

// Browser pixel (same event_id -> Meta deduplicates against the server event)
fbq('track', 'Purchase', $purchase_data, ['eventID' => $event_id]);

// WooCommerce hook sends the same event_id to the Python event server,
// which also deduplicates repeated event_ids in its database:
// POST {event_server_url}/events
// { "event_name": "Purchase", "event_id": "purchase_12345", "order_id": "12345", ... }
```

The browser thank-you page also posts a fallback Purchase to
`POST /wp-json/ads-tracking/v1/event` with the same `event_id`; if the payment hook
already delivered it, the event server returns the existing record instead of
re-sending. ViewContent uses a per-session ID (`view_content_{product}_{session}`),
AddToCart uses `add_to_cart_{cart_item_key}`, and InitiateCheckout uses
`initiate_checkout_{order_number}`.

---

## Admin Dashboard

The WordPress plugin adds an **Ads Tracking** menu with a dashboard summary and an **Event Log** submenu showing:

| Column | Description |
|--------|-------------|
| Event / Event ID | Purchase, AddToCart, Lead, etc. plus the deduplication ID |
| Order ID | Associated WooCommerce order |
| Status | Overall: Delivered / Partial / Failed / Pending |
| Meta Status | Delivered / Failed / Pending / Skipped |
| Google Status | Delivered / Failed / Pending / Skipped |
| Timestamp (UTC) | When the event was received |
| Retry Count | Number of retry attempts made by the event server |

The log is filterable by status and paginated. Delivery errors are shown inline under the event ID.

---

## GTM Setup

The plugin pushes a GA4-style `purchase` event to `window.dataLayer` on the order-received page (once per order per session), making GTM integration straightforward:

```javascript
// Auto-pushed by plugin on purchase
dataLayer.push({
  event: 'purchase',
  event_id: 'purchase_12345',
  ecommerce: {
    transaction_id: '12345',
    value: 149.99,
    currency: 'USD',
    items: [{ item_id: 'SKU-123', item_name: 'Product Name', price: 149.99 }]
  }
});
```

---

## Requirements

- WordPress 6.4+ with WooCommerce 8.0+
- PHP 8.1+
- Python 3.11+ (for event server)
- Meta Business account with Conversions API access
- Google Ads account with Enhanced Conversions enabled

---

## License

MIT © Adam Johnson
