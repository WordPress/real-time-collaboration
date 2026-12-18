# Who wrote what

Every revision that is saved while a post is edited together carries a
record of who wrote each character in it. The same record says what was
added since the revision before, what was removed, and by whom.
WordPress revisions are the long-term store. A room (one post's shared
editing session) only keeps a working record between two saves.

Only intent-log rooms are recorded. The record is written on the
server, from the stored edits. A browser never receives it.

## Reading a record

```php
$record = wp_rtc_get_revision_authorship( $revision_id );
```

The function returns the record as an array, or null when the revision
has none. The record is JSON in the revision's meta, under
`_wp_rtc_authorship` (`WP_RTC_Revision_Authorship::META_KEY`).

On the command line:

```
$ wp collaboration authorship show 123
Revision 4521, saved by ana, 2026-12-18 10:20:00
+-----------+-------+-------+---------+--------------+--------------------+
| user      | wrote | added | removed | blocks added | attributes changed |
+-----------+-------+-------+---------+--------------+--------------------+
| (unknown) | 7%    | 0     | 0       | 0            | 0                  |
| ana       | 62%   | 120   | 14      | 1            | 0                  |
| ben       | 31%   | 88    | 0       | 0            | 2                  |
+-----------+-------+-------+---------+--------------+--------------------+
```

Without `--revision=<id>` it shows the newest revision that has a
record. `--format=json` prints the record as it is stored. The numbers
count UTF-16 units, the same as the engine. The command is always
registered under WP-CLI.

## The revision record

```json
{
  "v": 1,
  "seq": 1500,
  "exact": true,
  "blocks": {
    "b1": {
      "by": 12,
      "fields": {
        "content": [
          { "len": 10, "by": 12 },
          { "len": 6, "by": 7, "new": true },
          { "len": 3, "by": 12 }
        ]
      },
      "attrs": { "level": { "by": 7, "new": true } }
    }
  },
  "props": { "title": { "by": 12 } },
  "removed": [
    { "block": "b1", "field": "content", "at": 16, "len": 4, "wroteBy": 12, "by": 7 },
    { "block": "b9", "whole": true, "addedBy": 12, "by": 7 }
  ]
}
```

This says: user 12 wrote the paragraph `b1`. Since the revision before,
user 7 added 6 units to it, removed 4 units that user 12 had written,
changed its `level` setting, and removed the block `b9`.

A reader gets three answers from one revision:

- Who wrote each character: the runs under `fields`.
- What was added in this revision, and by whom: everything with `new`.
- What was removed in this revision, and by whom: the `removed` list.

The removed text itself is not stored. It is in the revision before, in
the block with the same id (`metadata.syncId` in the block comment).

**A run** is a stretch of text by one person.

| Key | Meaning |
| --- | --- |
| `len` | How many UTF-16 units. |
| `by` | The user who wrote it. `0` means unknown: the text was there before recording started. |
| `via` | The user who accepted it in review. Only on accepted text. |
| `new` | It was added since the revision before. |

Two runs next to each other with the same keys are one run.

**A block** has `by` (who added it), `new` when it was added since the
revision before, its `fields`, and `attrs`: one entry for each setting
someone changed, with `by` and `new`. A block that was changed to
another type has `typeBy`, and a block that was moved has `movedBy`,
each with `typeNew` or `movedNew` when it happened since the revision
before. `props` holds the same marks for the post's own fields, such
as the title.

**The `removed` list** has two kinds of entries. A text entry gives the
place in this revision's text (`at`) where `len` units were removed,
who wrote them (`wroteBy`) and who removed them (`by`). A `whole` entry
is a removed block, with who added it (`addedBy`). When the block was
joined into another block, `mergedInto` names that block: its text
lives on there.

**The head of the record:**

