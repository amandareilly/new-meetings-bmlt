=== New Meetings BMLT ===

Contributors: talknerdy2mee
Plugin URI: https://wordpress.org/plugins/new-meetings-bmlt/
Tags: bmlt, basic meeting list toolbox, new meetings, narcotics anonymous, na
Requires at least: 6.5
Requires PHP: 8.0
Tested up to: 7.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Lists the meetings that were first published in the last N days, from the public BMLT Semantic API, with the new_meetings shortcode.

== Description ==

New Meetings BMLT lists meetings whose first publish date falls within the last N days (30 by default) for the service bodies you choose. Use it in a widget as a short "newest meetings" list, or on a page as the full list in crouton's table.

A meeting counts as new once, when it is first published. A meeting that is unpublished and published again does not count as new again, unless it stayed unpublished longer than the dormancy period (12 months by default).

The plugin reads GetServerInfo, GetServiceBodies, GetChanges and GetSearchResults from the root server you enter, and sends no personal data. It uses the public Semantic API only: no login, no API key. Results are cached (60 minutes by default) and a failed request never breaks your page: the last good list is shown instead.

Root servers that run as an aggregator keep no change log, so they cannot list new meetings. The plugin says so in the admin.

SHORTCODE
Basic: [new_meetings]
Attributes: root_server, services, service_body, recursive, days, dormancy, limit, display, show_area, empty_text, more_link, badge_text

-- Shortcode parameters can be combined. Anything you leave out comes from Meeting Lists, New Meetings.

== Usage ==

Set the root server and service bodies once under Meeting Lists, New Meetings. Then add [new_meetings] to a page, post or widget (a Shortcode block). In a shortcode, root_server and services override the settings. Keep the shortcode on one line: a shortcode split over several lines gets the built-in list instead of crouton.

Ex. [new_meetings root_server="https://www.domain.org/main_server" services="12"]

**root_server** The BMLT root server URL, written with http:// or https://. Default: the root server in Settings.
Ex. [new_meetings root_server="https://www.domain.org/main_server" services="12"]

**services** One or more service body IDs, separated by commas. Default: the service bodies in Settings. **service_body** is accepted as another name for services (the name crouton uses); if both are given, services wins.
Ex. [new_meetings services="12,34"]

**recursive** Include meetings of the areas under the service bodies. Use 1 or 0. Default: 1 (on, or the Settings value).
Ex. [new_meetings services="12" recursive="0"]

**days** How many days after its first publish a meeting stays new. 1 to 365. Default: 30 (or the Settings value).
Ex. [new_meetings services="12" days="14"]

**dormancy** Months a meeting must stay unpublished before publishing it again makes it new again. 1 to 60. Default: 12 (or the Settings value).
Ex. [new_meetings services="12" dormancy="6"]

**limit** The most meetings shown in the compact list, newest first. 0 shows all. 0 to 100. Default: 5 (or the Settings value). It has no effect with display="full".
Ex. [new_meetings services="12" limit="3"]

**display** compact (default) is a short list with a "See all new meetings" link. full is the whole list. With crouton active, full is crouton's meeting table; without crouton, full is the same built-in list with no limit.
Ex. [new_meetings services="12" display="full"]

**show_area** Show the area (service body) name on each meeting. auto (default) shows it only when the list can include meetings of child bodies; 1 always shows it; 0 never does.
Ex. [new_meetings services="12" show_area="1"]

**empty_text** The text shown when there are no new meetings. Default: "No new meetings in the last N days" (or the Settings value). {days} in the text becomes the number of days.
Ex. [new_meetings services="12" empty_text="No meetings have started in the last {days} days."]

**more_link** The address the "See all new meetings" link points to. Default: the New meetings page chosen in Settings. Without either, the link is not shown. Only http(s) and site-relative addresses are accepted.
Ex. [new_meetings services="12" more_link="/new-meetings/"]

**badge_text** The word shown on each meeting, up to 30 characters. Default: "New" (or the Settings value).
Ex. [new_meetings services="12" badge_text="Just added"]

**popup** Clicking a meeting in the list opens a popup with its details instead of following its link. Use 1 or 0. Default: 0 (off, or the Settings value). See Meeting popup below.
Ex. [new_meetings services="12" popup="1"]

