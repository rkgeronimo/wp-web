rkg plugin

## Mailing list sync (Google Workspace group)

Keeps the club mailing list in a Google Workspace group matched to website
users with the `member` or `honorMember` (honorary member) role. The website
is the source of truth.

**It is off unless `GOOGLE_GROUP_EMAIL` is set.** Development environments
need no setup: no hooks, cron events or network calls happen without it.

### How it works

- When one of these roles is added or removed, or a member changes their
  email, a full sync runs about a minute later in WP-Cron. A bulk action on many
  users still gives one sync.
- A full sync also runs once a day.
- Group OWNERs and MANAGERs, nested groups and allowlisted addresses are
  never removed.
- Safety brake: the sync stops without changing anything if no website users
  have the synced roles, or if it would remove more than
  `max(10, 25% of the group)` members. The site admin email gets a message
  (at most every 12 hours). Errors reading the group are reported the same
  way.
- Unsubscribes are respected. If a member the sync saw in the group later
  leaves it (unsubscribe link or Google Groups page), they are marked as
  unsubscribed on the website and not added again. Rejoining the group
  clears the mark. A sync also stops if more than `max(5, 10% of members)`
  would be marked at once, since that points to a problem with the group
  rather than real unsubscribes.
- Logs and the stored summary (option `rkg_mailing_list_last_sync`) contain
  counts only, never email addresses.

Code: `lib/MailingList.php` and `lib/MailingList/`.

### Google setup (once, by a Workspace admin)

1. Admin console: create the group. In its settings, allow members outside
   the organisation. Under Apps → Google Workspace → Groups for Business,
   allow external members.
2. Google Cloud: create a project, enable the Admin SDK API, create a
   service account and a JSON key for it.
3. Admin console → Security → API controls → Domain-wide delegation: add the
   service account client ID with the scope
   `https://www.googleapis.com/auth/admin.directory.group.member`.
4. Put the key on the server outside the web root, readable only by the PHP
   user. Never commit it.

### Configuration (production `.env` only)

| Key | Purpose |
|---|---|
| `GOOGLE_GROUP_EMAIL` | Group address. Unset = feature off. |
| `GOOGLE_GROUP_SYNC_DRY_RUN` | Only report changes. Default `true`; set `false` to apply. |
| `GOOGLE_SA_KEY_PATH` | Absolute path to the service account JSON key. |
| `GOOGLE_SA_IMPERSONATE` | Admin user the service account acts as (super admin or Groups Admin). |
| `GOOGLE_GROUP_SYNC_ROLES` | Comma-separated roles. Default `member,honorMember`. |
| `GOOGLE_GROUP_SYNC_ALLOWLIST` | Comma-separated addresses that are never removed. |

### Commands

```bash
wp rkg mailing-list status          # last sync and what would change now
wp rkg mailing-list status --list   # also print the addresses
wp rkg mailing-list sync --dry-run  # report only
wp rkg mailing-list sync            # apply (needs GOOGLE_GROUP_SYNC_DRY_RUN=false);
                                    # prints failed addresses and Google's reason
wp rkg mailing-list sync --force    # apply even if the safety brake stops it
wp rkg mailing-list resubscribe <user-id|email>  # add an unsubscribed member again
```

WP-Cron only runs when the site gets visits. On a quiet site, add a system
cron job that runs `wp cron event run --due-now` every 5–15 minutes.

### Notes

- Members are removed when their `member` (or `honorMember`) role is
  removed. Nothing removes the role automatically at year end.
- Google may store a member under a different form of their address: Gmail
  ignores dots and `+tags` (`ana.horvat+x@gmail.com` is stored as
  `anahorvat@gmail.com`), and an alias resolves to the account's primary
  address. The sync records the stored form when it adds someone and treats
  Gmail variants as the same address, so such members are not removed and
  re-added on every run.
- Sync state is stored in user meta: `rkg_mailing_list_synced_email`
  (website address when last seen in the group),
  `rkg_mailing_list_group_address` (the address as Google stores it) and
  `rkg_mailing_list_unsubscribed` (timestamp).
- Removing a member by hand in Google counts as an unsubscribe too. To get
  them back, use `resubscribe`.
- An unsubscribe survives the member's role expiring and being renewed.
