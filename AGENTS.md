# Repository Guidelines

## Paired Repositories & Synchronization

- `tp6版` = `E:\phpstudy_pro\extraproject\rocket-admin` (ThinkPHP 6.1.2; PHP >=7.4.3).
- `tp8版` = `E:\phpstudy_pro\extraproject\tp8-fastadmin` (locked ThinkPHP 8.1.4; PHP >=8.0).

Both versions remain unfinished refactors of one system. Synchronize every change unless the user explicitly declares a feature exclusive to one version. Version names alone never imply exclusivity. Preserve identical functionality through necessary version-specific implementations.

## Project Structure & Module Organization

- `app/{admin,api,index,tenant,install}`: applications; `app/common`: shared code; module `view/`: templates.
- `kernel/`: services; `extend/`: utilities; `addons/`: plugins; `config/`/`route/`: configuration/routes.
- `public/`: web root; `public/assets/{js,css,less,libs}`: assets; `runtime/`: generated files; `tests/`: topic-based regression scripts.
- Schemas & upgrades: full install scripts `rocketadmin.sql` (TP6) and `数据库.sql` (TP8); idempotent upgrades via `app\common\service\PlatformSchema` (`php think schema:upgrade` in TP6; `database/migrations/` + `php think migrate:run` in TP8), plus `php think user:secure-schema`.

## Architecture & Maintenance Invariants

- **Controller & trait map**: `app\common\controller\Backend` (platform) and `TenantBackend` (tenant) both extend `BackendBase`; frontend/API use `Frontend` / `Api`. Platform CRUD traits live in `app\admin\library\traits\Backend` (TP6) vs `app\common\library\traits\Backend` wrapped by `app\admin\library\traits\Backend` (TP8); tenant CRUD lives in `app\tenant\library\traits\Backend`. Cross-cutting services belong in `app\common\service\` (`PlatformSchema`, `AddonService`, `InstallService`, `RuntimeCache`, `TenantConfigService`, `TenantPermissionService`).
- **Version compatibility**: Keep TP6 compatible with PHP 7.4, ThinkPHP ORM v2, and EasyWeChat v5 (avoid PHP 8-only syntax/functions); adapt TP8 for PHP 8.0+, ORM v4, and EasyWeChat v6. Never edit `vendor/`.
- **Security & tenant isolation**: Enforce auth, RBAC checks, CSRF/form/list tokens, and tenant/shop scope on the server across `admin`, `tenant`, `index`, and `api`. Passwords use bcrypt; legacy hashes upgrade only after verified login.
- **Schema & addon boundaries**: Keep database changes synced across repository SQL/upgrade files (full install SQL, `PlatformSchema`, and TP8 `database/migrations/`) and the actually configured database (apply idempotent upgrades/migrations; never import full install SQL into an existing database). If the configured database is unreachable, notify the user clearly. Online command is built into core (`CommandRunner` / `TenantCommandService`); legacy `addons/command` is removed and blocked by addon policy—do not restore it.

## Build, Test, and Development Commands

Run from the relevant repository. Commands below use `php` as shorthand; select the matching executable explicitly on this workstation:

- TP6: `E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe`.
- TP8: `E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe`.
- Run Composer through that same PHP executable with `E:\phpstudy_pro\Extensions\composer2.5.8\composer.phar`; do not rely on the PHP version in `PATH`.

Normal runtime and deployment use files in `public/assets`. Both projects intentionally have no `node_modules`. Do not restore npm dependencies or run `npm ci` / `npm run build` by default. Both roots still retain `package.json`, `package-lock.json`, and `Gruntfile.js` for optional npm asset maintenance; TP8's npm `build` script also runs `tenant:min`.

- `composer install`: install locked dependencies, discover services, and publish vendor resources. Update dependencies only within the requested scope; allow required transitive updates and verify the lock-file diff. Run a full `composer update` only when explicitly requested.
- `php think min --module=all --resource=js --optimize=uglify`: rebuild frontend/backend JS bundles when their included sources change. Use `--module=frontend` or `--module=backend` when only that bundle is affected, and `--resource=css` for CSS changes.
- `php think tenant:min --module=tenant --resource=js --optimize=uglify`: rebuild the tenant JS bundle in either version when affected; use `--resource=css` (or `--resource=all`) when `public/assets/css/tenant.css` changes.
- These compression commands use bundled optimizers and require Node.js, not `node_modules`. Production pages load `.min.js` / `.min.css`; synchronize affected production bundles after editing included source files.
- `php think run --host 127.0.0.1 --port 8000`: start a development server.
- `php -l app/admin/controller/auth/Admin.php`: PHP syntax check.
- `node --check public/assets/js/backend/auth/admin.js`: JavaScript syntax check.

## Coding Style & Naming Conventions

Use four-space indentation, PascalCase classes, camelCase methods, namespace-matching paths, and snake_case database/frontend names. Use RequireJS modules and `__()` translations.

Prefer modern, supported PHP/ThinkPHP features/APIs to simplify maintenance. Verify runtime, compatibility, and locked dependencies first. Keep Chinese UTF-8 comments professional, clean, concise, and understandable. Preserve useful comments; update/remove obsolete ones. No project formatter is configured.

## Testing Guidelines

Test every feature/logic change: main flow, key branches, and invalid input; confirm logical consistency. Verify both versions. Separate syntax/browser/database checks; report passed, failed, and unexecuted checks. No unified test runner or coverage threshold is declared; organize standalone PHP/Node regression scripts under `tests/<topic>/` and document execution commands. On TP8, pass `-d extension=php_pdo_sqlite.dll` to `php8.0.2nts\php.exe` when running SQLite-backed tests.

## Design & Feature References

Study [BuildAdmin](https://gitee.com/wonderful-code/buildadmin) designs/implementations and adapt suitable ideas to supported versions.

Check [original FastAdmin](https://gitee.com/fastadminnet/fastadmin) for missing functionality; its legacy implementation style has limited value.

## Commit & Pull Request Guidelines

Only when explicitly asked to submit to Git, commit each repository separately and push to its configured remote. Write professional, concise, change-specific messages using `type(scope): summary`. PRs describe behavior, issues, UI screenshots, and both versions' synchronization/testing status.

## Security & Configuration

Examples: `.env.sample` (TP6), `.example.env` (TP8). Keep credentials, local `.env` values, and install lock state local—note `.env` is not currently ignored in `.gitignore`, so verify `git status` before committing; adapt dependency changes per version.

## Agent-Specific Instructions

Edit files directly by default. When explicitly asked “不修改文件”, provide exact locations and complete code without editing. Confirm ambiguous targets, requirements, or scope with the user before dependent edits; never guess.