**combine** Show the same meeting on different days as one meeting. Use 1 or 0. Default: 1 (on, or the Settings value). See Repeated meetings below.
Ex. [new_meetings services="12" combine="0"]

**Crouton attributes** With display="full" and crouton active, any other attribute is passed on to crouton, for example view_by, has_areas, or show_map. The attributes root_server, services, custom_query and anything starting with service_body are set by this plugin and cannot be overridden.
Ex. [new_meetings services="12" display="full" view_by="city" has_areas="1"]

== Crouton ==

The full list uses the crouton plugin (https://wordpress.org/plugins/crouton/) when it is installed and active. The plugin was tested with crouton 4.3.6. Crouton is optional: without it, display="full" shows the built-in list.

Put the shortcode in the post content of a page: the page then shows crouton's table with exactly the new meetings. Clicking a meeting opens crouton's meeting details, always for the meeting that was clicked. When there are no new meetings, the empty text is shown above crouton's regular meeting finder, for the service bodies the root server has (or, if it has none of them, for the service bodies in crouton's own settings). Widgets use the compact list; their meeting links open the meeting's details on the page set as crouton's meeting details page, or else on the New meetings page you chose in the settings (a link is added with ?meeting-id=). Without crouton, the compact list has no meeting links.

The crouton page works only inside page or post content. If your page builder does not run the normal content filter, or a crouton shortcode comes before ours on the page, you get the built-in list instead. Nothing breaks.

== Repeated meetings ==

Some service bodies enter a daily meeting seven times, once for each day. The list shows such a meeting once, with "Daily", "Monday to Friday" or the names of its days. Meetings are combined when the service body, name, start time, length, venue type, place, online link and phone number are the same, and they were first published within a week of each other. Capital letters and extra spaces don't matter. Comments and location notes that differ show in the popup with their day. Formats may also differ. The limit counts a combined meeting as one. Crouton's own table (display="full" with crouton active) still shows one row for each day.

To show every entry, turn off Repeated meetings under Meeting Lists, New Meetings, or use combine="0".

== Meeting popup ==

Turn on Meeting popup under Meeting Lists, New Meetings (or use popup="1" on one shortcode), and clicking a meeting name in the list opens a card with the meeting's day and time, address and location notes, a Get directions button, the online meeting link and phone number, and comments. When crouton is active the card also links to crouton's full details page. The popup needs no crouton and works in any theme and in widget areas. Escape, the close button or a click outside the card closes it. A click with Ctrl or Cmd held still opens the details page in a new tab.

The popup's colors are CSS variables, so the Custom CSS setting can match your theme, for example:

`.nm-popup-root { --nm-popup-accent: #7a1f5c; --nm-popup-badge-bg: rgba(122, 31, 92, 0.1); }`

Variables: --nm-popup-bg, --nm-popup-text, --nm-popup-muted, --nm-popup-rule, --nm-popup-accent, --nm-popup-accent-text, --nm-popup-badge-bg and --nm-popup-radius.

== Compact template ==

Under Meeting Lists, New Meetings, Compact template, you can change the HTML of each meeting in the compact list. Leave it blank for the built-in layout. Each meeting is already wrapped in its own `<li class="new-meetings-item">`, so don't start the template with `<li>`. Write a token in double braces, for example:

`<strong>{{meeting_name}}</strong>: {{weekday}} {{start_time}} in {{location_municipality}} {{new_since_text}}`

Tokens:

* {{meeting_name}} the meeting name
* {{weekday}} the weekday name, or the days of a combined meeting, such as "Daily"
* {{start_time}} the start time, in your site's time format
* {{location_municipality}} the city
* {{place}} the city, or "Virtual" for a virtual meeting
* {{area}} the area (service body) name; empty when show_area resolves to off
* {{new_since}} the date the meeting was first published, such as "Nov 9"
* {{new_since_text}} the same as text, such as "New since Nov 9"
* {{badge_text}} the badge word
* {{details_url}} the address of the meeting's details
* any BMLT field name, such as {{location_text}} or {{formats}}. Fields named *_link or *_url are written as addresses; all other fields are written as plain text.

