# Task - Article Link Checker

A Joomla scheduled task that checks the **A, B and C links** (Images and Links tab) of published articles and sends a **private message** when a link breaks, redirects or recovers.

It was developed for [TemplateJoomla](https://templatejoomla.com), where each template listing points to a demo and a product page that can disappear without warning.

## Features

- Checks links in batches, so even large websites stay within the time limits of a scheduled task.
- Detects errors (no response, 4xx and 5xx codes) and redirects, including products removed and redirected to the homepage.
- Avoids false alarms: an alert is sent only after several consecutive checks with the same result, and HTTP codes returned by anti-bot protections (401, 403, 429 by default) can be tolerated.
- Affiliate links that redirect by design can be declared, so their normal redirects are not reported.
- Sends one summary private message per run to every active member of the chosen group, with a link to edit each article. Joomla also emails the message if the recipient's messaging settings allow it.

## Requirements

- Joomla 4.4, 5.x or 6.x
- PHP 7.4 or later, with the cURL extension
- MySQL or MariaDB

## Installation

1. Download the latest `plg_task_linkchecker_x.y.z.zip` from the [Releases](../../releases) page.
2. In the Joomla administrator, go to **System → Install → Extensions** and upload the zip.
3. Enable **Task - Article Link Checker** in **System → Plugins**.
4. Go to **System → Scheduled Tasks**, click **New** and choose **Check article links**.
5. Choose the schedule and the settings, then save.

Updates are then offered through the standard Joomla updater.

## Options

| Option | Default | Description |
|---|---|---|
| Links to check | B and C | Links from the article Images and Links tab. |
| Links per run | 50 | Maximum number of links checked each time the task runs. |
| Recheck a link at most every (days) | 0 | 0 = every run checks the oldest links. 7 = each link is checked at most once a week. Links awaiting confirmation and changed URLs are always rechecked. |
| Maximum runtime (seconds) | 45 | The task stops before this limit. Remaining links are checked on the next run. |
| Timeout per link (seconds) | 20 | |
| Retry when there is no response | Yes | A link that times out is tried again after 2 seconds before it counts as an error. |
| Pause between two links of the same website (seconds) | 1 | Avoids triggering anti-bot protections. |
| Ignore language redirects | Yes | /demo/ to /demo/en/ or /demo/index.php/en/ is not reported. |
| Checks before alert | 3 | Consecutive checks with the same result before an alert is sent. |
| Report redirects | Yes | |
| Report recovered links | Yes | |
| Tolerated HTTP codes | 401,403,429 | Codes treated as valid, comma separated. |
| Recognise common affiliate links | Yes | iDevAffiliate, Envato, ShareASale, /affiliate/ paths and tracking parameters (aff=, ref=, idev_id=…). Their redirects are not reported unless they end on a homepage. |
| Websites that block robots | (empty) | Domains, comma separated, e.g. `balbooa.com`. A connection that is cut or gets no response is not reported for these websites; real HTTP errors still are. |
| Affiliate links that redirect | (empty) | Domains or URL prefixes that redirect by design, comma separated, e.g. `1.envato.market`. Their redirects are not reported unless they end on a homepage. |
| Group to notify | Super Users | Every active (not blocked) member of this group gets the private message. |
| User agent | A desktop browser | Some websites block requests that do not look like a browser. |

## Database tables

The plugin creates two tables, removed when it is uninstalled:

- `#__linkchecker_status`: the last known state of each link;
- `#__linkchecker_log`: the history of confirmed state changes.

## License

GNU General Public License version 2 or later, see [LICENSE](LICENSE).

Developed by [web-eau.net](https://www.web-eau.net) for [TemplateJoomla](https://templatejoomla.com).
