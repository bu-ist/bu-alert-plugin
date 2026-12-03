# Relaying alerts to every cluster

Everbridge, BU's emergency notification system, posts campus alerts to one place: BU's on-prem
WordPress install. The alert is stored in that install's database, and sites on the affected networks
show a banner. Each ECS cluster has a separate database, so without a copy of the alert, a www.bu.edu
site that moves to a cluster loses the banner it would have shown on-prem.

**The goal: every cluster shows the same alerts as the install Everbridge posts to,** without changing
where Everbridge posts.

**The shape is hub and spoke.** The install that Everbridge posts to is the **hub**, and each cluster is a
**spoke**. The hub relays its alerts to every spoke in two ways:
- **A push, when the hub's alerts change.** When an alert starts, changes or ends, the hub sends every
  spoke its **state**: a signed snapshot of all its current alerts.
- **A scheduled check.** Each spoke also runs `wp alert sync` on a schedule, which reads the hub's state,
  so it repairs a missed push without waiting for another alert.

In each case the spoke verifies the state, and makes its stored alerts match the hub's for the
domains it hosts. Any install with no relay key is unaffected, and handles alerts as before. The
settings are under [Setting it up](#setting-it-up).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/hub-and-spoke-dark.svg">
  <img alt="Diagram of Everbridge, the hub and a spoke: a push lane, a poll lane, each install's alert state, and the shared token and key pair." src="images/hub-and-spoke.svg">
</picture>

In the diagram, arrows point from the side that opens the connection.

## How a change reaches a cluster

### 1. The hub's alerts change

**Every way bu-alert changes an alert on the hub leads to a push.** On the hub, alerts are stored in two
network options, `bu-active-alert` and `bu-active-announcement`, at most one of each per network. Each
of these writes them through WordPress's option functions:
- Everbridge's posting, at `POST /wp-json/bu-alert/v1/start/`, and the `stop` endpoint
- `wp alert start-manual` and `wp alert stop-all`
- `wp alert expire`, which on-prem's cron runs every minute

WordPress fires an action whenever a network option is added, updated or deleted. On the hub,
`queue_push()` is hooked to those actions:
- **A change to either alert option queues a push.** Any other option is ignored.
- **A request pushes once, as it ends,** however many alerts it changed. A posting that names two
  domains changes two networks, and sends one push. `queue_push()` adds `push_and_log()` to WordPress's
  `shutdown` action, and adding the same callback again changes nothing.
- **A write that skips WordPress's option functions isn't pushed,** such as `wp network meta` or SQL.
  The spokes catch up at their next sync.

### 2. The hub builds its state, and signs it

**Every push carries the hub's whole alert state, not the change.** `build_state()` reads every stored
alert and announcement, and arranges them by network domain. In this example, one Everbridge posting
started the same alert on www.bu.edu and www.bumc.bu.edu. The alert is stored separately for each
domain, following WordPress's network-specific storage.

```json
{
  "v": 1,
  "issued_at": 1764000000.1234,
  "alerts": {
    "www.bu.edu": {
      "bu-active-alert": { "msg": "…", "started_on": 1764000000, "incident_id": 4400123456789 }
    },
    "www.bumc.bu.edu": {
      "bu-active-alert": { "msg": "…", "started_on": 1764000000, "incident_id": 4400123456789 }
    }
  }
}
```

- **Domains, not network IDs,** because each install numbers its networks differently.
- **The values are the hub's, as stored:** the message, the start time and the incident ID.
- **`issued_at` is the hub's clock,** in seconds, when the state was read.

**`sign_state()` signs the JSON with the hub's secret key.** It returns an envelope with two fields:
- `payload`: the JSON, as a string.
- `signature`: an Ed25519 signature of that string, in base64.

The signature covers the exact bytes sent, so a spoke checks those bytes as they are and never has to
rebuild the JSON. The signing uses PHP's sodium functions. WordPress has bundled a pure-PHP version of
them since 5.2, so they work whether or not the PHP extension is installed.

### 3. The hub pushes to every spoke at once

At shutdown, `push_and_log()` calls `push_state()`, and logs one line for each spoke's answer.
The hub reaches each spoke at its **anchor**: the cluster's own hostname, rather than a public site
domain like www.bu.edu that routing can send elsewhere. `push_state()` sends the envelope as JSON to
`https://<anchor>/wp-json/bu-alert/v1/relay` for each anchor in `BU_ALERT_SPOKES`:
- **All spokes are called at once.**
- **The push has 5 seconds in all,** `PUSH_TIMEOUT`.
- **A spoke that may answer a second time gets one retry,** if at least a second is left: one that
  couldn't be reached, or that answered with a 5xx, such as a 502 during a deploy.
- **A redirect is reported, not followed,** because following it would turn the POST into a GET.
- **A spoke counts as updated only if its answer says so.** A 200 that's a login page is a failure.

Whoever made the request that changed the alert waits for the push. A command such as `wp alert expire`
ends after it. So does Everbridge's posting, because BU runs mod_php, where a response can't be finished
early.

### 4. A spoke checks the state, and applies it

A spoke does the same thing with a state whether the hub pushed it or the spoke fetched it during its
[scheduled check](#the-scheduled-check).

**The signature is the check.** `POST /wp-json/bu-alert/v1/relay` is registered only on a spoke, and is
open to any caller. `verify_envelope()` rejects a state unless:
- the hub signed it, checked with `BU_ALERT_HUB_PUBLIC_KEY`
- it was issued in the last 5 minutes, and no more than a minute ahead, by the spoke's clock
- it's no older than the last state the spoke applied

A rejected state changes nothing. For a push, the spoke answers 403, or 409 when it already has a newer
state.

**`apply_state()` then makes the spoke's alerts match the hub's, for the domains the spoke hosts.** It
stores the hub's alerts as they are, skips any domain it doesn't host, and deletes any alert the hub
doesn't have, including one started by hand on the spoke. It empties the object cache only if something
changed. The push arrives at the cluster's anchor, but which networks change depends only on the
domains in the state.

### How an alert ends on a cluster

**Alerts end on the hub, and the spokes copy the removal.** A spoke has no Everbridge credentials and
no expiry task. On the hub, `wp alert expire` deletes an alert whose incident has closed, which queues a
push like any other change.

In step 2's example, when the incident closes, the hub clears both entries, and its next state has no
alerts. A spoke that missed that push removes the old alert on its next successful sync.

## The scheduled check

**Pushes bring the change in seconds. The scheduled check repairs anything a push missed.**

**A scheduled task on each spoke runs `wp alert sync` regularly.** Each time, the sync:
- **Reads `BU_ALERT_HUB_STATE_URL`,** the hub's `GET /wp-json/bu-alert/v1/state`, with a
  cache-busting query string and a 10-second limit (`SYNC_TIMEOUT`).
  - That endpoint is registered only on the hub, and serves the same kind of signed envelope a push
    carries, with `Cache-Control: no-store`.
  - It's open to anyone. The state holds what the banner shows, plus each alert's start time and
    Everbridge incident ID.
- **Checks and applies the state exactly as a push is checked and applied.**
- **Logs one line,** which is also the heartbeat. A cluster whose sync lines stop needs a look: its
  scheduled task isn't running, or the sync can't run, for example because the spoke's settings are
  missing.
- **Keeps the spoke's alerts when the hub can't be reached, or its state is rejected.**

## Setting it up

**Four constants set up the relay: two make an install the hub, and two make it a spoke.** On-prem,
each comes from `bu-wordpress.ini`, converted to a constant in bu-wordpress-core-additions'
`wp-config.php`, as `BU_ALERT_API_TOKEN` is. On a cluster, each goes in the cluster's
`WORDPRESS_CONFIG_EXTRA` secret, in bu-wp-ecs.

| Constant | Set on | Value |
|---|---|---|
| `BU_ALERT_HUB_SECRET_KEY` | the hub | The secret key from `wp alert keygen`. Setting it makes the install the hub. |
| `BU_ALERT_SPOKES` | the hub | Each spoke's anchor, comma-separated: the cluster's own hostname, rather than a site's domain such as www.bu.edu. |
| `BU_ALERT_HUB_PUBLIC_KEY` | each spoke | The public key from `wp alert keygen`. Setting it, without the secret key, makes the install a spoke. |
| `BU_ALERT_HUB_STATE_URL` | each spoke | A URL that reaches the hub's `/wp-json/bu-alert/v1/state`, such as `https://www.bu.edu/wp-json/bu-alert/v1/state` while www.bu.edu's root site is on the hub. |

The hub also keeps `BU_ALERT_API_TOKEN`, the Everbridge values, and its expiry cron task. A spoke needs
none of them.

**`wp alert keygen` makes the key pair.** It prints the secret key, so run it where the output isn't
logged. Each environment, such as TEST and PROD, gets its own pair.

To add a spoke:
1. Set its two constants.
2. Have a scheduled task run `wp alert sync` on it.
3. Add its anchor to the hub's `BU_ALERT_SPOKES`.
4. On the hub, run `wp alert spokes`, and check that the new spoke answers `status=applied`.

## What shows up in the logs

**Every push and every sync leaves a log line, so a change can be followed from the hub to each
cluster.** Each line starts with a fixed prefix, and has a `status=`:

| Line | Written by | Statuses |
|---|---|---|
| `bu-alert-push spoke=<anchor> status=… attempts=N` | The hub, after a change, one line per spoke | `applied changes=N`, `superseded`, `failed` |
| `bu-alert-relay status=…` | A spoke, for each push it receives | `applied changes=N`, `superseded`, `rejected` |
| `bu-alert-sync status=…` | `wp alert sync`, on a spoke | `in_sync changes=0`, `corrected changes=N`, `superseded`, `hub_unreachable`, `rejected` |

Where each line lands:
- **Push lines go to the hub's PHP error log.** For Everbridge's posting, that's the web server's. For a
  command, such as `wp alert expire` from cron, it's command-line PHP's. If that isn't set, PHP writes
  to stderr, so under cron the line goes wherever cron sends the command's output.
- **`wp alert spokes` prints its push lines to the terminal only.**
- **Relay lines go to the spoke's PHP error log.** A cluster's PHP writes it to stderr, which reaches
  CloudWatch.
- **Sync lines go to the scheduled task's output,** which on a cluster reaches CloudWatch.

What the statuses mean:
- **`applied` or `corrected`:** the spoke now matches the hub. `in_sync`: it already did.
- **`superseded`:** the spoke already had a newer state, from a push or sync that crossed this one. Once
  in a while, that's harmless. If every sync logs it, something in front of the hub is caching its
  state, and a missed push isn't repaired until that copy expires.
- **`failed`, on the hub:** a spoke didn't take the push. The `reason=` is `no_response`, with the error
  as `detail=`, or `http_` and the status code. A rejection adds the spoke's reason as `code=`. The
  exception is `reason=bu_alert_bad_key` with `attempts=0`: the hub's own `BU_ALERT_HUB_SECRET_KEY` is
  malformed, so nothing was sent.
- **`hub_unreachable`:** the spoke couldn't read the hub's state. The `reason=` is WordPress's HTTP
  error, with its message as `detail=`, or `http_` and the status code.
- **`rejected`:** the spoke refused the state. The `reason=` is one of these:

| Reason | Meaning |
|---|---|
| `bu_alert_bad_signature` | The signature isn't the hub's. Usually the hub's and spoke's keys aren't a pair. |
| `bu_alert_bad_key` | `BU_ALERT_HUB_PUBLIC_KEY` isn't an Ed25519 public key in base64. |
| `bu_alert_stale` | The state was issued more than 5 minutes ago, by the spoke's clock. If every sync logs it, the spoke's clock is off, or something in front of the hub is caching its state. |
| `bu_alert_future` | The state was issued more than a minute in the future, by the spoke's clock. |
| `bu_alert_malformed` | What arrived isn't a signed state, such as an error page. |

A failed push shows in the hub's log. On the cluster, the sign is that its next sync logs `corrected`.

## If the hub is down

A spoke keeps the alerts it has while it can't reach the hub. **Use this fallback only while the hub is
down.** If the hub is up, start the alert there, and the push takes it to every cluster. An alert started
on a cluster that can reach the hub is gone at its next check.

To start or stop an alert on a cluster directly, run the usual commands there, for example through ECS
Exec:

```bash
wp alert start-manual --url=<a site on the alert's network> "<message body>"
wp alert stop-all
```

`start-manual` puts the alert on the network of the site that `--url` names, so name a site the cluster
hosts on that network.

As soon as the hub is back, make the same change on the hub. The hub is authoritative: the cluster's
next check, minutes later, takes the hub's alerts again, and drops any alert the hub doesn't have.

## Why it's built this way

### The hub is authoritative

Everbridge keeps posting to one URL, with one token, and only the hub talks to Everbridge. The clusters
hold no Everbridge credentials and run no expiry task. A new cluster needs its anchor in the hub's list,
two settings, and a scheduled task to run the sync. The list is fixed in the hub's settings: spokes that
registered themselves would have to prove who they are to the hub, which reverses the trust. On an
emergency path, a fixed list is simpler to check.

The hub decides which alerts belong on each domain, so a spoke never has to tell a missed update from a
local edit. It replaces either with the hub's state. The cost is that cluster sites depend on the hub
being up when an alert is posted, as on-prem sites already do. And because the hub is authoritative, a
change made on a cluster while the hub is down has to be made again on the hub. See
[If the hub is down](#if-the-hub-is-down).

### A spoke gets the whole state, signed

A push that said only “stop this alert” would leave the banner up on a spoke that missed it. The whole
state tells a spoke what belongs on its networks, whatever it missed before. The spoke stores the hub's
values exactly, rather than starting each alert again with a new start time, so a check that finds
nothing new changes nothing, and doesn't empty the cluster's object cache.

The hub signs the state, rather than sending `BU_ALERT_API_TOKEN` as Everbridge does, because anyone
holding the token can start any alert, and every spoke would hold it. With a signature, only the hub
holds a secret. Spokes hold the public key, which can check a signature but can't make one, so settings
leaked from a spoke can't forge an alert, and adding a spoke shares no secret. The signature travels in
the JSON body, because the clusters accept requests only through CloudFront, which passes custom headers
only when it's configured to.

A signature proves the hub issued a state, not that it's the latest, so a spoke also rejects one more
than 5 minutes old, or older than the last one it applied. That leaves a short window: a spoke that
missed the newest state can still accept an older copy, and two deliveries that overlap can finish in
the wrong order. The next check repairs either.

A spoke writes only the two alert options, so even a leaked secret key could change nothing but alerts.
But an alert is shown unescaped, so that's still any HTML at the top of every page on every spoke. Guard
the secret key as closely as `BU_ALERT_API_TOKEN`.

### A push for speed, a scheduled check for repair

Pushes alone would leave a missed push missed until the next change. Checks alone would bring alerts to
cluster sites minutes after www.bu.edu, rather than seconds. Together, a change arrives in seconds, and a
missed one is repaired at the next check, whose log line also shows that the spoke can reach the hub.

The request that changed the alert waits for the push, so the push, retry included, is capped at 5
seconds. A healthy push takes well under a second, and alerts are rare, so few requests ever wait long.
The plugin calls the HTTP library under WordPress's `wp_remote_post()` directly, so every spoke is
called at once, and a slow one doesn't hold up the rest.

### Calling the spokes, rather than AWS messaging

SNS could carry the state. The hub would publish once, so Everbridge's request would wait for one call
rather than for every spoke, and SNS would retry a failed delivery.

It wouldn't remove the signature, though. SNS posting to each anchor reaches the same open endpoint. A
queue per cluster could rely on AWS permissions instead, but then a leaked AWS key could forge an alert,
the scheduled check would still need the signature, and each cluster would need something to read the
queue, which WordPress doesn't run. Either way, the hub would need a long-lived AWS key. And since each
message carries the whole state, and the check repairs a missed one, SNS's retries add little.

If the hub moves onto a cluster, its task role gives it AWS access without a stored key. SNS posting to
each anchor could then replace the push, and leave the rest as it is.

## References

- [The README](../README.md): every `wp alert` command, and the REST API.
- `src/relay.php`: the roles, the state and its signature, the push, and checking and applying a state.
- `bu-alerts.php`: loads the relay on every install.
- `src/bu-alert-endpoint.php`: `GET /state` and `POST /relay`.
- `src/alert-wp-cli.php`: `wp alert sync`, `wp alert spokes` and `wp alert keygen`.
- bu-wordpress-core-additions `wp-config.php`: where on-prem's settings become constants.
- [The bu-alert wiki](https://github.com/bu-ist/bu-alert-plugin/wiki): the emergency command recipes, and
  Everbridge's posting format.
