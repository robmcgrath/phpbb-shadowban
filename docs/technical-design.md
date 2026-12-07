# Shadowban extension: Stage 1 research and technical design

**Status:** Approved design; implementation is now targeting the latest GA tag, phpBB `release-3.3.19` (`10356c2c3be3804402c7616e18bb53d54c02f143`).
**Repository target:** README identifies phpBB 3.3, but this repository contains no installed forum or database.

## 1. Findings and scope

There is no phpBB installation, version file, `composer.json`, database dump, installed extension directory, or test harness in this repository. The implementation target is therefore the latest GA release tag rather than a verified local forum. The runtime PHP version, database schema/engine, installed extensions, and compatibility conflicts on the administered forum remain unknown.

The initial 3.3.x-only review missed two central visibility extension events in the latest GA source. phpBB 3.3.19 provides both:

- `core.phpbb_content_visibility_get_visibility_sql_before`
- `core.phpbb_content_visibility_get_forums_visibility_before`
- `core.phpbb_content_visibility_get_global_visibility_before`
- `core.phpbb_content_visibility_is_visible`

The first three are called by phpBB's reusable content-visibility SQL helpers; core callers include topic/forum views, search, feeds, attachment authorization, profile activity, and visibility-aware counters. The row-level event covers direct `is_visible()` checks. `core.notification_manager_add_notifications_before` can explicitly override notification creation before recipient selection and notification-method dispatch. `core.submit_pm_before` and `core.submit_pm_after` bracket PM storage and delivery handling. This is a supported core integration strategy, but third-party extensions using raw SQL and quoted text copied into another user's post still need separate handling.

## 2. Proposed architecture

Build a normal phpBB extension, `robmcgrath/shadowban`, with a service, event subscriber, migrations, language strings, permission definitions, and a moderator management page linked from user profiles. Use the central visibility events above to append an indexed `NOT EXISTS` predicate to all three SQL helper variants and to deny direct row-level visibility checks. Use the notification-manager override for outgoing post/PM notifications and email.

The intended visibility rule is: show normal content to everyone; show shadowbanned authors' content only to that author and staff granted a dedicated extension permission. The affected author must not see other shadowbanned users' content merely because they are shadowbanned. Content state remains in the extension's overlay, so unshadowbanning restores its normal visibility without rewriting or deleting posts.

The extension must maintain a release-specific coverage matrix of all core retrieval and delivery paths before this architecture can be represented as complete. Third-party extensions and custom endpoints cannot be covered implicitly.

## 3. Proposed storage

Use extension-owned tables created and removed through phpBB migrations; do not alter core post, topic, user, or PM tables.

- A current-state table keyed/indexed by `user_id`, holding active status, applied timestamp, moderator ID, and internal reason.
- An append-only action/history table holding user ID, action (apply/remove), timestamp, acting moderator, and reason. Index by `(user_id, timestamp)` and `(action, timestamp)`.

This keeps status checks indexed and preserves audit history across repeated ban/unban cycles. The actual table prefix and column types must follow the target release's DBAL/schema conventions. Uninstall removes only extension-owned records; it never deletes forum content.

## 4. Visibility enforcement and content lifecycle

For each verified core query path, add an indexed `NOT EXISTS`/equivalent predicate against active shadowban state, with explicit exceptions for the current author and authorized staff. Keep filtering in SQL before pagination and counts are computed; post-query/template filtering can leak content through page totals, last-post metadata, unread state, or alternate output.

New and existing posts are covered by the same status lookup, so an active shadowban hides historical content without modifying it, while removal of the state makes content eligible for normal phpBB visibility rules again. Cache per-user status for submission/management checks and invalidate on changes; query-time visibility still needs a reliable SQL predicate to avoid per-post lookups and stale cached lists.

The required verification must include direct post URLs, attachment IDs/download URLs, quote rendering, profile/history, feeds, search, topic/forum summaries, notifications/email, unread counts, and pagination. The inspected event set alone is not enough to assert that this matrix is complete.

## 5. Private-message suppression

`core.submit_pm_before` runs before PM recipient rows are constructed. phpBB requires at least one recipient, so the extension routes the message to a sender-only recipient row. In `core.submit_pm_after`, it adds a sender-side Sent Messages row, removes the temporary no-box row and Outbox row, and keeps the original To/BCC display addresses in the message record. phpBB's PM deletion helper updates unread counters while removing the temporary row. `core.notification_manager_add_notifications_before` short-circuits PM notifications before email methods run. Incoming PMs from ordinary users remain unchanged.

