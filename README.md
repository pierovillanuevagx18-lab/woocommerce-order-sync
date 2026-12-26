# Order Sync for WooCommerce

[![CI](https://github.com/pierovillanuevagx18-lab/woocommerce-order-sync/actions/workflows/ci.yml/badge.svg)](https://github.com/pierovillanuevagx18-lab/woocommerce-order-sync/actions/workflows/ci.yml)

A WordPress plugin that sends each paid order to an external API, such as an ERP or a warehouse. It works in the background, so a slow API never slows down the checkout, and it never marks an order as sent until the API confirms it.

**Stack:** PHP 8.1+, WordPress, WooCommerce, Action Scheduler, GitHub Actions.

## How it works

```mermaid
flowchart LR
    P[Order is paid] --> Q[Queue] --> S[Send, signed]
    S -- 2xx --> D[Marked as sent]
    S -- timeout, 429 or 5xx --> R[Wait and try again] --> S
    S -- other errors --> H[Order note for a person]
    R -- 6 attempts --> H
```

| Problem | Solution |
|---|---|
| The API is slow or down during checkout | The checkout only writes to Action Scheduler, the queue that comes with WooCommerce |
| The API fails for a while | Up to 6 attempts: after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours |
| An answer gets lost and the order is sent again | Every attempt carries the same `Idempotency-Key` |
| Payment and status hooks fire for the same order | One pending task per order, and a mark once it is sent |
| Someone forges a request to your API | HMAC-SHA256 signature over the time and the body |
| The order is cancelled while it waits | It is checked again before sending |
| Orders moved out of the posts table (HPOS) | Uses only the WooCommerce order API, and declares support |

## Install it

1. Download this repository as a ZIP and upload it in **Plugins > Add New > Upload Plugin**.
2. Open **WooCommerce > Order Sync** and set the API address and a signing secret.

Each order shows what happened in its notes. If one could not be sent, use **Send to the external API** in the order actions.

## What the API receives

```http
POST /orders
Idempotency-Key: order-5d41402abc4b2a76b9719d911017c592-1042
X-Timestamp: 1767225600
X-Signature: hex HMAC-SHA256 of "{timestamp}.{body}"

{
  "id": 1042,
  "number": "1042",
  "currency": "PEN",
  "total": "129.90",
  "items": [
    {"product_id": 7, "sku": "MUG-01", "name": "Mug", "quantity": 2, "total": "129.90"}
  ]
}
```

**It sends no customer data.** If your system needs it, add only the fields it uses in `payload()`.

The API should answer 2xx when it saves the order, and also when it already had that `Idempotency-Key`.

## Tests

CI installs a real WordPress with a real WooCommerce, on PHP 8.1 and 8.4, and runs the plugin inside it. Only the external API is simulated. To repeat it on a **disposable** site, because it creates products and orders:

```bash
wp eval-file wp-content/plugins/woocommerce-order-sync/tests/integration.php --user=admin
```

## Limits

- **It sends orders once.** Later changes, such as refunds, are not sent.
- **The secret is stored in the WordPress database** without encryption, like other WooCommerce keys.
- **Action Scheduler depends on site traffic or a server cron.** On a quiet shop, set up a real cron.

## AI-assisted development

I built this plugin with Claude as a coding agent. The code, tests and documentation were generated with it, and the automated tests above check the behavior.

## Resumen en español

Plugin que envía cada pedido pagado de WooCommerce a una API externa. Trabaja en segundo plano, reintenta si la API falla, firma cada envío y evita duplicados. Se prueba en un WordPress real en cada cambio.
