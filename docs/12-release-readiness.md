# Release review for v1.1.0

Phase 5 is complete at `52585c2`. The [operational review](11-performance.md) records the local measurements. Further optimization is deferred.

## Merge decision

Open one PR from `feat/release-pages` to `main` covering the stacked phases. At review time the fetched main tip `5342cc4` was an ancestor of the candidate. There is no need to merge the five branches separately. Refresh main and rerun checks if either branch changes.

Local validation passed 64 tests with 350 assertions. Composer reported no known advisories in locked production dependencies. GitHub Actions results for this candidate are still outstanding.

- [ ] Require the locked quality job and all PHP / Laravel compatibility jobs, including fresh consumers and optional AI tests, to pass on the proposed merge.
- [x] Rehearse an upgrade from the published v1.0.0 on a disposable app with an existing registry, published configuration and tenant files. Verify migration, nested scopes, WAL snapshot and offline recovery against known rows.
- [ ] Review custom service bindings and documented behavior changes before tagging.

## Version and release notes

[Packagist](https://packagist.org/packages/nexus-scholar/laravel-tenant-sqlite) already lists v1.0.0 at `f6f2c5f`. Recommend v1.1.0 if the upgrade rehearsal passes. Runtime constraints are unchanged. Existing contract signatures are preserved. Recovery uses the additional ManagesTenantRecovery contract. Some concrete service constructors changed, so applications constructing services directly should review their bindings. If the upgrade reveals a break in a supported public contract, fix it before release or reassess the major version.

- WAL-aware snapshots and more reliable scope cleanup for requests and queue workers.
- Verified workspace export, import, offline restore and registry statistics. See [recovery instructions](09-workspace-recovery.md). Stop destination workers and close connections first. Check numeric identifiers for ambiguity.
- Optional [Laravel AI example](10-laravel-ai.md) and [benchmark suite](../benchmarks/README.md). The SDK remains a consumer dependency.

## Publication order

1. After approval and passing checks, merge once. Verify main CI and identify the exact tested commit.
2. Create a new v1.1.0 tag and GitHub release at that commit. Preserve v1.0.0. Check the existing Packagist integration and confirm the new version resolves to the same commit.
3. In a fresh application install `composer require nexus-scholar/laravel-tenant-sqlite:1.1.0` from Packagist without a path repository. Verify command discovery, provisioning, migration and backup. If a regression appears, pin the last working version and issue a corrective release. Rehearse data recovery before any schema downgrade.
4. For the website, choose GitHub Actions in Settings → Pages. Manually run **Publish package site** on main. The workflow uploads only `site/`. Check the deployment URL, Arabic layout, workspace switcher, installation commands and external links. The requested custom domain is tenant.mouadh.info. To roll back, revert the site changes and redeploy from main.

[GitHub Pages workflow documentation](https://docs.github.com/en/pages/getting-started-with-github-pages/using-custom-workflows-with-github-pages)

## Upgrade rehearsal result

A clean Laravel 13.50.0 application installed v1.0.0 from Packagist and created alpha and beta with distinct notes. Composer updated only this package to the local release candidate. The original published configuration hash, both registry rows and tenant data matched. A migration rerun, nested connections, a WAL snapshot with a new committed row, export verification and offline restore all passed. The documentation example printed Atlas, Oasis and Atlas in sequence.