Unknown tokens are left empty. A token inside href or src is filled with a safe address. The result is filtered like post content, so scripts and unsafe markup are removed.

With the meeting popup on, give any element in the template data-nm-meeting="{{id_bigint}}" and clicking it opens that meeting's popup, for example `<a href="{{details_url}}" data-nm-meeting="{{id_bigint}}">{{meeting_name}}</a>`.

CSS hooks (also usable in the Custom CSS setting): .new-meetings (the wrapper, plus .new-meetings-compact or .new-meetings-full), .new-meetings-item, .new-meetings-name, .new-meetings-when, .new-meetings-where, .new-meetings-area, .new-meetings-since and .new-meetings-more.

== Frequently Asked Questions ==

= What counts as a new meeting? =

A meeting whose first publish date is within the last N days (the days setting). Meetings that were deleted are not listed. A meeting that is unpublished and then published again is not new, unless it was unpublished longer than the dormancy period.

= My list is empty, but I know there are new meetings. =

Open Meeting Lists, New Meetings and check the status panel. Check the root server address (it ends in /main_server/) and the service body. Press "Refresh now". If the root server is an aggregator, no list is possible, because aggregators keep no change log. An administrator who views a page with the shortcode also sees a hint when a service body is not on the root server.

= How fresh is the list? =

The list is cached for the cache duration in Settings (60 minutes by default). "Refresh now" recomputes it at once. If the root server cannot be reached, the plugin shows the last good list and waits 10 minutes before it tries again.

= Does it need crouton? =

No. Crouton is only needed to show the full list as crouton's table. Without it you get the built-in list.

= Does it send any data about my visitors? =

No. Requests go from your web server to the root server you entered, and carry no information about your visitors. The plugin adds no cookies and loads nothing from third parties.

= What does it store? =

Two options and cached results in transients, all with the new_meetings_ prefix. Deleting the plugin removes all of them, on every site of a multisite network.

= Why does a very old meeting sometimes show as new? =

The BMLT server keeps only the most recent changes of each meeting (5 by default). When a meeting's history has been cut off, the plugin dates it from the changes it still has, and only if the meeting is newer than the oldest change it has seen. This is rare and the date may be a little late.

= Where do I report a problem? =

https://github.com/amandareilly/new-meetings-bmlt/issues

== Installation ==

This section describes how to install the plugin and get it working.

1. Download and install the plugin from the WordPress dashboard. You can also upload the entire New Meetings BMLT plugin folder to the /wp-content/plugins/ directory.
2. Activate the plugin through the Plugins menu in WordPress.
3. Go to Meeting Lists, New Meetings. Enter your root server and choose your service body, then save. Press "Refresh now".
4. Add the [new_meetings] shortcode to a page, post or widget. For a page with the full list, add [new_meetings display="full"] and install the crouton plugin.
5. At a minimum a root server and a service body are needed, in Settings or as the root_server and services attributes.

== Screenshots ==

1. The New Meetings settings page, with the status panel.
2. The compact list, the same layout a widget shows, on a page with its "See all new meetings" link.
3. The full list on a page, in crouton's table.
4. The empty state: the notice above crouton's meeting finder.

== Credits ==

Select2 4.0.13 (https://select2.org/), MIT License, Copyright (c) 2012-2017 Kevin Brown, Igor Vaynberg, and Select2 contributors. It runs the service body picker in the admin. The licence is in js/select2-LICENSE.md.

== MORE INFORMATION ==

<a href="https://github.com/amandareilly/new-meetings-bmlt" target="_blank">https://github.com/amandareilly/new-meetings-bmlt</a>

== Changelog ==

= 1.0.0 =
* Initial release.
* The new_meetings shortcode lists meetings first published in the last N days, from the public BMLT Semantic API.
* Compact list for widgets with a "See all" link, and a full list that uses crouton's table when crouton is active.
* Settings page with a service body picker, a status panel and a Refresh now button.
* Custom compact template, custom CSS, badge text and empty text ({days} in the empty text becomes the number of days).
* Optional meeting popup: clicking a meeting in the list shows its time, address, directions and online link, with or without crouton.
* One meeting entered once for each day shows as one meeting, with "Daily" or its days.
