# BMLT root server Semantic API shapes (from bmlt-server source)

Read from bmlt-enabled/bmlt-server HEAD (src/app/), 2026-11-14. Router: Http/Controllers/Query/SwitcherController.php (SC). Source-read, not run — confirm envelope shapes against live fixtures.

## GetChanges (SC:580-600; Repositories/ChangeRepository.php)
- `start_date` Y-m-d, inclusive from 00:00 (`change_date >= `). Bad format → HTTP 422.
- `end_date` Y-m-d, rewritten to `Y-m-d 23:59:59`, inclusive.
- `meeting_id`: matches before_id OR after_id.
- `service_body_id`: one ID, expanded recursively to descendants; matched against the change's service_body_id_bigint.
- Only meeting changes; ordered `change_date DESC, id_bigint DESC`.
- Response: JSON array (verify no `data` wrapper against a live fixture).
- Record (MeetingChangeResource), **all strings**: `date_int` (unix ts), `date_string` ("g:i A, n/j/Y"), `change_type` (`comdef_change_type_new|_change|_delete`; `_rollback` legacy only), `change_id`, `meeting_id`, `meeting_name`, `user_id`, `user_name`, `service_body_id`, `service_body_name`, `meeting_exists` ("1"/"0"), `details`, `json_data`.
- `json_data`: `{before?, after?}` — key omitted when null (creation = after only, deletion = before only); `[]` when neither. Each side flat: `id_bigint, service_body_bigint, weekday_tinyint (1-7, 1=Sun), venue_type, start_time, lang_enum, duration_time, longitude, latitude, worldid_mixed, time_zone, published ("1"/"0")`, `formats` (array of keys, only if non-empty), then data fields by key. Protected fields → `********`. Unsaved fields absent.

## GetServerInfo (SC:602-633)
- `[{...}]` single-object array.
- `version` string, `versionInt` string, `changesPerMeeting` string ("0" = unlimited, "5" on the fixture server), `aggregator_mode_enabled` real bool (schema says string|bool — cast defensively: `in_array($v,[true,'1',1,'true'],true)`).

## GetSearchResults (SC:96-455)
- `meeting_ids[]` array or comma string; negatives exclude. `services[]` likewise; `recursive=1` expands descendants (only exact "1").
- `advanced_published`: default `1` = published only; `0` = all; other (e.g. -1) = unpublished only. No auth needed; protected fields still masked.
- `data_field_key` comma list filters keys; unknown keys ignored; none match → full response.
- Paging `page_size`/`page_num`; `sort_keys`.
- Shape changers: `get_formats_only`, `get_used_formats` (object, not array), tsml format, aggregator mode (needs an include filter else `[]`; adds root_server_id/source_id).
- Keys (all strings, '' when empty): `id_bigint, worldid_mixed, shared_group_id_bigint, service_body_bigint, service_body_name, weekday_tinyint (1-7, 1=Sun), venue_type, start_time (HH:MM:SS), duration_time, time_zone, formats, lang_enum, longitude, latitude, email_contact, published, root_server_uri, format_shared_id_list`, then data fields (`meeting_name`, `location_municipality`, `virtual_meeting_link`, …).

## GetServiceBodies (SC:508-551; ServiceBodyResource)
- Params `services[]`, `recursive=1`, `parents=1`.
- Fields (strings): `id, parent_id, name, description, type, url, helpline, world_id, meeting_update_url` (+contact_email optional, root_server_id in aggregator).
- **Root body's `parent_id` is `""`, not "0"** (cast happens before `??`). Treat "" and "0" as no parent.
- Types (Models/ServiceBody.php): GR, CO, GS, LS, AS, MA, RS, ZF, WS.

## Pruning (MeetingRepository::saveChange, from line 838)
- Skips identical before/after (no empty records).
- After insert, if `changeDepthForMeetings` int > 0: keep newest N rows by `id_bigint` where before_id = M OR after_id = M; delete the rest. Applies immediately, includes new/delete rows. Ranked by change id, not date.
- user_id null outside authenticated request.
