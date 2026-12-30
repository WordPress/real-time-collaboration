# Transports

A transport is how updates move between the editor and WordPress. The
intent-log engine runs over either transport. Both
transports carry the same request (the room envelope in
[protocol.md](protocol.md)); they differ in who holds a connection open
and what that costs the host. Run `npm run bench -- --suite=transport`
for measured latency and idle traffic on your hardware.

| Transport | Edit-to-visible | Idle cost per collaborator | Needs from the host |
| --- | --- | --- | --- |
| `http-polling` | seconds, bounded by the poll interval; under a second when the advisory channel is up | one request per interval, or none while nothing changes | nothing |
| `websocket` (default) | tens of milliseconds | a few frames per heartbeat, plus the daemon | the daemon, and a proxy that passes the WebSocket upgrade |

WebSocket is the default, with polling as its backup. A tab polls until
its socket opens and whenever the socket is down, and takes the room
back onto the socket when it opens again. A site that has not said
where its daemon is (the "WebSocket server" setting is empty,
neither `WP_RTC_WEBSOCKET_HOST` nor `WP_RTC_WEBSOCKET_PORT` is
defined, and nothing answers the `wp_rtc_websocket_url` filter) is
taken to have no daemon: its tabs never try a socket connection and
poll, with the WebRTC advisory channel. So the default needs nothing
from the host until a daemon is set up.

A post admits <!-- const:DEFAULT_CLIENT_LIMIT_PER_ROOM -->5<!-- /const --> editor
tabs by default, including the joining tab, checked on a tab's first
connection (`sync.pollingProvider.maxClientsPerRoom`). The websocket
transport falls back to polling when its connection fails, and comes
back when it can. Every setting is explained on the Settings → Collaboration screen
itself. The options are plain WordPress options, so WP-CLI and the REST
settings endpoint can set them. Every one starts with `wp_rtc_`: the
on/off switch is `wp_rtc_enabled`, the
transport `wp_rtc_transport`, and the advisory channel
`wp_rtc_advisory_channel`. The stored transport takes priority over the
`WP_COLLABORATION_TRANSPORT` constant,
and the `wp_rtc_websocket_url` filter over the daemon address.

## Polling and the advisory channel

Short polling is the transport every host can run: the editor sends
`POST /wp-rtc/v1/updates` on a timer with every open room's queued
edits and gets back the rows it has not seen. Beside it, every editor
tab opens an **advisory channel** to the other tabs on its post. The
channel carries presence (who is here, and where their caret is) and the
sentence "I landed rows, go and poll", never content. It uses WebRTC
between browsers. WordPress
Heartbeat and the polls carry the WebRTC handshake. Select plain Polling
to disable this channel.

The channel decides how often a tab polls:

1. **When you are alone, the tab polls only to send your edits**,
   except for 30 seconds after the page loads or regains focus, when it
   also polls on a timer. Edits go out at most once per polling
   interval, and at once before a save and when the tab is hidden.
   The heartbeat's answer names the room's newest row, so a script or
   WP-CLI saving the post still wakes the tab.
2. **When a peer cannot be reached, the tab polls on a timer**: the
   "Polling interval" setting, <!-- const:POLLING_INTERVAL_DEFAULT -->5<!-- /const --> seconds
   by default.
3. **When every peer can be reached, the tab polls only when needed**:
   when it has edits to send, when a peer says it stored new rows, or
   when the heartbeat reports rows it has not seen. No timer.
