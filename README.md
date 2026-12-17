# Decent Newsroom

Live at [Decent Newsroom](https://decentnewsroom.com).

## Intro
Decent Newsroom is a reading, curation, and publishing app for Nostr.
Discover long-form writing, save what matters, organize collections, and publish
your own articles and publications. Follow good ideas further without losing
their context.

## Documentation

- **[Documentation magazine](documentation/Magazine/README.md)** – Explore the foundations of Nostr, prepare an article, assemble a magazine or [contribute a correction](documentation/Magazine/README.md#contributing).
- **[Documentation Index](documentation/INDEX.md)** - Reader/writer guides, architecture, and feature documentation
- **[Setup and Ops Docs Index](docs/INDEX.md)** - Dockerized setup, deployment, and troubleshooting


## Constituent parts

This project has multiple facets that build on each other, making the whole more than the sum of its parts.

### Reader

One chronological home stream combines public discovery with signed-in readers'
existing personalized sources. Author profiles combine writing, media,
highlights, and collections rather than hiding them behind empty tabs.
Reading Nook holds saved collections and subscriptions; Newsroom manages authored
work. Focused article, book, and publication readers remain available.

### Article Editor

A content editor interface for writing essays, articles, and more. Featuring preview mode, saved drafts and personal notes. 

### Media Manager

In the current digital landscape, media content and written word have been driven apart, and it's time to bring them closer together again. 
The media manager is a place to create and share your own media library. 

### Marketplace (future)

A proposed marketplace for requesting custom-made media (photographs, graphics, data visualizations, animations, audio, video...), science review, contacts, etc. or
for publishing art and stock images to make them available and discoverable to be included in the journals.

### Newsroom

A content management system for creating and updating journals and managing subscriptions. 

### Silk Search and Index

An integrated service that provides on-demand indexing and search.

## Setup

> 📚 **For detailed setup instructions, see [docs/SETUP.md](docs/SETUP.md)**

### Quick Start (Local Development)

```bash
# 1. Clone the repository
git clone https://github.com/decent-newsroom/newsroom.git
cd newsroom

# 2. Create environment file
cp .env.dist .env

# 3. Build and start containers
docker compose build
docker compose up -d

# 4. Access the application
# https://localhost:8443 (accept the self-signed certificate warning)
```

### Production Deployment

For production, you'll need to:
1. Configure secure passwords and secrets
2. Set your domain name for automatic TLS
3. Configure the production and Books environment files

```bash
sh scripts/deploy-prod.sh
```

The script builds both Compose projects, checks that Books is reachable from Newsroom and can access Elasticsearch, then starts the full Newsroom stack. See the [production setup guide](docs/SETUP.md) and [Books deployment settings](documentation/API/books-api.md#route-through-newsroom-caddy).

### Useful Commands

```bash
# When you change any Entity definitions, create a new migration for the changes
docker compose exec php bin/console doctrine:migrations:diff 
# Run database migrations
docker compose exec php bin/console doctrine:migrations:migrate

# Compile assets (after changing JS in assets/)
docker compose exec php bin/console asset-map:compile

# Make yourself an admin
docker compose exec php bin/console user:elevate <your-npub> ROLE_ADMIN

# Show available PHPUnit suites
docker compose exec php bin/phpunit --list-suites

# Run only unit tests
docker compose exec php bin/phpunit --testsuite Unit
```

### JavaScript Assets

This project uses **Symfony AssetMapper** and **Stimulus** for JavaScript - no npm or webpack required. 

```bash
# Add a new JS package
docker compose exec php bin/console importmap:require <package-name>

# Compile assets (after changing JS in assets/)
docker compose exec php bin/console asset-map:compile
```

### Environment Variables

The `.env.dist` file contains all configuration options with inline documentation:
- ✅ Variables safe to use with defaults
- ⚠️ Variables to review for production  
- 🔒 Variables that **must** be changed for production (security-sensitive)

### Nostr Relay

The project includes a private read-only Nostr relay (powered by strfry) that acts as a local cache for long-form articles and related events. This improves performance and reduces dependency on public relays.

**Key Features:**
- Read-only cache
- Automatic periodic sync from upstream relays
- Caches long-form articles (NIP-23), reactions, zaps, highlights, and more
- WebSocket endpoint exposed via Caddy

## Documentation Notes

Use `documentation/` for guides and feature documentation, and `docs/` for setup and operations. Start with [the documentation index](documentation/INDEX.md) and keep one canonical page per feature.
