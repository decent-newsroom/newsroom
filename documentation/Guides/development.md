# Development guide

For an example of a first contribution, read [Contributing to Decent Newsroom](../Magazine/Foundations/development.md). This guide gives the corresponding repository paths and Docker commands.

Use the [setup guide](../../docs/SETUP.md) to configure and start the Docker environment. [Production deployment](../../docs/production.md), [updating](../../docs/updating.md), and [troubleshooting](../../docs/troubleshooting.md) remain in the operations documentation.

## Find the relevant code

| Location | Contents |
|---|---|
| `src/Controller/` | HTTP flows organized by product area |
| `src/Service/`, `src/Repository/` | Business logic, integrations, and data access |
| `src/Entity/`, `migrations/` | Doctrine entities and schema migrations |
| `src/Message/`, `src/MessageHandler/` | Messenger work and handlers |
| `src/ReadModel/`, `src/Service/Cache/` | Redis projections and caching |
| `src/Service/Graph/` | Publication reference and revision projections |
| `src/Twig/Components/`, `templates/components/` | PHP components and matching Twig templates |
| `assets/` | JavaScript, TypeScript, CSS, and images |
| `tests/JavaScript/` | Browser behaviour tested with Node's test runner and local fixtures |
| `books-service/` | Independently deployed [Books API](../API/books-api.md) |
| `packages/unfold-bundle/` | Locally developed Unfold Composer package |
| `config/bundles.php`, `composer.json`, `composer.lock` | Registered bundles and packaged dependencies |
| `documentation/` | User guides, feature behavior, and protocol references |
| `.agents/skills/` | Agent skills: task-specific implementation guides (`<name>/SKILL.md`) |

Read the [architecture guide](architecture.md) for application/package boundaries. Check Composer to locate extracted bundle code.

## Working conventions

Read [AGENTS.md](../../AGENTS.md), any applicable controller-level `AGENT.md`, and the relevant skill listed in [AGENTS.md](../../AGENTS.md#skills) before making changes.

- Run application commands inside Docker.
- Put JavaScript and CSS in `assets/` and use Stimulus controllers for browser behaviour. Add JS dependencies through the import map.
- Follow the existing Atom, Molecule, and Organism component layout when adding Twig components.
- Use translation keys for user-facing text and update the locale files.
- Keep the existing flat visual style with square corners and no shading.
- Keep one maintained document per feature in its area under `documentation/`. Update the [documentation index](../INDEX.md) and the top development version of [CHANGELOG.md](../../CHANGELOG.md).
- Check the [magazine catalogue](../Magazine/CATALOGUE.md) when behaviour changes. Follow the [magazine skill](../../.agents/skills/maintain-documentation-magazine/SKILL.md) to correct affected articles and examples. A repository change leaves the signed edition untouched.

## Common commands

Run these from the repository directory with the PHP service running:

```bash
# Discover console commands and routes
docker compose exec php bin/console list
docker compose exec php bin/console debug:router

# Compile assets after JS/CSS changes
docker compose exec php bin/console asset-map:compile
docker compose exec php bin/console importmap:require <package-name>

# Generate a migration, review it, then apply it
docker compose exec php bin/console doctrine:migrations:diff
docker compose exec php bin/console doctrine:migrations:migrate

# Inspect application and worker logs
docker compose logs -f php worker worker-relay worker-profiles
```

For recurring implementation tasks, use the existing guides: [entities](../../.agents/skills/add-doctrine-entity/SKILL.md), [async handlers](../../.agents/skills/create-async-message-handler/SKILL.md), [Stimulus](../../.agents/skills/create-stimulus-controller/SKILL.md), [Twig components](../../.agents/skills/create-twig-component/SKILL.md), [translations](../../.agents/skills/add-translations/SKILL.md), and [documentation](../../.agents/skills/add-feature-documentation/SKILL.md).

## Validation

Choose a test that can reproduce the reported behaviour. For example, a missing article can involve the local response, the browser search or both. The [controller test](../../tests/Unit/Controller/ArticlePageReadTest.php) checks the response and eligibility for **Fetch**. The [JavaScript test](../../tests/JavaScript/event-fetch.test.mjs) uses simulated relays to check the search itself.

```bash
docker compose exec php bin/phpunit tests/Unit/Controller/ArticlePageReadTest.php
docker compose exec php bin/phpunit tests/Unit/Service/Reader/ArticlePageLoaderTest.php
docker compose exec php bin/phpunit -c phpunit.xml.dist --list-suites
docker compose exec php bin/phpunit -c phpunit.xml.dist --testsuite "Project Test Suite"
docker compose exec php bin/phpunit -c phpunit.xml.dist --testsuite UnfoldBundle
```

The [distributed PHPUnit configuration](../../phpunit.xml.dist) separates tests under `tests/` from the package suite in `packages/unfold-bundle/tests`. Passing `-c` explicitly avoids a local override. Protocol specifications in `tests/NIPs/` and JavaScript tests run separately.

For the browser fetch test, run this PowerShell command from the repository root with the Node image available. The test uses Node's virtual machine modules and reads the checkout through a read-only mount.

```powershell
docker run --rm --network none --mount "type=bind,source=${PWD},target=/workspace,readonly" --workdir /workspace node:22-alpine node --experimental-vm-modules --test tests/JavaScript/event-fetch.test.mjs
```

See [tests/README.md](../../tests/README.md) for test setup and [Rector guidance](../../.agents/skills/run-rector/SKILL.md) before automated PHP modernization. Start Rector with a dry run.

Documentation-only changes should verify relative links, referenced paths, commands, and claims against the current source. Keep detailed relay, worker, and cron procedures in their feature/operations guides rather than copying them into onboarding.

## Contributing

Give the public input, expected result and observed result in the issue. For a missing article, include the address, whether **Fetch** appeared and what happened when selected. Omit private drafts, credentials and session data. In the pull request, identify the affected layer, describe the change, list checks run and disclose untested cases. Link a [backlog task](../Magazine/README.md#future-work) when relevant.

The Symfony profiler is available in development. See [Xdebug setup](../../docs/xdebug.md) for step debugging and the [operations index](../../docs/INDEX.md) for deployment-specific commands.
