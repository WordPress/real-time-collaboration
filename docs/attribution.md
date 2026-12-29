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
`_wp_rtc_authorship` (`WP_RTC_Revision_Authorship::META_KEY`). It is
stored in a shorter form than the one shown here. See
[The stored form](#the-stored-form).

`WP_RTC_Revision_Authorship::summarize()` counts what each user did
in a record. User `0` is "unknown":

```php
$numbers = WP_RTC_Revision_Authorship::summarize( $record );
// array(
//     0  => array( 'wrote' => 15, 'added' => 0, 'removed' => 0, 'blocks_added' => 0, 'attributes_changed' => 0 ),
//     12 => array( 'wrote' => 120, 'added' => 120, 'removed' => 14, 'blocks_added' => 1, 'attributes_changed' => 0 ),
//     7  => array( 'wrote' => 88, 'added' => 88, 'removed' => 0, 'blocks_added' => 0, 'attributes_changed' => 2 ),
// )
```

The numbers count UTF-16 units, the same as the engine. There is no
WP-CLI command for the records. On the command line, use `wp eval`:

```
$ wp eval 'echo wp_json_encode( wp_rtc_get_revision_authorship( 4521 ) );'
```

## The revision record

```json
{
  "v": 1,
  "seq": 1500,
  "head": 1500,
  "exact": true,
  "contentHash": "9f86d081884c7d65...",
  "prev": { "revision": 4498, "hash": "2c26b46b68ffc68f..." },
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
    { "block": "b1", "field": "content", "at": 16, "len": 4, "wroteBy": 12, "removedBy": 7 },
    { "block": "b9", "whole": true, "addedBy": 12, "removedBy": 7 }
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
| `by` | The user who wrote it. `0` means unknown: the text was there before recording started, or the record lost track of it (see `lostAt` below). |
| `via` | The user who accepted it in review. Only on accepted text. |
| `new` | It was added since the revision before. |

Two runs next to each other with the same keys are one run.

**A block** has `by` (who added it), `new` when it was added since the
revision before, its `fields`, and `attrs`: one entry for each setting
someone changed, with `by` and `new`. A setting that was taken away
since the revision before has `removed` in its entry. A block that was
changed to another type has `type`, and a block that was moved has
`moved`, each with `by` and `new` in the same way. `props` holds the
same marks for the post's own fields, such as the title.

A block with `lostAt` is one the record lost track of at that room
position. Its text counts as unknown from there on. See
[When the record does not fit](#when-the-record-does-not-fit).

**The `removed` list** has two kinds of entries. A text entry gives the
place in this revision's text (`at`) where `len` units were removed,
who wrote them (`wroteBy`) and who removed them (`removedBy`). A `whole`
entry is a removed block, with who added it (`addedBy`). When the block
was joined into another block, `mergedInto` names that block: its text
lives on there.

A text entry with no `at` is text that was moved into a new block by a
split, and removed with that block before the next save. Its place is
not known any more. `block` then names the block it was cut from.

**The head of the record:**

| Key | Meaning |
| --- | --- |
| `v` | The format version, `1`. |
| `seq` | The position of the room that the save was matched to. |
| `head` | The newest position of the room at the save. A `seq` far behind it means the saved content was old. |
| `exact` | Whether the saved blocks are the same as the room at `seq`. When `false`, the difference was credited to the user who saved. |
| `contentHash` | The SHA-256 of the revision's content. |
| `prev` | The record before this one: its revision, and the SHA-256 of that record as stored. Left out on a post's first record. |
| `changes` | `false` when what was added and removed is not known. The `new` marks and the `removed` list are left out then. |
| `restoredFrom`, `restoredBy` | On a restored revision: the revision it was restored from, and the user who restored it. |

## The stored form

The meta value is the same record with two parts written shorter. This
cuts the size of a record with many runs by about half.

A run is a list: length, writer, `1` when it is new, and the reviewer.
Zeros at the end are left out.

```json
[ [ 10, 12 ], [ 6, 7, 1 ], [ 3, 12 ], [ 4, 12, 1, 7 ] ]
```

Removed text is grouped by block and by field. Each entry is: place,
length, writer, remover. Removed blocks are in `removedBlocks`.

```json
{
  "removed": { "b1": { "content": [ [ 16, 4, 12, 7 ] ] } },
  "removedBlocks": [ { "block": "b9", "addedBy": 12, "removedBy": 7 } ]
}
```

`WP_Intent_Log_Authorship::pack()` and `unpack()` turn one form into
the other. Read a record with `wp_rtc_get_revision_authorship()`, not
from the meta value.

## Checking the records

The records are meant for audits, so each one can be checked later:

- `contentHash` ties a record to the content of its revision. A record
  whose hash does not fit was not written for that content.
- `prev` ties a record to the one before it. A record that is changed
  or deleted later no longer fits the hash in the next record.

`WP_RTC_Revision_Authorship::verify()` checks both for every revision
of a post, oldest first:

```php
$rows = WP_RTC_Revision_Authorship::verify( $post_id );
// array(
//     array( 'revision' => 4498, 'record' => 'yes', 'content' => 'ok', 'chain' => 'start' ),
//     array( 'revision' => 4510, 'record' => 'no', 'content' => '', 'chain' => '' ),
//     array( 'revision' => 4521, 'record' => 'yes', 'content' => 'ok', 'chain' => 'ok' ),
// )
```

`content` is `ok` or `changed`. `chain` is `start` for a post's first
record, `ok`, `gone` when the record it names is not there any more, or
`broken` when the record before it was changed or another one is named.
WordPress deletes a post's oldest revisions when a revision limit is
set, so `gone` on the oldest record that is left is expected. A row
with `changed` or `broken` is a record that does not check out.

This has a limit. The records live in post meta, and anyone who can
write post meta can rewrite a record together with every record after
it. Someone who can delete a revision deletes its record too. The check
finds a single record that was edited or removed. It does not stop an
administrator.

A site that needs more copies each record to a place WordPress cannot
write to. The `wp_rtc_authorship_recorded` action fires after each
record is written:

```php
add_action(
	'wp_rtc_authorship_recorded',
	function ( $revision_id, $record, $json, $post_id, $replaces ) {
		// $json is the record as stored. Its SHA-256 is the `prev.hash`
		// of the post's next record.
		my_audit_log_append( $post_id, $revision_id, $json, $replaces );
	},
	10,
	5
);
```

The action fires twice for a restored revision. WordPress restores a
revision by saving the post, so the record of that save is written
first. The record with the restored revision's writers then takes its
place, and `$replaces` is true. A log that only adds entries keeps
both: the entry with `$replaces` is the record of that revision, and it
is the one the post's next record names in `prev`.

## How a save works

1. The editor tab sends its waiting edits and waits for the answers.
2. The tab adds the position its editor shows to the save request, as
   `collaboration_seq`.
3. WordPress saves the post and makes the revision.
4. `WP_RTC_Revision_Authorship`
   (`plugins/real-time-collaboration/includes/server/class-wp-rtc-revision-authorship.php`)
   hears `_wp_put_post_revision`. The engine picks the position of the
   room that the saved content matches (see below), and credits any
   difference between the room there and the saved content to the
   saving user. This is done in memory. The room is not changed.
5. The engine checks that the run lengths add up to the length of each
   saved text. Then the record is written on the revision, and the room
   remembers the saved position.

**Which position a save is matched to.** The position a tab names is a
hint, not a fact: a request can name any number. So the saved content
is compared with the room at up to four positions, in this order:

1. The named position plus the saver's own edits that follow it.
2. The named position.
3. The position of the save before.
4. The newest position.

The first position where the room's blocks equal the saved blocks is
used, and the record says `"exact": true`. When none does, the position
with the smallest difference is used, the difference is credited to
the saver, and the record says `"exact": false`.

The blocks are compared first. Between positions whose blocks differ
from the saved blocks by the same amount, the one where fewer of the
saved title and excerpt differ is used. So when someone changes only
the title in the room and another person saves it without naming a
position, the title stays with the person who changed it. `exact` is
about the blocks alone.

An example of why. Ben types a paragraph. Ana saves the post and names
position 0, from before Ben typed. If the named position were trusted,
Ben's paragraph would be "the difference" and would be credited to Ana.
With the rule above, the saved content equals the newest position, so
that one is used and the paragraph stays Ben's.

**The room lock.** The comparison can take seconds on a very long
post, so it does not hold the room lock: people keep typing while a
save is worked out. A lock of its own keeps two saves of one post in
order. The room lock is held only to store the saved position at the
end.

A failure in any step never fails the save. The revision then has no
record, and Query Monitor's `qm/debug` action is told why.

Special cases:

- **The saver's own edit is stored already.** The tab can name the
  position from before its own newest edits. When the content equals
  the room after those edits, that later position is used, so the edits
  are not counted in the next revision again.
- **No position named** (Quick Edit, WP-CLI, another plugin). Positions
  3 and 4 of the list above are compared.
- **A position older than the last save.** A tab that was behind saved
  after a tab that was ahead. The runs are right. The record says
  `"changes": false`, and `head` shows how far behind the content was.
- **A saver whose HTML WordPress filters.** WordPress filters what a
  user without the `unfiltered_html` capability saves. On a multisite
  that is everyone but a super admin. In a block's settings, the title
  and the excerpt, the filter writes `&`, `<` and `>` as HTML entities:

  ```
  In the room:        { "url": "https://example.com/?a=1&b=2" }
  In the saved post:  { "url": "https://example.com/?a=1&amp;b=2" }
  ```

  A value that differs only in this way is not a change. It keeps the
  writer it had, and the save can still be `exact`. A value the filter
  cuts something out of is a change, and it is credited to the saver.
- **Autosaves.** Skipped. An autosave is one user's draft copy and is
  overwritten.
- **The length check fails for a block.** That block starts over as
  unknown, with `lostAt`. The other blocks keep their runs.
- **Restoring a revision.** WordPress makes a new revision with the old
  content. The new revision gets the old revision's runs, with
  `restoredFrom`, `restoredBy` and `"changes": false`. This happens
  only when the old record's `contentHash` fits the restored content,
  and only when the save that the restore makes got a record itself. A
  post with no room, or a room with the record turned off, gets none.
- **Revisions turned off.** No record is written. The working record is
  still kept, so the first revision after they are turned on covers
  everything since the last one.
- **A post with no room.** No record is written. A save never creates a
  room.
- **A room of an older protocol version.** No record is written.
  Loading such a room resets it, and a save must not do that.

## The working record in the room

`WP_Intent_Log_Authorship`
(`plugins/real-time-collaboration/includes/engines/intent-log/class-wp-intent-log-authorship.php`)
holds the rules. It has no JavaScript twin. It reads only edits the
engine applied. Stored edits have their final positions, so one pass
over them is enough.

The working record has the same shape as the revision record, with one
difference: text that was removed since the last save stays in the
field as a run with `gone`, the user who removed it. A `gone` run has
no width. Removed blocks are kept in the `removed` list.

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
| `set_text` | The old and the new text are compared. What they share at the start and at the end keeps its runs. The part between is removed and inserted as above. The same text again changes nothing. |
| `split_block` | The runs after the cut move to the new block. The new block's `by` is the sender, and it remembers the block it was cut from until the next save. |
| `merge_blocks` | The absorbed block's runs are added to the end of the survivor's. |
| `insert_block` | The block and its inner blocks get `by` the sender. Each text is one new run. |
| `remove_block` | A block from before the last save goes to `removed`. A `new` block is dropped, but text in it from before the last save goes to `removed` as removed text. |
| `set_attr`, `remove_attr` | `attrs[key]` gets the sender and `new`. Setting the value it has already changes nothing. |
| `set_property` | `props[name]` gets the sender and `new`. Setting the value it has already changes nothing. |
| `edit_text` of a text field of the post | The title, the excerpt and a text meta key are text outside the blocks ([protocol.md](protocol.md#the-posts-text-fields)). `props[name]` gets the sender and `new`, as for `set_property`. There are no runs for these fields. A change of formats only changes nothing. |
| `transform_block`, `move_block` | The block's `type` or `moved` gets the sender and `new`. |

An example for `remove_block`. A saved paragraph says "One two". Ben
presses Enter after "One", which moves " two" into a new paragraph, and
then deletes that paragraph. The new paragraph was never saved, so it
leaves no trace. But " two" was in the last revision and is gone now.
The next revision lists it:

```json
{ "block": "b1", "field": "content", "len": 4, "wroteBy": 12, "removedBy": 7 }
```

### When the record does not fit

The check that keeps this honest: the run lengths of a field must add
up to the length of its text, and the record must hold the same blocks
as the document. The check runs each time the record is worked out for
a position.

A block that fails the check starts over: its text is one run by user
`0`, and the block gets `lostAt` with the room position. The other
blocks keep what is known about them. The `wp_rtc_authorship_lost`
action fires with the room, the problems by block id, and the position,
so a site can log it. It can fire more than once for one loss, until
the next checkpoint stores the repaired record.

```php
add_action(
	'wp_rtc_authorship_lost',
	function ( $room, $problems, $seq ) {
		error_log( "Authorship lost in {$room} at {$seq}: " . implode( '; ', $problems ) );
	},
	10,
	3
);
```

### Where it is stored

Nothing is written per edit. `WP_Intent_Log_Room_Authorship`
(`plugins/real-time-collaboration/includes/engines/intent-log/class-wp-intent-log-room-authorship.php`)
keeps one record per room, in the room meta key
`intent_log_authorship`: the record at the position where the room's
history starts.

```php
array( 'seq' => 500, 'record' => array( /* the working record */ ) )
```

The record at any later position is that record plus the stored edits
up to the position (`WP_Intent_Log_Engine::authorship_at()`). A
checkpoint trims the oldest rows, so it first stores the record for the
position the history will start at.

`intent_log_saved_seq` holds the position of the newest save. Working
out a record treats that position as a clean-up point: `gone` runs are
dropped there and `new` marks are cleared. A room that is made from the
saved post starts with this position at 0. See
[storage.md](storage.md).

A room that has no stored record at all starts from "all unknown": one
run per text with `by: 0`. This covers rooms that are older than the
feature. A room whose stored record is for another position, or cannot
be read, counts as lost: every block gets `lostAt`. This covers a
record that could not be stored at a checkpoint, and a room that was
not recorded for a while. A failure to work out or store the record
never fails the edit that caused the checkpoint.

`wp collaboration rooms inspect <room> --authorship` prints the working
record at the room's newest position (a development command).

**A room that starts again.** When a room is made from the saved post,
it looks at the post's newest revisions. It takes the first record
whose `contentHash` fits the post's content and whose blocks and
lengths match. That record becomes the room's working record. This
carries authorship across a reset of the room, such as a new protocol
version or `wp collaboration storage reset`. With no such record, every
text the room starts with is by user `0`.

## Credit for an accepted review item

A reviewer who accepts a set-aside edit writes it into the post as an
ordinary edit under their own account
([conflict-review.md](conflict-review.md)). The words are still the
other person's, so the record credits them:

1. When the reviewer accepts the proposed side with no changes, the tab
   marks the edits it writes with the ids of the set-aside edits:
   `"accepts": [ "<heldEditId>" ]`.
2. The server checks that each id is an open review item, that all of
   them were written by one other user, and that the sender may accept
   them.
3. The server compares the new edit with the set-aside edits. It
   stamps what they share on the stored edit as `credit`. A tab can
   never send `credit` itself.
4. The record stores the credited text as
   `{ "by": writer, "via": reviewer }`.
5. The review items are closed as accepted in the same request. An item
   gives credit once. An edit that the server throws away
   (`discarded`) puts nothing into the post, so it gets no credit and
   its items stay open.

What `credit` covers:

- **Text.** Only a text that the set-aside edits inserted, where the
  new edit inserts it too. Typing counts as what it adds up to: three
  set-aside edits that type "c", "a" and "t" count as "cat".
- **A block or a setting** (`"whole": true`). A new block of the same
  type with the same texts, or the same setting with the same value.

```json
{ "credit": { "by": 12, "texts": [ "red cat" ] } }
```

With this stamp, an edit that inserts "a red cat sat" gives 7 units to
user 12 and 6 units to the reviewer. Each set-aside text is credited
once per request. When two edits of a request name lists that share an
item (`[ "a" ]` and `[ "a", "b" ]`), the item counts for the first list
only.

The words in the edit are what counts, not the `accepts` mark. A tab
that names a review item on an edit with other text gets no credit for
that text, and the item stays open.

What an accepted edit removes is the reviewer's removal.

When the reviewer changed the result before accepting, the tab sends no
`accepts` and the edit stays the reviewer's. When the two cannot be
told apart, the text is the reviewer's too. Crediting a writer with
words they did not write is the worse mistake for an audit record.

The tab sends a review decision only after the edit that applies the
item, or together with it. The server gives credit only while the item
is open.

## Turning it off, and deleting

The `wp_rtc_record_authorship` filter turns the record off for a room:

```php
add_filter( 'wp_rtc_record_authorship', '__return_false' );
```

It receives the room's name as its second argument. While it is off, no
record is stored with checkpoints and none is written on revisions,
also not for a restored revision. A room that was not recorded for a
while starts again from "unknown" for the text it holds then: the room
remembers the position of the newest edit it stored while the record
was off (`intent_log_unrecorded_seq`), and everything it held there is
by user `0`. The edits stored in that time are never credited, also
when the record is turned on again before the next checkpoint.

Deleting the plugin deletes every record (`uninstall.php`), in batches
of 1,000 rows. Deactivating it does not.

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
- **The HTML filter can remove markup when a user saves.** A user
  without the `unfiltered_html` capability saves a post that holds a
  `<script>` or an `<iframe>` someone else wrote. WordPress removes it
  from the saved content. The record lists it as removed by the saver,
  and the save is not `exact`. The comparison works word by word, so
  the spaces next to the removed part can be credited to the saver. In
  a Custom HTML block, the text that is left can be too.
- **Classic content has no lasting block id.** A classic block gets its
  id from its place in the post. When blocks move around it between two
  sessions, its record does not carry over to the next room.
- **A deleted user's id stays in old records.** A reader should show
  "deleted user". Personal data export and erasure do not cover the
  records.
- **A record can be rewritten by someone who can write post meta.**
  See [Checking the records](#checking-the-records).
- **Text in settings has no runs.** A link target, the HTML of a Custom
  HTML block and a table cell are settings of their block. The record
  says who changed the setting last, not who wrote each character.
- **An accepted review item can be credited to the reviewer.** The
  server credits the writer only for text it can match (see above). A
  result that is written another way stays the reviewer's.
- **Size.** Two people typing letter by letter in turn give one run per
  letter: about 8 bytes per letter in the stored form.
  `tests/benchmarks/authorship-size.php` measures this. WordPress loads
  the meta of a post's revisions when it lists them, so a post with
  many revisions and many runs costs memory on each save.
