# Redirects Docs

Start with the package [README](../README.md) for the managed redirect, changed URL, 404 opportunity, import/export, SEO Checks broken-link import and deprecated canonical URL (`BuildCanonicalUrlAction`, removed in the next major release; see the README Upgrading section) integration points.

## Guides

| Doc                           | Use it for                                                              |
| ----------------------------- | ----------------------------------------------------------------------- |
| [Admin Guide](admin-guide.md) | Create, import, and monitor redirects and URL opportunities.            |
| [Overview](overview.md)       | Runtime behaviour, config, actions, middleware, and package boundaries. |

## Upgrade safety

Before running the normalised-scope migration on an existing installation, call
`AuditRedirectRuleScopeKeyMigrationAction::run()`. Its typed report lists the
rule IDs in any duplicate global or partially scoped groups that the legacy
nullable index allowed. Resolve those rules deliberately, then rerun the
migration. The migration never chooses a winner or deletes redirect data; it
stops with the same machine-readable report when conflicts remain.
