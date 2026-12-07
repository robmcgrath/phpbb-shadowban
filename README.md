# Shadowban for phpBB

An independently installable phpBB extension that lets authorized moderators
shadowban accounts. It targets the phpBB **3.3.19** GA release and PHP **7.2 or
later**.

## Installation

1. Copy `ext/robmcgrath/shadowban` into the phpBB installation's `ext/` folder,
   preserving the `robmcgrath/shadowban` path.
2. Sign in to the Administration Control Panel and enable **Shadowban** under
   **Customise → Manage extensions**. The extension migration creates its
   state/history tables and registers its permissions.
3. Assign the extension permissions under **Permissions → Global permissions**
   or the relevant forum permissions. The full administrator role receives
   `a_shadowban`; the full moderator role receives `m_shadowban` and
   `m_shadowban_view`. Other roles can be granted these permissions explicitly.

The extension adds a **Manage shadowban** link to user profiles for users with
permission to manage shadowbans. The page displays the current state, applied
date, internal reason, and action history. Applying or removing a shadowban
requires a valid phpBB form token.

## Behavior and permissions

- `m_shadowban` or `a_shadowban`: apply and remove shadowbans.
- `m_shadowban_view` or `a_shadowban`: see shadowbanned authors' posts and a
  staff-only post indicator.
- The affected user retains visibility of their own content. Other users'
  shadowbanned content remains hidden from them.
- Existing and new posts are filtered through phpBB 3.3.19's content-visibility
  SQL and row-visibility hooks. Search result caches are invalidated when a
  shadowban changes, and topic/forum last-post metadata and unread indicators
  are recalculated to exclude hidden posts, including topic/forum counters and
  unread indicators.
- New notifications and emails caused by shadowbanned posts or PMs are
  suppressed; queued in-app notifications tied to that author's posts and
  topics are removed when the shadowban is applied. A shadowbanned sender's PM
  is stored with a sender-only recipient, moved into their Sent Messages
  folder, and removed from their Outbox; the intended recipient addresses are
  retained for the sender's view.

## Upgrade, disable, and uninstall

For an upgrade, replace the extension files and run the phpBB extension
database update process in the ACP if prompted. Preserve the extension data
tables during file upgrades.

Disabling the extension stops its event listeners but leaves the extension
tables and forum content intact. Uninstalling it removes only its own state,
history, and permission definitions through phpBB's migration rollback. Forum
posts and PMs are not deleted.

## Known limitations

This implementation has not been exercised against a live phpBB installation
or database in this repository. Install and test it on a staging copy of the
target forum before production use.

- It targets phpBB 3.3.19 core paths. Third-party extensions or custom code
  that reads posts with raw SQL instead of phpBB's visibility helpers can
  bypass the filters.
- A quote copied into another user's post is independent user-authored text.
  The extension cannot reliably identify or remove arbitrary copied text.
- Emails and notifications delivered before a shadowban cannot be retracted.
  Stored notification entries removed on shadowban are not recreated if the
  account is later unshadowbanned; new notification dispatch resumes.
- PM edits are stored as a new sender-only message so an existing recipient
  relation cannot receive changed text. Existing PM attachments are not copied
  to that new message automatically.
- A PM submission racing a moderator's shadowban action can pass its status
  check just before the state change commits; this edge requires integration
  testing and cannot be made atomic with the available pre-submission event.
- Other internal caches, external feed readers, browser caches, and content
  already copied by users are outside the extension's control.

The technical design and source-research record is in
[`docs/technical-design.md`](docs/technical-design.md). Focused standalone checks
and phpBB 3.3.19 database-backed regression tests are under [`tests/`](tests/).
The database test setup and its coverage boundaries are documented in
[`tests/phpbb_integration/README.md`](tests/phpbb_integration/README.md).
