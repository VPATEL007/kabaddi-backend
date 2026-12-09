# Mobile App: Real-time Match Events

The backend pushes a `match.updated` event over WebSocket every time a match changes.
The socket uses the **Pusher protocol**, so use any Pusher client:
`pusher_channels_flutter` (Flutter), `pusher-websocket-react-native` (React Native),
`pusher-websocket-swift` (iOS) or `pusher-websocket-java` (Android).

## 1. Get the socket settings

`GET /api/realtime/config` (Bearer token)

```json
{
  "success": true,
  "data": {
    "enabled": true,
    "driver": "pusher",
    "connection": { "key": "xxxx", "cluster": "ap2", "host": null, "port": 443, "scheme": "https" },
    "event": "match.updated",
    "channels": { "match": "match.{match_id}", "list": "matches" }
  }
}
```

- `enabled: false` means real-time is off on this server. Keep using pull-to-refresh / polling.
- `host: null` means hosted Pusher: connect with `key` + `cluster`.
- A `host` value means self-hosted Reverb: connect to `host:port` (wss when `scheme` is https), with the `key`.

## 2. Subscribe

Both channels are **public**, so no channel auth is needed.

| Screen | Channel | Event |
| --- | --- | --- |
| Match detail / live score | `match.{match_id}` e.g. `match.42` | `match.updated` |
| Match list / home (live cards) | `matches` (receives updates for every match) | `match.updated` |

Unsubscribe when the screen closes.

## 3. Event payload

The `/api/realtime/match/{id}` endpoint returns the same shape inside `data`.

```json
{
  "event": "raid.completed",
  "match_id": 42,
  "tournament_id": 3,
  "status": "first_half",
  "status_label": "1st Half",
  "is_live": true,
  "current_half": 1,
  "team_a": { "id": 7, "name": "Tigers", "logo": "https://.../storage/images/TeamLogos/a.png", "score": 12 },
  "team_b": { "id": 9, "name": "Lions", "logo": null, "score": 9 },
  "winner_team_id": null,
  "last_raid": {
    "id": 311, "raid_number": 18, "half": 1, "raid_team_id": 7, "raider_id": 55,
    "outcome": "successful", "bonus_point": false, "super_raid": false,
    "super_tackle": false, "all_out": false, "is_do_or_die": false
  },
  "sent_at": "2026-12-09T10:15:30+00:00"
}
```

`event` values:

| event | When |
| --- | --- |
| `match.started` | Match moved out of upcoming |
| `match.status` | Status changed (half time, timeout, 2nd half…) |
| `match.ended` | Match completed (`winner_team_id` is set, null = draw) |
| `raid.completed` | Raid saved |
| `raid.skipped` | Raid skipped |
| `match.corrected` | Raid / event edited, deleted or undone: **re-fetch everything** |
| `card.issued` | Card given |
| `substitution` | Substitution made |
| `technical.point` | Technical point given |
| `lineup.updated` | Playing 7 / lineup changed |

## 4. Recommended app flow

1. Open the screen: load data over REST as today (`/api/match/{id}`, `/api/matches/{id}/scoreboard` …).
2. Subscribe to `match.{id}`.
3. On `match.updated`: update the score header from the payload right away. Then, if the screen shows
   detail (scoreboard, play-by-play, player stats), re-fetch that endpoint in the background.
4. On socket reconnect: call `GET /api/realtime/match/{id}` (or the REST screens) to catch up on
   anything missed while offline.

Several changes saved in one request arrive as one event. The payload is kept small on purpose
(10 KB socket limit), so the full scoreboard is not in the event.

## Flutter example

```dart
final pusher = PusherChannelsFlutter.getInstance();
await pusher.init(apiKey: cfg['key'], cluster: cfg['cluster']);
await pusher.subscribe(
  channelName: 'match.$matchId',
  onEvent: (event) {
    if (event.eventName != 'match.updated') return;
    final data = jsonDecode(event.data);
    // update score UI from data['team_a']['score'], data['team_b']['score'] ...
  },
);
await pusher.connect();
```

## Server setup

`.env` on the server, either:

```
# Hosted Pusher Channels (works on shared hosting)
BROADCAST_CONNECTION=pusher
PUSHER_APP_ID=...
PUSHER_APP_KEY=...
PUSHER_APP_SECRET=...
PUSHER_APP_CLUSTER=ap2
```

or `BROADCAST_CONNECTION=reverb` with the `REVERB_*` values (needs a server that can run `php artisan reverb:start`).
Then run `php artisan config:clear`. No migration is needed.
