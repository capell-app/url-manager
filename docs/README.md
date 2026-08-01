# URL Manager Docs

Start with the package [README](../README.md) for the managed redirect, changed URL, 404 opportunity, import/export, canonical URL, and SEO Suite integration points.

## Guides

| Doc                           | Use it for                                                             |
| ----------------------------- | ---------------------------------------------------------------------- |
| [Admin Guide](admin-guide.md) | Create, import, and monitor redirects and URL opportunities.           |
| [Overview](overview.md)       | Runtime behavior, config, actions, middleware, and package boundaries. |

## Upgrade safety

Before running the normalized-scope migration on an existing installation, call
`AuditRedirectRuleScopeKeyMigrationAction::run()`. Its typed report lists the
rule IDs in any duplicate global or partially scoped groups that the legacy
nullable index allowed. Resolve those rules deliberately, then rerun the
migration. The migration never chooses a winner or deletes redirect data; it
stops with the same machine-readable report when conflicts remain.
