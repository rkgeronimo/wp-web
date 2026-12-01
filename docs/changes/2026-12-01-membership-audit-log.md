# Add a membership audit log and lock down role changes

- Date: 2026-12-01
- Branch: main
- Commits: pending
- Area: backend
- Breaking: no

## Summary

Users were found with the member role and no payment. The add/revoke role
handler on the users list ran on `admin_init` with no capability or nonce
check, and `admin_init` also fires on `admin-ajax.php` and `admin-post.php`
for visitors who are not logged in. Anyone could add any role to any user
with a GET request. The handler now requires `promote_users`, the users list
nonce and an allowed role. Every role, capability and membership fee change
is now written to an audit log, shown on Korisnici > Dnevnik članstva.

## API changes

- `GET /wp/wp-admin/*.php` (including `admin-ajax.php` and `admin-post.php`)
  with `rkg_add_role_submit_top|bottom` or `rkg_revoke_role_submit_top|bottom`
  and `rkg_add_role_top|bottom`: returns `403` unless the current user has
  `promote_users`, `_wpnonce` is valid for `bulk-users`, and the role is
  editable and not `member`, `user` or `honorMember`. Previously these
  requests changed roles for any caller.
- New action for other code: `do_action('rkg_membership_log', $userId,
  $event, $detail)`.

## Data model changes

New table `{prefix}rkg_membership_log`:

- `id` bigint unsigned, auto increment, primary key
- `created` datetime, UTC
- `user_id` bigint unsigned, default 0: user the change applies to
- `actor_id` bigint unsigned, default 0: logged-in user who made the change,
  0 when not logged in, WP-CLI or cron
- `event` varchar(32): `role_added`, `role_removed`, `cap_added`,
  `cap_removed`, `subscription_paid`, `subscription_unpaid`,
  `role_change_blocked`
- `detail` varchar(191), default '': role, capability, year, or
  `add:<role>` / `revoke:<role>` for blocked attempts
- `source` varchar(255), default '': request method, path, `action`,
  `action2`, and the names (not values) of GET and POST parameters
- `ip` varchar(45), default '': `REMOTE_ADDR`

Indexes on `user_id`, `actor_id`, `(event, detail)` and `created`.

## Migrations

- `database/migrations/2026_12_01_120000_create_membership_log_table.php`
- Run: `php database/migrate.php migrate`
- Roll back: `php database/migrate.php rollback`

Without the migration the log is skipped silently and the log page shows a
notice.

## Behaviour changes

- Role add/revoke controls on the users list: same behaviour for
  administrators; requests without the capability, the nonce or an allowed
  role get a 403 and a `role_change_blocked` log entry.
- Changes to the `{prefix}capabilities` user meta are logged from any code
  path that uses the WordPress meta API: users list, user edit screen,
  registration, bulk "paid" actions, plugins, WP-CLI. Direct SQL writes are
  not logged.
- Bulk actions "Plaćena / Nije plaćena članarina" log `subscription_paid` or
  `subscription_unpaid` only when a fee row is added or removed.
- New admin page Korisnici > Dnevnik članstva, shown only to super
  administrators (role `god` with `manage_options`): the log, filterable by
  user, actor and event.

## Action required by other agents

none

## Files

- `database/migrations/2026_12_01_120000_create_membership_log_table.php`:
  create the log table.
- `web/app/plugins/rkg-plugin/lib/MembershipLog.php`: log writer, meta
  hooks, admin page.
- `web/app/plugins/rkg-plugin/lib/templates/membershipLog.twig`: admin page
  template.
- `web/app/plugins/rkg-plugin/lib/RKGeronimo.php`: load `MembershipLog`.
- `web/app/themes/rkg-theme/lib/Admin/UsersList.php`: check capability,
  nonce and role before role changes; remove the unchecked duplicate handler
  from `changeRoles()`; log fee rows added and removed.
