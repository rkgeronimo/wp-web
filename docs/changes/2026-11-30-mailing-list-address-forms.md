# Match mailing list members whose address Google stores differently

- Date: 2026-11-30
- Branch: main
- Commits: pending
- Area: backend
- Breaking: no

## Summary

Google stores some members under a different form of their address (Gmail
ignores dots and `+tags`; aliases resolve to the primary address). The sync
compared addresses literally, so it would remove such a member as "not on the
website", try to add them again, and on the next run mark them as
unsubscribed. It now recognises these forms. Supersedes nothing; extends
`2026-11-30-google-group-member-sync.md`.

## API changes

none

`wp rkg mailing-list sync` now prints each failed add or remove with the
address and Google's reason (terminal only, never logged or stored).

## Data model changes

New user meta `rkg_mailing_list_group_address` (string): the address as the
Google group stores it for this user, recorded when the sync adds the user or
first matches them in the group. Cleared together with
`rkg_mailing_list_synced_email` when that address is removed from the group.

## Migrations

none. Members added before this change are matched by the Gmail rules on the
next sync, and their stored address is recorded then.

## Behaviour changes

- A website user counts as being in the group when the group has their
  address, the stored form recorded for it, or a Gmail address that only
  differs by dots, a `+tag` or `googlemail.com`.
- `GOOGLE_GROUP_SYNC_ALLOWLIST` entries match Gmail variants the same way.
- When a member's group address is removed (role lost or website address
  changed), both sync records are cleared, so renewing later adds them again
  instead of treating them as unsubscribed.

## Action required by other agents

none

## Files

- `web/app/plugins/rkg-plugin/lib/MailingList/GoogleGroupClient.php`:
  `addMember()` returns the address as Google stored it (also on 409, via
  `members.get`).
- `web/app/plugins/rkg-plugin/lib/MailingList/Sync.php`: `matchKey()`, stored
  address tracking, `forgetAddress()`, failure details for WP-CLI.
- `web/app/plugins/rkg-plugin/lib/MailingList/Command.php`: print failures
  after `sync`.
- `web/app/plugins/rkg-plugin/README.md`: address forms and sync state.
