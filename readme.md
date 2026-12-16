# WildFoundry CodeWeaver

Visual entity builder, drag & drop screen builder and code compiler for Laravel 12+ / Livewire 3.

CodeWeaver is a Low-Code Studio embedded in your host application:

- **Data Models** (immutable modules): design tables/fields visually, compile to migrations,
  Eloquent models, Livewire components and Blade views.
- **Screens** (standard modules): build pages with drag & drop, bind elements to entity
  fields, inject raw HTML/CSS, compile to Blade + routes + menu entries.
- **Users & Rights** (standard module): roles, permissions and Laravel Gate integration.

---

## Installation

```bash
composer require wildfoundry/codeweaver
php artisan weave:init
php artisan weave:init --seed   # optional: creates a dev admin user (role: admin)
```

The Studio is available at **`/studio`** and requires authentication.

---

## Module types

| Type        | Behaviour                                                                 |
|-------------|---------------------------------------------------------------------------|
| `standard`  | Fully editable. Recompiling regenerates the artefacts.                    |
| `immutable` | Data definitions. **Locked at first successful compile** — the schema can |
|             | no longer be edited or deleted from the Studio (`ImmutableModuleException`). |

Choose the module type in the entity editor. Use `immutable` for your stable
business tables, `standard` while prototyping.

---

## The Studio

- **Development → Data Models** — entity editor: name (auto-derived table name),
  fields (name, SQL type, label, nullable, unique), timestamps, module type.
  *Save* persists the schema JSON (`storage/codeweaver/schemas/{uuid}.schema.json`,
  versioned); **⚡ Compile** runs the full pipeline.
- **Development → Screens** — drag & drop builder:
  - Palette: headings, text, divider, card, input, textarea, select, checkbox,
    button, raw HTML.
  - Canvas: reorder by dragging (SortableJS), duplicate/remove elements.
  - Config panel per element: label, **bind to a DB field** of the chosen entity,
    input type, options, required, custom **CSS classes**, **raw HTML**.
  - **⚡ Save & Compile** generates the Blade view, routes and menu entry.
- **Settings → Users & Rights** — assign roles to users, toggle permissions per role.

## Users & Rights

Roles and permissions live in `builder_roles` / `builder_permissions` and are
bridged to Laravel's Gate by `AccessManager`:

- Seeded roles: `admin` (all permissions), `developer`, `viewer`.
- Abilities are permission slugs: `studio.entities.manage`, `studio.views.manage`,
  `studio.users.manage`, `studio.roles.manage`, `studio.application.use`.
- In Blade or PHP: `@can('studio.views.manage')` / `$user->can('...')`.
- Route protection: `->middleware('codeweaver.can:studio.views.manage')`.

## Compilation pipeline

```
ValidateStep → ConflictCheckStep → MigrationGeneratorStep → ModelGeneratorStep
→ LivewireGeneratorStep → BladeGeneratorStep → RouteRegistrationStep → MenuRegistrationStep
```

- On failure, every step already executed is rolled back: generated files are
  deleted and the menu entry (if created) is removed.
- On success, the entity is marked `compiled` (immutable modules get locked).
- Add `--migrate` (CLI) to run `php artisan migrate` after a successful compile.

## CLI

```bash
php artisan weave:make Invoice            # compile from Studio-saved schema
php artisan weave:make Invoice --migrate  # compile + migrate
php artisan weave:list                    # list entities
php artisan weave:rollback {uuid} --version=2
```

## Generated output

```
app/BuilderGenerated/
├── Models/{Entity}.php
└── Http/Livewire/{Entities}/{Index,Create,Edit}…php

resources/views/builder-generated/
├── {entities}/…blade.php          # CRUD views
└── screens/{slug}.blade.php       # compiled drag & drop screens

database/migrations/…php
routes/codeweaver.php              # never touches web.php
```

Screens compiled from the builder are served at `/s/{slug}` (`GET` renders,
`POST /s/{slug}/submit` persists bound fields through the entity's generated model).

Extend a generated model in your own namespace without losing changes:

```php
// app/Models/Invoice.php — never touched by CodeWeaver
use App\BuilderGenerated\Models\Invoice as BaseInvoice;

class Invoice extends BaseInvoice
{
    // your accessors, relations…
}
```

## Schema JSON format

```json
{
    "id": "550e8400-e29b-41d4-a716-446655440000",
    "entity": {
        "name": "Invoice",
        "table": "invoices",
        "timestamps": true,
        "module_type": "immutable"
    },
    "fields": [
        { "name": "number", "type": "string", "length": 50, "unique": true, "label": "Invoice Number" },
        { "name": "amount", "type": "decimal", "precision": 10, "scale": 2, "default": "0.00" },
        { "name": "status", "type": "enum", "values": ["draft", "sent", "paid"], "default": "draft" }
    ]
}
```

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

## Production safety

CodeWeaver registers nothing when `APP_ENV=production` (enforced in the
ServiceProvider, `weave:init` and `weave:make` both refuse to run).
