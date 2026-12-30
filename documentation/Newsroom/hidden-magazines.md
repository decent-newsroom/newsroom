# Hidden Magazines (Admin)

## Overview

Existing hidden magazine coordinates are excluded from public listings. The former admin interface for hiding and unhiding coordinates has been retired; there is currently no replacement interface.

Hidden magazines are **not deleted** — they remain in the database and are filtered from the listings described below.

## How It Works

### What Gets Filtered

When a magazine coordinate is hidden, it is excluded from:

| Surface | Implementation |
|---------|---------------|
| **Newsstand** (`/newsstand`) | `GraphMagazineListService` filters via `HiddenCoordinateRepository` |
| **Bookshelf** (`/bookshelf`) | Same graph service filtering |
| **Magazines manifest** (`/magazines/manifest.json`) | `DefaultController::magazinesManifest()` filters hidden coordinates |
| **My Magazines** (`/my-magazines`) | Graph service filters (owner can still access via direct URL) |

### What Is NOT Filtered

- **Direct magazine URLs** (`/mag/{slug}`) — hidden magazines can still be accessed by direct link

## Database

The `hidden_coordinate` table stores hidden coordinates:

| Column | Type | Description |
|--------|------|-------------|
| `id` | INT (auto) | Primary key |
| `coordinate` | VARCHAR(512) | Nostr coordinate (`30040:pubkey:slug`), unique |
| `reason` | VARCHAR(255) | Optional admin note (not yet exposed in UI) |
| `created_at` | DATETIME | When the coordinate was hidden |

## Files

- `src/Entity/HiddenCoordinate.php` — Doctrine entity
- `src/Repository/HiddenCoordinateRepository.php` — Repository with `hide()`, `unhide()`, `isHidden()`, `findAllCoordinates()` helpers
- `src/Service/Graph/GraphMagazineListService.php` — Filters hidden coordinates from magazine and book listings
- `src/Controller/DefaultController.php` — Filters hidden coordinates from magazines manifest
- `migrations/Version20260324120000.php` — Creates the `hidden_coordinate` table