The 3.3.19 source confirms the relevant event order and PM row/counter behavior. Edit, group, forward, attachment, and concurrent-send cases still require targeted integration tests; do not claim those cases verified without them.

## 6. Permissions and moderator interface

Define extension permissions through phpBB's permission system: one to manage shadowbans and another to view suppressed content. Grant them through configured moderator/admin roles rather than usernames or hard-coded group IDs. Check permissions server-side on every controller/action and use phpBB form keys/CSRF protection. The candidate interface is an MCP module for applying/removing bans and reviewing the action history; ordinary users, including the affected account, must not receive status or indicator data.

Any moderator-side content indicator must be added only after the staff permission check and must never be rendered to the affected author or ordinary users.

## 7. Compatibility, limits, and unresolved requirements

- The target source is phpBB 3.3.19, but the administered forum's exact version, PHP version, database engine/schema, and installed extensions are unknown.
- The central visibility hooks cover core code paths that use phpBB's visibility service; third-party extensions or custom APIs using raw SQL can bypass them.
- Content copied into a normal user's post is independent text, not a live reference to its original post. A renderer cannot reliably identify manually copied content, so absolute suppression of copied quotations cannot be guaranteed without changing user-authored text or the quote model.
- Existing emails cannot be retracted. New notifications/email from shadowbanned authors can be suppressed before dispatch.
- Moderator visibility is feasible only where each content path has an extension-permission-aware interception point.
- Exact “normal user” presentation for author-owned content must be checked against phpBB's own moderation and visibility behavior; do not mark posts unapproved as a shortcut, since it can change author-facing behavior and collide with existing moderation state.

The implementation can enforce visibility across phpBB 3.3.19's native visibility-helper paths without fragile query-string rewriting. It cannot certify third-party raw-SQL paths or arbitrary copied quotations. Those limits must remain explicit rather than being presented as universally protected.

## 8. Test strategy

The repository has standalone tests for SQL predicate construction and PM recipient rewriting, plus a phpBB 3.3.19 database-backed regression test for normal/author visibility, hidden-topic replies, counts and last-post metadata, notification suppression, PM recipient storage, state transitions, and permission checks. These tests do not exercise live HTTP routes/CSRF, attachment downloads, feeds, or concurrent PM/moderation requests. Run the phpBB database test on a staging/test checkout; do not infer coverage of untested core paths.

This repository does not contain a phpBB installation or vendored test dependencies. During implementation, execution of PHP tests was denied by the environment, so no test run result is available.

## 9. Stage 1 decision

phpBB 3.3.19 exposes supported central visibility and notification hooks, making a core-path extension implementation feasible. The administered forum's actual release and third-party extension inventory remain unavailable, and arbitrary user-authored copies of suppressed text remain outside reliable extension control.

## 10. Implementation status and verified boundaries

The extension now implements the supported SQL and row-visibility hooks, profile
management link/controller, permission checks, state/history migrations,
notification suppression (including removal of queued notifications for prior
posts), sender-only PM routing, and staff-only post marking.
It also clears phpBB's cached search result sets when a shadowban changes and
recalculates forum/topic last-post metadata where the stored last author is
hidden. The approved design's proposed MCP page was replaced with a
permission-protected profile action; no core files are modified.

The repository includes focused standalone checks for visibility predicate
construction and PM recipient rewriting, plus a database-backed phpBB 3.3.19
regression test covering SQL visibility, hidden-topic metadata, notification
suppression, PM recipient rows, and service-level management transitions.
These tests have not been executed because PHP test execution was denied in the
environment. Live HTTP/CSRF, attachment access, feed rendering, and moderator
browser workflows remain unverified. The deployment must be exercised on a
staging installation of phpBB 3.3.19 before production use.

The current core-path protections do not make a universal guarantee: raw SQL
from third-party extensions, arbitrary copied quotations, previously delivered
emails, and data already retained by external feed readers cannot be retracted.
PM edits are converted to sender-only new messages to avoid modifying a copy
that might already be visible to recipients; attachments from the old PM are
not automatically copied. A PM submit can also race the shadowban state
transition because phpBB's supported pre-submit event is outside the core PM
database transaction; production deployments should account for this limitation.