| Key | Meaning |
| --- | --- |
| `v` | The format version, `1`. |
| `seq` | The position of the room that the save was matched to. |
| `exact` | Whether the saved content is known to be the room at that position plus the saver's own edits. `false` on a save from outside the editor whose content differs from the room. |
| `changes` | `false` when what was added and removed is not known. The `new` marks and the `removed` list are left out then. |
| `restoredFrom`, `restoredBy` | On a restored revision: the revision it was restored from, and the user who restored it. |

## How a save works

1. The editor tab sends its waiting edits and waits for the answers.
2. The tab adds the position its editor shows to the save request, as
   `collaboration_seq`.
3. WordPress saves the post and makes the revision.
4. `WP_RTC_Revision_Authorship`
   (`plugins/real-time-collaboration/includes/server/class-wp-rtc-revision-authorship.php`)
   hears `_wp_put_post_revision`. Under the room lock, the engine works
   out the record at that position, compares the saved content with the
   room's document there, and credits any difference to the saving
   user. This is done in memory. The room is not changed.
5. The engine checks that the run lengths add up to the length of each
   saved text. Then the record is written on the revision, and the room
   remembers the saved position.

Step 4 is safe because of what an editor can show. Its content is the
room at the named position plus the saver's own edits. Nobody else's
text can be in the difference.

A failure in any step never fails the save. The revision then has no
record, and Query Monitor's `qm/debug` action is told why.

Special cases:

- **The saver's own edit is stored already.** The tab can name the
  position from before its own newest edits. When the content equals
  the room after those edits, that later position is used, so the edits
  are not counted in the next revision again.
- **No position named** (Quick Edit, WP-CLI, another plugin). The saved
  content is compared with the newest position of the room, and then
  with the position of the last save. The first one it equals is used.
  When it equals neither, the newest position is used, the difference
  is credited to the saver, and the record says `"exact": false`.
- **A position older than the last save.** A tab that was behind saved
  after a tab that was ahead. The runs are right. The record says
  `"changes": false`.
- **Autosaves.** Skipped. An autosave is one user's draft copy and is
  overwritten.
- **The length check fails.** No record is written.
- **Restoring a revision.** WordPress makes a new revision with the old
  content. The new revision gets the old revision's runs, with
  `restoredFrom`, `restoredBy` and `"changes": false`.
- **Revisions turned off.** No record is written. The working record is
  still kept, so the first revision after they are turned on covers
  everything since the last one.
- **A post with no room.** No record is written. A save never creates a
  room.

## The working record in the room

`WP_Intent_Log_Authorship`
(`plugins/real-time-collaboration/includes/engines/intent-log/class-wp-intent-log-authorship.php`)
holds the rules. It has no JavaScript twin. It reads only edits the
engine applied. Stored edits have their final positions, so one pass
over them is enough.

The working record has the same shape as the revision record, with one
difference: text that was removed since the last save stays in the
field as a run with `gone`, the user who removed it. A `gone` run has
no width. Removed blocks are kept in `removedBlocks`.

```json
{ "len": 4, "by": 12, "gone": 7 }
```

Without these runs the record could not tell removed text from text
that was never there. With them, a room can go any number of edits
without a save and still know who removed what. Text that is added and
removed between two saves leaves no trace: it was never in a revision.

| Edit | What the record does |
| --- | --- |
| `edit_text` insert | A new run, `by` the sender, `new`. |
| `edit_text` delete | A `new` run is dropped. Any other run gets `gone`. |
| `edit_text` keep | Nothing. A format change does not change who wrote the text. |
| `set_text` | Every run is removed as above. One new run for the new text. |
| `split_block` | The runs after the cut move to the new block. The new block's `by` is the sender. |
| `merge_blocks` | The absorbed block's runs are added to the end of the survivor's. |
| `insert_block` | The block and its inner blocks get `by` the sender. Each text is one new run. |
| `remove_block` | A block that is `new` is dropped. Any other goes to `removedBlocks`. |
| `set_attr`, `remove_attr` | `attrs[key]` gets the sender and `new`. |
| `set_property` | `props[name]` gets the sender and `new`. |
| `transform_block`, `move_block` | The block gets `typeBy` or `movedBy`. |

