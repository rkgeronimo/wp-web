# Sync the club mailing list with website members

- Date: 2026-11-30
- Branch: main
- Commits: pending
- Area: backend
- Breaking: no

## Summary

The website can now keep the club's Google Workspace group (mailing list)
matched to users with the `member` or `honorMember` role, so members no
longer have to be added and removed by hand in two places. Members who
unsubscribe are not added back. The feature is off unless
`GOOGLE_GROUP_EMAIL` is set in `.env`.

## API changes

none

New WP-CLI commands (not HTTP):

- `wp rkg mailing-list status [--list]`
- `wp rkg mailing-list sync [--dry-run] [--force]`
- `wp rkg mailing-list resubscribe <user>` (user ID or email)

## Data model changes

- New option `rkg_mailing_list_last_sync` (not autoloaded): summary of the
  last sync with keys `time`, `dry_run`, `status`, `message`, `desired`,
  `current`, `to_add`, `to_remove`, `to_unsubscribe`, `unsubscribed`,
  `added`, `removed`, `new_unsubscribes`, `errors`. Counts only, no email
  addresses.
- New user meta `rkg_mailing_list_synced_email` (string): the address the
  sync last saw in the group for this user.
- New user meta `rkg_mailing_list_unsubscribed` (int timestamp): set when the
  user left the group; the sync does not add them while it is set.

No tables or columns changed.

## Migrations

none

## Behaviour changes

Only when `GOOGLE_GROUP_EMAIL` is set:

- Adding or removing a role listed in `GOOGLE_GROUP_SYNC_ROLES` (default
  `member,honorMember`), replacing roles, changing a member's email or
  deleting a user schedules WP-Cron event `rkg_mailing_list_soon` one minute
  later.
- WP-Cron event `rkg_mailing_list_daily` runs a full sync daily.
- The sync adds users with the synced roles to the group and removes other
  addresses, except group OWNERs and MANAGERs, nested groups and addresses in
  `GOOGLE_GROUP_SYNC_ALLOWLIST`.
- A user with a synced role who disappears from the group after being seen
  in it is marked unsubscribed and not added again. Rejoining the group or
  `wp rkg mailing-list resubscribe` clears the mark.
- `GOOGLE_GROUP_SYNC_DRY_RUN` defaults to `true` (report only).
- A safety brake stops the sync and emails the site admin when no users have
  the synced roles, when more than `max(10, 25%)` of the group would be
  removed, or when more than `max(5, 10%)` of members would be marked
  unsubscribed at once.

Without `GOOGLE_GROUP_EMAIL` nothing changes.

## Action required by other agents

none. Local environments need no new `.env` keys. Run `composer install` to
get the new `google/apiclient` dependency; its `pre-autoload-dump` cleanup
script runs automatically and keeps only the Directory service.

## Files

- `composer.json`, `composer.lock`: add `google/apiclient` and the
  `Google\Task\Composer::cleanup` script limited to the Directory service.
- `web/app/plugins/rkg-plugin/lib/MailingList.php`: component; cron events and
  user/role hooks, WP-CLI registration.
- `web/app/plugins/rkg-plugin/lib/MailingList/Config.php`: reads `.env`
  settings.
- `web/app/plugins/rkg-plugin/lib/MailingList/GoogleGroupClient.php`: Admin
  SDK Directory API wrapper.
- `web/app/plugins/rkg-plugin/lib/MailingList/Sync.php`: reconcile,
  unsubscribe tracking, safety brake, summary, admin alert.
- `web/app/plugins/rkg-plugin/lib/MailingList/Command.php`: WP-CLI commands.
- `web/app/plugins/rkg-plugin/lib/RKGeronimo.php`: register the component.
- `web/app/plugins/rkg-plugin/README.md`: setup and configuration.
