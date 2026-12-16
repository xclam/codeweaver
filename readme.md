# WildFoundry CodeWeaver

Visual entity builder and code compiler for Laravel 12+.

## Installation

```bash
# 1. Add the package to your project (path repository during dev)
composer require wildfoundry/codeweaver

# 2. Initialize CodeWeaver
php artisan weave:init

# Optional: create a dev admin user
php artisan weave:init --seed
```

## Setup (one-time)

Add the studio routes to your application. In `routes/web.php`, the package auto-registers
its routes via the ServiceProvider. Nothing to add manually.

The studio is accessible at: **`/studio`**

Access requires authentication. Use `php artisan weave:init --seed` to create a dev user,
or use any existing user from your application.

---

## Usage

### Via the Studio (GUI)

1. Navigate to `/studio`
2. Go to **Development > Entities**
3. Click **New Entity**, define your fields, save
4. Run the compiler: `php artisan weave:make {EntityName}`
5. Apply the migration: `php artisan migrate`

### Via CLI only

```bash
# Compile from a JSON file
php artisan weave:make storage/codeweaver/schemas/invoice.json

# Or by entity name (after saving via Studio)
php artisan weave:make Invoice

# List all entities
php artisan weave:list

# Rollback a schema to a previous version
php artisan weave:rollback {uuid} --version=2
```

---

## Generated output

All generated code is isolated under `App\BuilderGenerated\`:

```
app/BuilderGenerated/
├── Models/
│   └── Invoice.php
└── Http/Livewire/
    └── Invoices/
        ├── IndexInvoices.php
        ├── CreateInvoice.php
        └── EditInvoice.php

resources/views/builder-generated/
└── invoices/
    ├── index.blade.php
    ├── create.blade.php
    └── edit.blade.php

database/migrations/
└── 2025_xx_xx_create_invoices_table.php

routes/codeweaver.php  ← auto-included, never touches web.php
```

To extend a generated model without losing your changes on recompile:

```php
// app/Models/Invoice.php  (your own file, never touched by CodeWeaver)
namespace App\Models;

use App\BuilderGenerated\Models\Invoice as BaseInvoice;

class Invoice extends BaseInvoice
{
    // Your custom accessors, relations, etc.
}
```

---

## Schema JSON format

```json
{
    "id": "550e8400-e29b-41d4-a716-446655440000",
    "entity": {
        "name": "Invoice",
        "table": "invoices",
        "timestamps": true
    },
    "fields": [
        {
            "name": "number",
            "type": "string",
            "length": 50,
            "nullable": false,
            "unique": true,
            "label": "Invoice Number"
        },
        {
            "name": "amount",
            "type": "decimal",
            "precision": 10,
            "scale": 2,
            "nullable": false,
            "default": "0.00"
        },
        {
            "name": "status",
            "type": "enum",
            "values": ["draft", "sent", "paid", "cancelled"],
            "nullable": false,
            "default": "draft"
        }
    ]
}
```

### Supported field types

| Type | DB Column | Eloquent Cast | UI Component |
|---|---|---|---|
| `string` | VARCHAR(n) | — | input-text |
| `text` | TEXT | — | textarea |
| `integer` | INT | integer | input-number |
| `decimal` | DECIMAL(p,s) | decimal:n | input-number |
| `boolean` | TINYINT(1) | boolean | toggle |
| `date` | DATE | date | date-picker |
| `datetime` | TIMESTAMP | datetime | datetime-picker |
| `enum` | ENUM / VARCHAR | — | select |
| `uuid` | CHAR(36) | — | readonly |
| `json` | JSON | array | — |

---

## Production safety

CodeWeaver **cannot** run in production. The ServiceProvider registers nothing
when `APP_ENV=production`. This is enforced at boot time and cannot be bypassed
via config without modifying source code.
