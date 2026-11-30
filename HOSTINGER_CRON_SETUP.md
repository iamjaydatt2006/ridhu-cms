# Scheduled tasks (cron) on Hostinger

Ridhu CMS has one scheduled job, `tools/cron.php`, which should run every minute. Each run:

- publishes scheduled stories, live-blog updates and web stories that are due, and sends deadline reminders;
- sends queued and scheduled push notifications, with retries;
- makes due scheduled backups, applies backup retention, and recovers an interrupted backup or restore;
- checks GitHub for CMS updates and, if you allowed it, installs patch or minor updates;
- runs media-library jobs and empties the Media Trash after its retention period;
- rebuilds sitemaps and feeds whose content changed, and runs the daily SEO validation and site crawl.

Runs never overlap. A run that is still working makes the next one exit at once. Without cron, page visits still
publish scheduled stories, but backups, update checks and sitemap refreshes wait.

**Admin → Hosting & Server → Cron jobs** shows the exact path and command for your site, with copy buttons, and the
time of the last run.

## Hostinger: add the cron job

1. In hPanel, open **Websites → Manage**, then **Advanced → Cron Jobs**.
2. Choose the type **PHP**.
3. In **Command to run**, paste the path of `tools/cron.php` that Admin → Hosting & Server shows. It looks like one of
   these:
   ```
   /home/u123456789/domains/your-domain.com/public_html/tools/cron.php
   /home/u123456789/public_html/tools/cron.php
   ```
4. Choose **Every minute**, or `*` in every schedule field, and save.

Alternatively, choose the type **Custom** with this command (the PHP binary, the script and `--quiet`):

```
/usr/bin/php /home/u123456789/domains/your-domain.com/public_html/tools/cron.php --quiet
```

Notes:
- hPanel's cron schedule uses UTC. That does not matter here: the job runs every minute, and the CMS uses its own time
  zone for scheduled stories and backups.
- hPanel does not accept special characters such as `>/dev/null 2>&1` in the command, and none are needed. Without
  `--quiet` (the PHP type), each run prints a short summary, which hPanel shows as the job's output.
- Single plans allow two cron jobs. Ridhu CMS needs one.

## Check that it works

Wait two minutes, then open Admin → Hosting & Server. **Scheduled tasks → Last run** should show a time a minute or
two ago, marked *command line*. **Run the scheduled tasks now** runs them once from the browser and shows the output.

## Alternative: the web cron address

For hosts without command-line cron, or to use an external cron service:

1. In Admin → Hosting & Server → Cron jobs, choose **Turn on the web cron address**. The CMS creates a secret 48-character
   token.
2. Have a cron service request this address every minute:
   `https://your-domain.com/cron.php?token=…`. Copy the address from the admin; keep it secret. Instead of `?token=`
   you can send the header `X-Cron-Token: …`.
3. The address answers at once and then works in the background, so services with short timeouts do not report
   errors. With `&wait=1` it answers after the run, with a summary.

The web cron has PHP's time limit per request. When `max_execution_time` is short and cannot be raised, it skips the
jobs that can take minutes: the scheduled backup, an automatic update install and the full site crawl. These wait for
a command-line run, and Admin → Hosting & Server says so. On Hostinger, use the PHP cron job above. The web address is
for external services: hPanel's own cron does not accept the characters of a `curl` command.

Security: without a token set up, `cron.php` answers 403. A wrong token also answers 403 and is logged. Runs start at
most once every 30 seconds. **New secret address** replaces the token, and **Turn the web cron off** removes it.

## Troubleshooting

| Problem | What to do |
|---|---|
| "Last run: never" | Check that the path in the cron job matches the one in Admin → Hosting & Server exactly (it starts with `/home/`). |
| The job's output shows "Could not open input file" | The path is wrong, or the site lives in another `domains/…` folder. |
| The job runs a different PHP version | Use the Custom type with the PHP binary of your version, for example `/opt/alt/php83/usr/bin/php` (CloudLinux servers). |
| "A scheduled backup has been waiting" | Only the web cron runs, and it has too little time. Add the command-line cron job. |