4. **The channel is a hint only.** It never changes the content a tab
   shows. The server's presence records say who is in the post; the
   channel only shows presence faster. Carets are the one thing that
   travels on the channel alone: see
   [Carets and presence](#carets-and-presence).
5. **The channel runs only while a tab is polling.** The websocket
   transport carries everything itself while its socket is open. The
   channel starts when the socket is down and polling takes over.

If the channel fails (it never connects, a peer drops off it, or more
than <!-- const:DEFAULT_MAX_PEERS -->8<!-- /const --> tabs are on one post), the tab polls on its timer as if
there were no channel. Nothing is lost. A hidden tab polls every 25
seconds.

## WebSocket

The websocket transport moves everything over one socket per tab to the
sync daemon (`wp collaboration sync-server`). The daemon validates the
WordPress login cookie and requires an exact allowed Origin. The browser
opens the socket directly with the `wp-rtc` subprotocol. Whenever the socket is
down (authentication refused, daemon unreachable, dropped, or not open within
five seconds) polling carries on from the last row the socket
delivered, and the socket takes over again from the last row polling
delivered when it reopens. Only one of them serves a room at a time, so
no row repeats. Plain `ws://` must never leave a dev box;
the `wss://` address behind TLS goes in the "WebSocket server"
setting.

## When the last editor leaves

A room keeps changes received by the server when tabs close, reload, or
lose their connection. A new editor continues from that shared working
copy. Presence tracks who is connected; it never deletes stored content.
The old discard setting and empty-room reset filter no longer apply.

Changes still waiting in a browser cannot survive that browser closing.
Save or publish to update the post itself. Room responses still carry a
generation token so clients can detect an explicit storage reset or an
engine change.

## Carets and presence

There are two ways to show where the other people are, and a site uses
one of them. The "Awareness interval" setting chooses: 0 (the default)
is live carets, any other value is block presence.

### Live carets

Each person sees the others' carets and selected text in the editor.
Gutenberg's own overlay draws the ones in the blocks, and the plugin
draws the ones in the title
([Carets outside the blocks](#carets-outside-the-blocks)). A caret is sent when it moves, at most
once every <!-- const:CARET_SEND_INTERVAL_MS -->250<!-- /const --> ms,
and the last position is always sent.

**A caret is never stored.** It is only useful while it is fresh, so no
request to the server and no database row ever carries one.

- **On the socket**, a caret travels in a message of its own, `caret`
  ([protocol.md](protocol.md#the-caret-message)). The daemon passes it
  on to the room's other sockets and keeps nothing.
- **On polling**, a caret travels over the advisory channel, with the
  rest of the presence the channel carries. With plain Polling (no
  channel), or while the channel to a person is down, that person's
  caret is not shown. Their name and avatar still are.

Because nothing remembers a caret, each tab sends its own again when a
new person appears in the room, when its socket opens again, and with
its presence every <!-- const:AWARENESS_INTERVAL_MS -->10000<!-- /const --> ms.
The last one is for a person who comes back from polling, for example
after the daemon restarted. They were on the presence list all along, so
nobody can tell that they need the carets again. A tab that is alone in
the post sends none.

**How a caret stays at the right letter.** A caret names a block, a
text field, an offset, and the room position (`seq`) that offset was
measured at. The offset is measured in the text the server has
confirmed, without the sender's own edits that are still unanswered.
The tab that receives it moves the offset through every edit it holds
after that position, then through its own unanswered edits. So a caret
does not slide when someone types in front of it, on either screen:

```text
The text is "Hello world". Ana's caret is behind "Hello" (offset 5, seq 340).
Ben types "Oh, " at the start. On Ben's screen, at once: "Oh, Hello| world".
Ana's caret is drawn at offset 9. No new message from Ana was needed.
```

A person who types letters or presses Enter sends no caret messages for
it: the other tabs move the caret with the edits they receive. Backspace
and Delete can send one or two more.

Each person can also turn on "Outline collaborators' blocks" in the
editor's Preferences. The block a caret is in then has an outline too.

What live carets do not do:

- The title shows no caret while the post is shown inside its template,
  because the title is another block there. Its avatar is not a target
  for the "jump to" click in the list of people either.
- A caret in a block the receiver does not hold yet shows nothing until
  the block arrives.
- A caret in a table cell shows as an outline around the whole table. The
  engine keeps a table's cells as one value and not as texts.
- A tab that drops from the socket to polling keeps receiving carets
  only from the tabs its advisory channel reaches.
- If a caret message is lost on the socket, the caret stays where it
  was for up to ten seconds, until its owner's tab sends it again.
- A Gutenberg whose presence object cannot draw carets for this engine
  shows none (`canShowCarets` in `plugins/real-time-collaboration/src/editor/carets.ts`). Names and
  avatars still work.

#### Carets outside the blocks

The title, the excerpt and a field in the sidebar are not blocks. The
editor keeps no caret for them, so the plugin reads it from the page:
which element has focus, and where the browser's selection is in it.
While a person is outside the blocks, no caret of theirs is drawn in the
blocks.

**In one of the post's text fields**
([protocol.md](protocol.md#the-posts-text-fields)) the caret works as it
does in a paragraph. It names the field and a letter, and each receiver
moves it through the edits it holds. So it stays at its letter when
someone types in front of it:

```text
Bob's caret is behind "Hello" in the title "Hello world".
Alice types "Oh, " at the start.
Bob's caret is still behind "Hello", in his own editor and on Alice's
screen.
```

The same is true for the person's own caret. A browser puts the caret at
the end of a text field whose value was replaced, so the plugin puts it
back at its letter after it wrote someone else's change into the field.

What the others see depends on the element. In rich text, as the title
is, they see the person's caret and the text they selected. In an
`input` or a `textarea`, as the sidebar has them, they see the person's
avatar in front of the field's label and no caret: a browser does not
say where the letters of such a field are on the screen. The avatar is
enough to tell that someone is in the field. A field that shows no label
has the avatar on its top corner. Text typed by two people in it merges
all the same, and each person's own caret still stays at its letter.

```text
Bob types in the excerpt box.
Alice's sidebar shows Bob's avatar in front of the label "Excerpt".
Alice opens the excerpt box too: Bob's avatar is on the corner of the box.
```

The plugin has to know which element on the page shows which field.
There are three ways, tried in this order:

1. **Gutenberg's own element is registered** with a way to find it
   (`registerCaretArea` in
   `plugins/real-time-collaboration/src/editor/areas/index.ts`). The
   title is found this way. This needs a class or another handle that
   Gutenberg keeps (`plugins/real-time-collaboration/src/editor/gutenberg-contract.ts`).
2. **A plugin marks its own element** with the field it edits. The mark
   can be on the element or on a box around it, and it needs no script of
   this plugin:

   ```jsx
   <TextControl
       data-wp-rtc-field="meta.subtitle"
       value={ meta.subtitle }
       onChange={ ( subtitle ) => editPost( { meta: { subtitle } } ) }
   />
   ```

   A field that merges but is not marked shows nobody, and the person's
   own caret jumps to the end when someone else's change arrives.
3. **A field of the editor's settings panel is found by its label**
   (`plugins/real-time-collaboration/src/editor/areas/settings-panel.ts`).
   The Gutenberg this plugin ships with draws that panel from a list of
   the post's fields, with one component for every field and no class
   that names the field. Each field is a row, and a button opens a box
   to edit it. The row and the box both show the field's label, and the
   editor says which field has which label. This is how the excerpt is
   found, and it works for an empty field. A person in the box of any
   other field of the panel (the slug, the date) is shown on that
   field's row the same way.

An element that writes the post only when the person leaves it (the
excerpt box of some Gutenberg versions) does not show someone else's
change while the person is in it. The plugin remembers what the element
showed, and reads the person's change against that text when it arrives.
Nobody's letters are lost.

**Anywhere else**, the caret is an *area* caret: the area's name and an
offset on the sender's screen. The sender's tab sends it again when it
moves, and no receiver moves it. An area is a name and a way to find its
element:

```ts
registerCaretArea( {
	name: 'my-panel',
	find: () => document.querySelector( '.my-panel' ),
} );
```

An element of rich text shows the caret and the selected text. Any
other one, such as a panel, shows the person's avatar in front of its
label, or on its corner when it has none. A
tab that does not know an area, or does not show it, draws nothing. An
area can also say where to show people while its element is not on the
page (`findClosed`), for example on the button that opens it.

`tests/e2e/plugins/sidebar-text-fields.php` is a small plugin that shows
all of this: meta fields in the post's own settings panel and in a
sidebar of its own, three that merge and one that does not.

### Block presence, for a slow connection

Over plain polling every few seconds a caret would always show a spot
someone has left. The "Awareness interval" setting replaces carets with
block presence: once per interval each editor names the block its
selection is in (`wpRtcBlock`), sent only when it changes, and other
editors see Gutenberg's block outline and an avatar badge on that
block. The name travels with the sync transport's awareness state, so
it works on every connection. A name for a block the receiver does not
hold yet shows nothing until the block arrives. In this mode a tab
neither sends nor shows carets.

## What a host must provide

- **Polling:** nothing. The WebRTC link needs the browsers to reach a
  STUN server (a public Google one by default;
  `wp_rtc_advisory_ice_servers` replaces the list) and
  falls back to the timer when they cannot.
- **The sync daemon** (the `websocket` transport): one PHP CLI
  process per site. Run it separately from web and cron workers, behind
  TLS with WordPress cookies, Origin, and WebSocket upgrade headers passed. The proxy read timeout must
  exceed the <!-- const:IDLE_TIMEOUT_S -->45<!-- /const -->-second idle timeout.
  `GET /health` checks the loop. `GET /ready` returns 503 until the
  database check succeeds, when that check is stale, or after shutdown
  starts. Editing connection limits leave reserved slots for probes.
  The daemon checks the database every five seconds. Clients use polling
  when storage or the socket fails.

  `--max-lifetime=<seconds>` restarts the process after a random 90–100%
  of that interval. Zero disables the limit. A process manager must restart
  it. The daemon closes sockets without deleting stored work. With `pcntl`
  and PHP running under an init or supervisor, a five-second work deadline
  terminates a stuck process, including while waiting on storage. PHP
  shutdown hooks do not run. Production hosts must provide this setup and
  configure their database timeouts. Without `pcntl`, or when PHP is PID 1,
  the daemon logs a warning and the host must enforce timeouts externally.

  The daemon refreshes only its process-local cache before authentication
  and every ten seconds. It reloads users and roles, rechecks room
  permissions, and closes expired token connections. Browsers request a
  fresh token when reconnecting. A cache that cannot refresh local state
  must supply the host hook described in [protocol.md](protocol.md#daemon-host-hooks).
  A failed cache refresh stops the daemon.

  Limits: <!-- const:DEFAULT_MAX_CONNECTIONS -->512<!-- /const --> editing
  connections, <!-- const:DEFAULT_MAX_CONNECTIONS_PER_IP -->20<!-- /const -->
  per IP, <!-- const:MESSAGE_RATE_LIMIT -->200<!-- /const --> messages per
  socket per five seconds, and 8 MiB of queued output per connection.
  Slow readers are disconnected and recover through polling. Room locks
  use one immediate attempt; a busy room returns an error and the browser
  retries through polling. Browser reconnect delays vary randomly.

  Only one daemon per site is supported. Its room scan also finds edits
  from HTTP requests. Several daemons and cross-daemon notifications are
  deferred until deployment and load testing. No Redis service is required.
  Behind a proxy, set per-client limits at the proxy and adjust
  `wp_rtc_websocket_max_connections_per_ip` for the proxy address.
  The deployment plan is in [wpvip.md](wpvip.md).

## The sync daemon's metrics

Start the daemon with `--metrics-port=<port>`, and it answers
`GET /metrics` on that port in the Prometheus text format. The port is
separate from the WebSocket port. It asks for no login and serves
nothing else, so do not route it to the public. Without the option the
daemon opens no metrics port.

Every name starts with `wp_rtc_`. The `wp_rtc_metrics_prefix` filter
replaces that prefix. The WPVIP adapter sets `wpvip_rtc`, the prefix of
WPVIP's Node.js collaboration server. Where the two servers do the same
thing, the names, labels and histogram buckets below are that server's,
so one dashboard reads both. Every sample has the label
`server="wp-wss"`. The Node.js server's samples have no `server`
label, so a Prometheus query selects this daemon with
`server="wp-wss"` and the Node.js server with `server=""`. The numbers
start at zero when the process starts. The daemon reports nothing about its own process (CPU, memory,
start time); the host measures those.

| Metric | Type | What it counts |
| --- | --- | --- |
| `active_connections` | gauge | Open WebSockets. A tab holds one. |
| `active_collaborators` | gauge | Different users with an open WebSocket. |
| `active_room_connections` | gauge | Rooms being synced, counted once for each WebSocket that syncs them. |
| `peak_rooms_per_connection` | histogram | The most rooms one WebSocket synced at one time, recorded when it closes. |
| `connections_opened_total` | counter | WebSockets opened. |
| `connections_closed_total` | counter | WebSockets closed, by `code`. |
| `connection_duration_seconds` | histogram | How long each closed WebSocket was open. |
| `connection_failures_total` | counter | WebSockets the daemon refused to open, by `reason`. |
| `room_connections_closed_total` | counter | Rooms a WebSocket left or was refused, by `reason`. |
| `messages_total`, `message_bytes_total` | counter | Messages received from browsers, and their size. Messages sent are not counted. |
| `carets_total` | counter | Caret messages received, by `result`: `relayed` (passed on), `refused` (not the socket's room or client id), `invalid` (too large or malformed) or `rate_limited`. |
| `message_duration_seconds` | histogram | Time to handle one room's part of a received message, by `type`, `room_kind` and `is_collection`. |
| `loop_busy_seconds_total` | counter | Seconds the daemon spent working instead of waiting for a socket. |
| `loop_tick_duration_seconds` | histogram | Seconds of work in one pass of the daemon's loop. |
| `work_seconds_total` | counter | The busy seconds, by `task`. |
| `db_queries_total` | counter | Database queries the process has run, including those WordPress ran while it loaded. |

The label values come from fixed lists. Text that a browser sends never
becomes a label value.

- `code` is the WebSocket close code the daemon sent or the browser
  sent. 1005 is a close without a code. 1006 is a socket that ended
  without a close: a lost connection, a slow reader, or one silent for
  <!-- const:IDLE_TIMEOUT_S -->45<!-- /const --> seconds. 1008 is an
  ended session, a lost permission, or too many messages. 1013 is a
  database that stopped answering. A code that is not a standard one is
  `other`. The sockets closed when the daemon stops are not counted,
  because nothing reads the numbers after that.
- `reason` of a refused WebSocket: `missing_cookie` (often a proxy that
  does not pass cookies on), `invalid_cookie`, `origin_not_allowed`,
  `cannot_edit`, `connection_limit_exceeded`, `ip_limit_exceeded`,
  `not_ready`, `cache_refresh_failed` and `handshake_timeout`. Health
  checks and scrapes are not counted. Neither is a socket the daemon
  closes before it reads the request, which it does when it already
  holds its limit of WebSockets and
  <!-- const:HANDSHAKE_RESERVE -->16<!-- /const --> more sockets:
  the request can be a health check.
- `reason` of a room: `authorization_rejected` (the user may not sync
  the room), `client_unsubscribe` (the tab left the room) and
  `physical_connection_close` (the WebSocket closed with the room
  still synced).
- `type` is what one room's part of a message asked for: `subscribe`
  (the WebSocket's first request for the room, which reads the room
  from its first row), `update` (it carries edits), `awareness` (it
  carries only presence), `unsubscribe` (the tab leaves the room) and
  `other` (the daemon could not read it). The time includes sending
  the result to the room's other WebSockets.
- `room_kind` is `postType/post`, `postType/other`, `taxonomy/category`,
  `taxonomy/post_tag`, `taxonomy/other`, `root/comment`, `root/other`
  or `other`. `is_collection` is `true` for a room that is a list (no
  `:id` in its name). A room the user may not sync is `other`.
- `task` says where the daemon's time goes. Time inside two tasks at
  once counts for the inner one: sending a message's result to the
  other WebSockets is `broadcast`, not `message`.
  - `handshake`: answering a new socket, a health check or a scrape.
  - `message`: handling a received message.
  - `broadcast`: sending a room's new rows and presence to its
    WebSockets. It reads the room once for each WebSocket it sends to.
  - `room_scan`: the check, once a second, of every synced room for
    rows a web request stored.
  - `sweep`: every ten seconds, the cache refresh and the session,
    permission and presence check of every WebSocket.
  - `disconnect`: taking a closed WebSocket's presence out of its rooms.
  - `other`: the rest, such as accepting sockets, reading messages off
    the wire, keepalive pings and the database check.

The daemon does all its work on one loop, so the share of time it is
busy is its load: the growth of `loop_busy_seconds_total` in a second.
Near 1, the daemon has no time left and every WebSocket waits.
`loop_tick_duration_seconds` is how long they wait: no WebSocket is
served until a pass ends. `work_seconds_total` shows which load grew.
`room_scan` grows with the rooms open, `broadcast` with the editors in
a room, and `sweep` with the WebSockets open.

Three things these numbers cannot show. A daemon ended by its
five-second work deadline counts nothing: every number starts at zero
again. A tab the daemon served too slowly moves to polling, which
lowers the daemon's numbers and raises the web requests to
`/wp-rtc/v1/updates`. And the time from one editor's keystroke to
another editor's screen is measured in the browsers (`npm run bench`).

## A transport from another plugin

Another plugin can add a transport, with no change to this one. The
fixture `tests/e2e/plugins/outside-transport.php` does it, and
`tests/e2e/specs/http-only/collaboration-outside-transport.spec.ts`
runs two editors through it.

On the server:

- Register a `WP_RTC_Transport` on the `wp_rtc_transports` filter,
  which also passes the storage and the engine registry. This is the
  one hook the plugin needs. The object says the rest:
  - `get_slug` and `get_protocol_version` name the transport to the
    browser.
  - `register_routes` adds its REST routes. The routes of every
    registered transport are reachable, whichever one is active.
  - `get_label` and `get_description` name its entry in the
    "Transport" list on the settings screen.
  - `get_client_config` gives the browser the connection details.
    They arrive in `window._wpCollaborationTransportConfig`, under
    the slug.
- Select it. The settings screen lists the transport, shows it as the
  choice and keeps it through a save. It stores the slug in the
  `wp_rtc_transport` option, which takes lowercase letters, digits,
  hyphens and underscores. Code can select the transport too: the
  active transport is the answer to the `wp_collaboration_transport`
  filter, which the settings screen answers with the option. With
  nothing stored, the `WP_COLLABORATION_TRANSPORT` constant applies.
  A stored slug that is no longer registered reads as polling.
- To learn that a room has new rows, listen to `wp_rtc_room_changed`
  or compare `get_room_versions`
  ([storage.md](storage.md#the-version-counter-and-change-notices)).
- `WP_RTC_HTTP_Polling_Sync_Server` holds the permission check, the
  request check and the handling of a room's request
  (`check_permissions`, `validate_request`, `process_room_request`,
  `update_awareness`). A transport that takes the same request can
  extend the class and replace `get_slug`, `register_routes`,
  `get_label` and `get_description`. The class is the plugin's own and
  can change between releases.

In the browser:

- The plugin's script exports nothing. A transport comes in through
  the `sync.transports` filter of `wp.hooks`. The filter gets the list
  of registrations (`slug`, `protocolVersion`, `create`) and returns it
  with one more. The browser chooses once, when the editor loads its
  first record, so the script must add its filter before that. A
  script enqueued on `enqueue_block_editor_assets` does.
- `create()` returns the function that connects one room. That
  function gets `objectType`, `objectId` and the room's `session`, and
  returns `destroy`, `on` (for the `status` event) and, when it can
  retry, `retry`. The types are in
  `plugins/real-time-collaboration/src/registry/types.ts`, and what a
  transport and a session say to each other is in
  [room-state.md](room-state.md#what-a-transport-and-a-session-say-to-each-other).
- The transport does the rest itself: the request
  ([protocol.md](protocol.md#the-room-envelope)), the cursor, the limit
  on tabs, the retries, and the carets (the session's `getCaretToSend`,
  `onCaretWaiting` and `receiveCaret`, in
  `plugins/real-time-collaboration/src/transports/session-extensions.ts`).
- Nothing of polling, the advisory channel or the socket runs for a
  room the other transport holds. The plugin's own transports are in
  the list the filter gets, so the other transport can give a room to
  polling: it calls the `create()` of `http-polling` and connects the
  room with the result. The fixture does this for every room.

Three limits:

- The server announces one transport protocol version, the active
  transport's, and the browser compares it with every announced slug.
  The plugin's own transports are at version 1. A transport at another
  version loses them as a backup: a browser without its script
  connects no room, and the editor uses the post lock.
- A room given to polling stays there. The `destroy()` of the polling
  connection leaves the room. The WebSocket transport takes its rooms
  back with a hand-over that is not offered to other code.
- The sync daemon serves WebSocket connections only. Another plugin
  cannot add a stream to it.