The check that keeps this honest: after every edit, the run lengths of
a field must add up to the length of its text. A record that fails the
check is thrown away, and the text the room holds then counts as
unknown.

**Where it is stored.** Nothing is written per edit. The record at any
position is worked out from the nearest stored record plus the rows
after it (`WP_Intent_Log_Engine::authorship_at()`). The engine stores a
record with each checkpoint, in the room meta key
`intent_log_authorship`, and keeps at most two: a save can name any
position in the history the room still has, and that history starts at
the checkpoint before the newest one. `intent_log_saved_seq` holds the
position of the newest save. The replay treats that position as a
clean-up point: `gone` runs are dropped there and `new` marks are
cleared. See [storage.md](storage.md).

A room that has no stored record starts from "all unknown": one run per
text with `by: 0`. This covers rooms that are older than the feature.

`wp collaboration rooms inspect <room> --authorship` prints the working
record at the room's newest position (a development command).

**A room that starts again.** When a room is made from the saved post,
it looks at the post's newest revisions. The first record whose blocks
and lengths match the post becomes the room's working record. This
carries authorship across a reset of the room, such as a new protocol
version or `wp collaboration storage reset`.

## Credit for an accepted review item

A reviewer who accepts a set-aside edit writes it into the post as an
ordinary edit under their own account
([conflict-review.md](conflict-review.md)). The words are still the
other person's, so the record credits them:

1. When the reviewer accepts the proposed side with no changes, the tab
   marks the edits it writes with the ids of the set-aside edits:
   `"accepts": [ "<heldEditId>" ]`.
2. The server checks that each id is an open review item and that all
   of them were written by one user. Then it stamps that user on the
   stored edit as `creditTo`. A tab can never send `creditTo` itself.
3. The record stores the text as `{ "by": writer, "via": reviewer }`.

What an accepted edit removes is the reviewer's removal.

When the reviewer changed the result before accepting, the edit stays
the reviewer's. The edits are then the difference between the document
and the merged result, and the two people's characters cannot be told
apart in it. Crediting a writer with words they did not write is the
worse mistake for an audit record.

## Turning it off, and deleting

The `wp_rtc_record_authorship` filter turns the record off for a room:

```php
add_filter( 'wp_rtc_record_authorship', '__return_false' );
```

It receives the room's name as its second argument. While it is off, no
record is stored with checkpoints and none is written on revisions. A
room that was not recorded for a while starts again from "unknown" for
the text it holds then.

Deleting the plugin deletes every record (`uninstall.php`).
Deactivating it does not.

## Known limits

- **Between two saves, order and time are lost.** The revision's date
  is the only time.
- **Format changes have no author.** Making a word bold does not change
  who wrote it, and who made it bold is not recorded.
- **Paste credits the person who pasted.** So does moving text by cut
  and paste.
- **Undo of a removal credits the person who pressed undo.** The text
  comes back as a new edit.
- **A save from outside the room can be credited twice.** Its own
  revision is right. But the room never receives a save that names no
  `base_seq` ([protocol.md](protocol.md#a-writer-that-is-not-an-editor-tab)),
  so a later editor session can send the same change again under
  another user.
- **An edit can be listed as added in two revisions.** The saved content
  holds the saver's newest edit, and the server stored someone else's
  edit just before it. The save is then matched to the position before
  both, and the next revision lists the saver's edit as added again.
- **A save that waited behind another save.** The content of a save is
  read before the tab names its position. When someone else's edit
  arrives in between, that edit is credited as if the saver had removed
  it, in that one revision. The next revision has the right runs.
- **Classic content has no lasting block id.** A classic block gets its
  id from its place in the post. When blocks move around it between two
  sessions, its record does not carry over to the next room.
- **A deleted user's id stays in old records.** A reader should show
  "deleted user". Personal data export and erasure do not cover the
  records.
- **Size.** Two people typing letter by letter in turn give one run per
  letter. `tests/benchmarks/authorship-size.php` measures this.
