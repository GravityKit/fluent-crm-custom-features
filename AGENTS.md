# fluent-crm-custom-features

Custom FluentCRM features for www.gravitykit.com: EDD cart tracking (new purchases, renewals, license upgrades), the cart email automations, and related helpers.

Team-facing overview (what the flows send, who is held back, how to change copy): the private doc [Abandoned cart emails](https://www.gravitykit.com/docs/internal/email-newsletter/abandoned-cart-emails/). Keep it in step with changes here.

## Shipping

- Pushing PHP or `assets/` to `main` deploys to production (`.github/workflows/deploy.yml`). Funnel JSON and Python builders do not deploy; they are imported by hand.
- **Small fixes (a copy tweak, a one-line change) go straight to `main`**, then fast-forward `develop` to `main`. No feature PR or release PR.
- Bigger changes: a feature branch with a PR into `develop`, then an `Upcoming Release` PR from `develop` into `main`.
- **For about a minute after a deploy, some live requests still run the old code.** Two checks on 2026-10-08 and 2026-10-09 returned the old redirect first and the new one on retry. Repeat a live check a few times with a fresh query string before calling a deploy broken.
- **Recovery links keep the email's `utm_*`.** `EddCartTracking::emailCheckoutUrl()` copies them onto the checkout redirect, filling only missing tags with `fluentcrm` / `email` / `cart-recovery`, and adds `utm_content` (cart type) and `fc_ab_cart` (cart row ID). The link itself only redirects, so analytics first loads on checkout.

## Cart email automations

| Automation | Trigger | Builder |
|---|---|---|
| #53 new purchase | abandoned EDD cart | `funnels/build-edd-abandoned-cart.py` |
| #54 renewal | abandoned renewal cart | `funnels/build-edd-renewal-cart.py` |
| #55 "Abandoned upgrade (EDD) – 3 emails" | `fc_ab_cart_simulation_edd_upgrade` | `funnels/build-edd-upgrade-cart.py` |

- **Edit copy in the builder, run it (`python3 funnels/build-*.py`), commit the regenerated JSON.** Never hand-edit the JSON.
- **Live copy is stored twice** in FluentCRM: in the campaign (`wp_fc_campaigns`: 10933-10935 for #53, 10936-10937 for #54, 10940-10942 for #55) and in the automation step's settings (`wp_fc_funnel_sequences.settings['campaign']`). Sends read the campaign; the step copy is what FluentCRM's editor and a re-import write back. A live change must update both, and the repo builder must change in the same session. On 2026-10-06 all eight step copies were found stale after campaign-only updates and were synced (backup: `MonoKit/Operations/Backups/cart-automation-steps-20261006.json`).
- To change live copy safely: back up both rows, assert the old text is present exactly once in each, write, then read both back. Do it with `wp eval-file` over the `gk:ssh` wrapper.
- **Check merge tags by rendering, not by reading.** Render each email with `FluentCrm\App\Services\Libs\Parser\Parser::parse()` against a contact that has a cart, and assert no `{{` or `##` remains and no empty `<p>`. To see the real email, send a test with the FluentCRM MCP `send-test-email` (`campaign_id` plus `against_contact_id`); test sends don't enroll anyone or log to email history.
- Test fixture on live: contact 4288 (zack@katz.co) with upgrade cart 32 (GravityImport license 21494 to All Access Pass).

### Who gets cart emails

- `AllowedDomains` (option `customcrm_edd_ab_cart_allowed_domains`) holds back every cart from addresses outside the listed domains, and `CartEmailGuard` cancels any send to them. **Empty since 2026-10-05, so every shopper is emailed.** Set it again to go back to internal-only testing.
- Held back before an automation starts (`isWithinCoolOffPeriod` on each driver): the allowlist, `CartEmailStop::holdBack()` (used the stop link within 30 days), FluentCRM's cool-off (bought within `cool_off_period_days`, 10 on live), the resend cap (21 days; 60 for upgrades), and, for new-purchase carts only and checked last, `OneCartPerAddress`: an opt-out at checkout for the address in any browser within 7 days, or another draft for the address that goes first (the one tied to the address's account, else the oldest). Only a draft FluentCRM's runner can pick now goes first, because a held-back cart is skipped for good. Its note names the cart emailed instead. The resend cap also reads `PriorRecipients` (option `customcrm_edd_ab_cart_prior_recipients`), which is **empty on live**, so Recapture's last recipients are not covered.
- **Each browser saves its own cart (WEBSITE-498).** A cart is found only by the browser's cookie or the signed-in account (`getCurrentRecord()`), never by the typed address, because anyone can type any address. The `fc_ab_edd_cart_token` cookie holds `<row ID>.<HMAC>`, never the checkout key, which is the recovery link's `fc_ab_hash`. A cookie from before holds the bare key and opens only a cart saved before the change, for 30 days after it (option `customcrm_ab_cart_signed_cookies_at`, a Unix time); after that the branch can go. So one address can have several drafts, and the runner emails one of them. Overlapping first saves from one browser settle on the lowest row: each cart stores `browser`, an HMAC of the EDD session key (`keepOneCartPerBrowser()`). A draft goes first only if `getEligibleAutomation()` takes it, because automations can have cart conditions. A sign-in link that restores a skipped cart sets it back to `draft`, so later saves and the order find it. A logged-out save keeps the cart's account only while the address is still that account's.
- **An order closes the cart of the browser that placed it, whatever address the order carries**, because a shopper can change the address and pay before the change is saved. Back from a new-purchase reminder under another address, the new cart names the reminded one (`from_cart_id`) and the purchase closes both, counting one recovery. That needs the reminder's or sign-in link's handoff cookie (`fc_ab_edd_cart_handoff`, one day): on a shared computer the cart cookie alone can outlive its shopper. Renewal and upgrade carts close only when their license is renewed or upgraded. Checks: `tests/gkclone/cart-ownership-checks.php`, which runs on a fresh gkclone store.
- Staff roles are excluded from cart tracking, but only when logged in. A cart saved logged out under a team address runs the full sequence.
- Conversion Bridge does not track logged-in admins. Test purchases for tracking must be made logged out.

### Stop link (`CartEmailStop`)

- Every cart email ends with `stop_line()` from `funnels/email_blocks.py`, linking `##ab_cart_*.stop_url##`.
- The link opens a confirmation page; the stop happens on the form post, because mail scanners open every link. Confirming opts out the cart and the contact's other open carts, cancels unsent cart emails, and sets contact meta `ab_cart_emails_stopped_at`; `holdBack()` then holds new carts for 30 days (`customcrm/edd_ab_cart/stop_days`).
- **The page is served from `/wp-json/gk-cart/v1/stop`, never from `/?…`.** On live, any 200 at the home URL comes back `public, max-age=60` with a month-long `Expires` whatever WordPress sends, and Cloudflare serves stale copies. `/wp-json/`, `/checkout/` and `/account/` stay `no-store`. `admin-post.php` is uncached too but prints other plugins' admin notices above the page. Links sent before the fix point at the home URL and are still handled.
- The stop line is a classed `div` in a raw HTML block: the FluentCRM template forces `margin-bottom` with `!important` on `p` and on unclassed top-level `div`.

### Re-running a contact through an automation

Deleting the old `fc_funnel_subscribers` run is not enough. FluentCRM skips any step that already has an `fc_funnel_metrics` row for that funnel, sequence and contact, so the new run advances and sends nothing. Delete the contact's old metrics rows for the funnel too.

### Known issues

- **Upgrade cart emails don't check license ownership.** The upgrade driver doesn't check that the cart's email belongs to the license's owner, so an email can tell someone about "your current license" when it isn't theirs. Buying is still blocked: see the Software Licensing rule under "License upgrade merge tags".
- On live cart 32 (2026-09-30) the 60-minute wait before upgrade email 1 took 29 seconds. It was probably forced by a test; confirm before relying on the timing.

## Smart Links (`SmartLinkHandler`, `SmartLinkConfirm`)

- **A Smart Link that adds or removes a tag or list changes nothing when opened.** Mail scanners open every link in an email. The link redirects (303) to a page at `/email/confirm/` (a rewrite rule onto the REST route `/wp-json/gk-smart-link/v1/confirm`, which also still works; the page sends `no-store`, which the host respects), and the change happens when the reader presses its button. Links with no tag or list actions redirect to their target as before.
- **The button counts only with the page's own signed fields, made within a day.** Anything else shows the page again. This stops a bare POST and a form on another site. There is no minimum wait: scanners open links but don't submit forms, and a 2-second wait sent people who clicked fast back to the same page with no explanation.
- **A tracked email click puts the contact in the page address, signed. A direct link (`/?fluentcrm=1&route=smart_url&slug=…`) does not**: its address is the same for every visitor, so the redirect from it must be too, and the page reads the contact from FluentCRM's cookie or the login. A visitor it cannot name gets a page with no button.
- **Analytics:** the button press fires `gk/email_link/confirmed` (Block-Theme mu-plugin `inc/plugins/conversion-bridge.php`), which queues `email_link_confirmed` in Conversion Bridge for the target page, sent to GA4 and PostHog only. The confirmation page itself is not tracked: scanners open it.
- `contact_clicks` and `fluent_crm/smart_link_clicked_by_contact` now mean the button was pressed. `all_clicks` still counts every open, scanners included.
- Auto-login is not run for a link that also changes tags or lists. No live link uses it.
- Add the page wording for each new link in `SmartLinkConfirm::copy()`, by slug; others get "Please confirm".
- Checks: `tests/gkclone/smart-link-confirm-checks.php`.

## Upgrade and renewal tracking (`CartJourney`)

Records when an upgrade or manual renewal starts and completes, apart from the cart emails. Automatic renewals have no cart, so they get none of this.

- **On the contact:** FluentCRM tracking events `upgrade_started`, `upgrade_completed`, `renewal_started`, `renewal_completed`, provider `edd`. Automations can start on "Tracking Event Recorded" or check them with Event Tracking conditions. That trigger only runs for subscribed contacts.
- **What staff see:** the values stay JSON, because Event Tracking conditions read their properties. `describePanelEvents()` swaps them for a sentence such as "Order 795053, license 22985" in the Event Tracking panel, by matching FluentCRM's panel markup; if that markup changes, the panel falls back to JSON. `addToJourneyTab()` lists the events on Conversion Bridge's Journey tab through `fluencrm_profile_section_conversion_bridge` (FluentCRM's own spelling), and replaces its "No journey found". Without Conversion Bridge there is no Journey tab, and the hook does nothing.
- **Event values must stay scalar.** The contact page runs each JSON value through `wp_kses_post()`; an array there is a fatal on that contact's page. License IDs are stored as a comma list.
- **Between the plugins, hooks only:** this plugin fires `customcrm/edd_cart/journey_started`; Block-Theme's `posthog-purchases.php` sends PostHog events and fires `gk/store/journey-completed`, which this plugin records. Without Block-Theme, starts are still recorded and completions are not.
- **Starts need a saved cart.** With a provider switched off in FluentCRM, or a shopper opted out, nothing starts, while completions still record.
- **Once per cart is claimed per license, in a transient** (`customcrm_cart_journey_<journey>_<license>`, 30 days), because the checkout upgrade card deletes and recreates the row of a one-item cart. A completed order frees its licenses.
- **Undoing a card swap leaves the start standing.** The customer did start; choosing the upgrade again does not count twice.
- **No contact, no record.** This code never creates a contact, because that could start other automations.
- Left out: FluentCRM's disabled roles, anyone switched to a customer with User Switching, and internal email domains (`gk/fluentcrm/internal_email_domains`), through the `gk/store/is-staff-session` filter. So a test order with a team address records nothing here or in the four PostHog events; test with another address.
- Checks: `tests/gkclone/cart-journey-checks.php`.

## License upgrade merge tags (`{{gk_upgrade.*}}`)

- **In campaigns, link buttons with `{{gk_upgrade.<target>.link_code.<CODE>|fallback}}`.** It is one URL for every recipient (`/checkout/?gk_upgrade=…&gk_code=…`), so FluentCRM tracks the click; `UpgradeLinkRouter` then sends the contact to their own upgrade (only with the email's click token, or the logged-in user, or FluentCRM's `fc_hash_secure` cookie), else to the target's `fallback_url`. The `|fallback` after the tag is not where unknown visitors go: it replaces the link itself only when the kill switch is on or the target is unknown. The router acts only on `/checkout/` URLs on this site; a logged-in user is matched only by their own user or email, never by the cookie. A per-recipient `url_code` link goes out untracked: FluentCRM maps a campaign's links from the first recipient.
- `{{gk_upgrade.<target>.<key>|default}}`, keys `url`, `url_code.<CODE>`, `option_name`, `current_product`, `upgrade_cost`, `intro`, `upgrade_cost_code.<CODE>`, `saving_code.<CODE>`, `intro_code.<CODE>`; plus `{{gk_upgrade.thanks_years|}}` from the `customer_years` contact field. `##…##` works the same, for hrefs.
- Targets live in `classes/Upgrades/UpgradeTargets.php` (filter `customcrm/upgrade_targets`). Today only `lifetime` (download 843058, smallest non-Legacy option that covers the license's sites).
- Every tag returns its default on any error, an unknown target or key, or when option `customcrm_upgrade_tags_disabled` is truthy (the kill switch).
- `upgrade_cost` uses the store's `gk_upgrade_cost_shown()` (the cart's $1 minimum on top of Software Licensing's cost). It drops a cent or so a day.
- Software Licensing refuses to upgrade an **expired** license ("must be renewed before it can be upgraded").
- **At checkout, only the license's owner, logged in, can buy its upgrade.** Anyone can put an upgrade in their cart from the link (`edd_sl_add_upgrade_to_cart()`), but `edd_sl_validate_upgrade_in_cart()` (`license-upgrades.php`, hooked on `edd_checkout_error_checks`) stops checkout with "Please log into your account to upgrade your license" unless the logged-in user is the license's `user_id`. It skips licenses with no `user_id`: anyone can buy those upgrades. On live (Software Licensing 3.9.7, 2026-12-01) that is 10 of 7,300 active or inactive licenses.
- Unit tests: `composer install && vendor/bin/phpunit`. Store checks: `tests/gkclone/upgrade-merge-tag-checks.php` (read-only).

## Upgrade email wording

- `{{ab_cart_edd_upgrade.new_plan_name}}` names the new plan mid-sentence. Another product: its name ("All Access Pass"). Same product: what the upgrade adds, worked out from Software Licensing's site limits (0 = unlimited) and lifetime flags: "a GravityImport plan with more sites", "a lifetime GravityImport plan", "a lifetime GravityImport plan with more sites", else "a different GravityImport plan". Never "the bigger {product} plan": it doesn't say what is bigger, and is wrong for a same-size lifetime upgrade.
- Upgrade prices are computed when each email sends; with time-based proration they drop a little every day.

## Local-time sending (`classes/LocalTime/`)

Delivers a campaign on its picked date, inside a window (8:00-11:00 by default) in each recipient's own zone. It is local-time delivery. It does not send "when each person normally opens"; our data cannot show that.

- **Panel:** in FluentCRM's schedule step, pick "Schedule the emails" and tick "Deliver in each person's local time". `LocalTimePanel` adds it to the DOM, because FluentCRM's admin app has no extension point for campaign fields; it anchors on the `schedule` radio's value and is printed inline, since no-conflict mode drops other plugins' script files. It saves campaign meta `_gk_local_time` through `customcrm/v1/local-time/<id>` (permission `fcrm_manage_emails`).
  - Settings are frozen unless the campaign is a `draft`.
  - The holdout field is the percent sent on the normal schedule (0-50, default 0 = off).
  - The Schedule button is blocked while a save is running or has failed, and when the date is too close. The message names the earliest date that works (`LocalTimeSending::feasibility()`).
  - Saves are queued one at a time, and a stale response never overwrites a newer choice.
- **Scheduling:** `LocalTimeSending::onScheduled()` (on `fluent_crm/campaign_scheduled`) stores `picked_at` (the time the person chose), the delivery `date`, a new `generation` and the `anchor`, then sets the campaign's `scheduled_at` to the anchor: when the window first opens anywhere (UTC+14), via `SendTime::firstWindowOpens()`.
  - Feasibility: the window must open 2 or more hours from now. Otherwise the campaign goes back to `draft` (guarded on `pending-scheduled`) and the reason is saved in `_gk_local_time_result`. The panel blocks the same dates in advance.
  - Campaigns that use a sending time range are skipped.
  - A campaign put back to `draft` here emails the site admin once per picked time (FluentCRM has already told the person it was scheduled). The panel blocks the same dates, so this only fires when the panel did not (MCP, REST, a tab left open, a panel that did not load).
- **Moving the rows:** FluentCRM 3.2 has no hook for a row's send time. Rows are made by bulk INSERTs that skip model events, 6 minutes before the send time, and released together when the last one exists. So `LocalTimeSending::advance()` flips the campaign to `processing` an hour early, runs FluentCRM's `CampaignProcessor`, then `Spreader::spread()` moves each released row's `scheduled_at` to its local time while the anchor is still ahead.
- **Tick:** `LocalTimeSending::tick()` runs on `fluentcrm_process_scheduled_tasks_init`. FluentCRM's `Scheduler::process()` fires it for the Action Scheduler tick, the WP-Cron fallback and the admin-ping fallback alike. It holds the lock `_customcrm_lock_local_time`, so two runs never overlap. With no local-time campaign waiting it costs one query. Nothing thrown inside it gets out (it would skip that minute's sending for every campaign): each campaign's step is caught on its own, logged, and retried next minute; within 10 minutes of the anchor a campaign that throws falls back instead (`failSafe()`).
- **Fallback:** if the rows cannot be given local times before the anchor (queueing unfinished, a `Spreader` error, or under 10 minutes left), `LocalTimeSending::fallBack()` sends the campaign normally at `picked_at` (never before the anchor) and emails the site admin once per generation (`_gk_local_time_alerted`). No pause. Stale workers cannot mark a newer generation done (`_gk_local_time_done`). If FluentCRM's queueing lock is held, the fallback changes nothing and retries next minute. It moves every unsent row, including any a partial spread moved, and removes their assignment records. `Spreader` checks the deadline before every read and write, stops 15 seconds before the anchor and returns false, so rows it did not reach are moved by the fallback instead of going out at the anchor.
- **Outside schedule edits:** FluentCRM's `CampaignController::updateCampaignTitle()` changes `scheduled_at` without firing `campaign_scheduled`. `tick()` sees a time that is not the anchor and calls `replan()`: new date, new generation, every unsent row moved to the new anchor (the plan's `reset_rows` repeats that each tick until the spread starts, since FluentCRM saves the campaign before its rows and a row update can fail); if the new date is too close, a waiting campaign goes back to draft and a queued one falls back.
- **Send now:** `LocalTimeSending::forgetDate()` (on `fluent_crm/campaign_set_send_now`) clears the stored date.
- **MCP resume guard:** FluentCRM's MCP `change-campaign-status` resume sets every paused row to now. For a local-time campaign, `LocalTimeSending::guardMcpResume()` resumes it the way the campaign screen does (`CampaignController::resumeCampaign()`), keeping each row's time. It hooks `wp_register_ability_args`, so it works only on WordPress 6.9+ with the Abilities API and the MCP adapter (without them there is no MCP resume at all). The filter is added by the bootstrap file at load time, not in `register()`: the MCP adapter creates the abilities registry during `init`, before the priority-99 callback, and abilities registered before the filter exists are never wrapped.
- **Zone order** (`SendTime::resolveZone()`, which returns the zone and its source):
  1. The contact's `timezone` field, with older names replaced by their current ones first (`SendTime::OLD_ZONE_NAMES`; PHP on the live server uses the system's zone data, which refuses names like `Asia/Calcutta` and lists file names like `leapseconds`) (source `contact`; about 5,300 subscribed contacts, from the 2021 import). `BrowserTimezone` fills it from the browser for logged-in visitors and at login, through cookie `gk_tz`.
  2. State or province for US, Canada and Australia, as a code or a full name (`state`).
  3. A country with several zones and no state gets its most populated zone: US Eastern, CA Toronto, AU Sydney, BR Sao Paulo, RU Moscow, MX Mexico City, and so on (`SendTime::COUNTRY_ZONES`); other countries use PHP's first zone (`country`).
  4. The site zone, America/Denver (`site`).
  - Steps 2 and 3 first turn a country written as a name or three-letter code ("United States", "USA", "Germany") into its two-letter code, from `SendTime::COUNTRY_ALIASES` and FluentCRM's `fluent_crm/countries` list (passed in by `Spreader`).
- **Daylight saving:** FluentCRM sends a row when `scheduled_at <= current_time('mysql')`, a string compare of site wall-clock time, and that string repeats when clocks go back. `SendTime::siteTimeNotBefore()` picks the string that cannot match before the intended moment. Every stored `scheduled_at` goes through it, or through `SendTime::siteTimeInWindow()`, which sends 15 minutes before the clocks go back when waiting out the repeated hour would pass the recipient's window.
- **Holdout:** `SendTime::isHoldout()` picks recipients by a hash of campaign and contact, separate from the slot hash. They go out at the window start in the site zone on the delivery date (the normal schedule).
- **Tables:**
  - `customcrm_local_time_sends` (`AssignmentLog`): one row per recipient written by `Spreader`: zone, zone source, slot minutes (NULL for holdout), holdout flag, intended time (UTC), stored site time. A record is deleted when its row does not keep that time (fallback, re-plan, a retried spread, or a sender claiming the row first), so the table shows where rows went, not every attempt.
  - `customcrm_email_clicks` (`ClickLog`, on `fluent_crm/email_url_clicked`): one row per click with IP (unless FluentCRM's IP tracking is off) and user agent, kept until the contact is deleted or erased (WordPress's privacy tools export and erase these rows). FluentCRM keeps only the first click per link, so scanner and person cannot be told apart without it. Anonymous-tracking clicks are skipped.
  - Both are created on demand with `dbDelta` behind a version option.
- **After a FluentCRM update,** run the checks below before the next local-time campaign. The plugin relies on `CampaignProcessor::processEmails()`, `Helper::acquireDbLock()`, the `fc_campaign_emails` columns, `fluentcrm_process_scheduled_tasks_init`, `fluent_crm/campaign_scheduled`, `fluent_crm/email_url_clicked` and the MCP ability name `fluent-crm/change-campaign-status`. If the panel's anchors in the schedule step change, the checkbox does not show; a campaign already set to local time still plans normally.
- Checks: `tests/gkclone/local-time-checks.php`, run with `wp eval-file` in a gkclone container, inside a rolled-back transaction. Also `docker cp fluent-crm-custom-features.php` to `/tmp/` in the container, or the check that the bootstrap adds the MCP guard at load time is skipped. The panel itself was checked in a headless browser against FluentCRM 3.2.0's schedule step.

## Founder sender (`classes/Email/FounderSender.php`)

Lets a FluentCRM email send From a founder address instead of hello@, for personal follow-ups ("Re: …" a few minutes after an automated email). Gravity SMTP forces From hello@ on every connector, so FluentCRM's "Set Custom From Name and Email" did nothing before this.

- **Off until the option lists a sender:** `wp option update customcrm_founder_senders '{"<address>@gravitykit.com":{"name":"<Name>","reply_to":"<address>@gravitykit.com"}}' --format=json`. Delete the option to turn it off; it takes effect on the next email. Addresses outside `@gravitykit.com` are ignored.
- **Only FluentCRM emails change.** `fluent_crm/email_headers` adds an `X-GK-Founder-Sender` header with a per-request token when the email's From is on the list; the `wp_mail` filter strips it and arms only for a matching token; while armed, `option_gravitysmtp_<connector>` (`amazon`) swaps the forced From, name and Reply-To; `gravitysmtp_after_mail_updated` disarms. A Gravity Forms or EDD email with the same From still goes out as hello@.
- **From name** is what the FluentCRM email sets, else the option's `name`. **Reply-To** is always the option's `reply_to` (default: the sender); the email's own Reply-To fields are ignored.
- **Founder emails go through SES only, with no backup retry** (`gravitysmtp_connector_for_sending`, priority 99, Gravity SMTP's `force` form). Everything else keeps SES first and Mailgun as backup (`GRAVITYSMTP_INTEGRATION_PRIMARY` / `_BACKUP` in `wp-convesio.php`). SES signs as `gravitykit.com` with the bounce domain `ses.gravitykit.com` and adds no `Sender:` header. Mailgun, the first choice until 2026-12-04, adds `Sender: zack=gravitykit.com@mg.gravitykit.com`, which Outlook shows as "on behalf of", so a personal email looked automated. If SES is down, a founder email fails rather than falling back.
- **SES only sends From addresses its IAM policy lists.** The user `ses-gravitykit-website` (AWS account 019006345227, inline policy `SesGravityKitWebsiteSendingPolicy`) allows `ses:FromAddress` hello@ and zack@gravitykit.com (widened 2026-12-04). A new founder address needs adding there too, or SES refuses its emails. Check with `aws iam simulate-principal-policy` and the `ses:FromAddress` context key.
- **Sender picker:** FluentCRM's From Email box becomes a dropdown (still accepts typing) when `fluent_crm/verfied_email_senders` (FluentCRM's spelling) returns addresses. `addPickerSenders()` adds FluentCRM's global From address and every allowlisted sender. FluentCRM fills that list from FluentSMTP only, which we don't use, so it was empty before.
- **Founder emails carry `List-Id: <founder-emails.gravitykit.com>`** (unless one is already set), with no display name: Gravity SMTP builds SES emails with PHPMailer's `mail` line limit, which Q-encodes any custom header over 47 characters and so mangled the longer `GravityKit founder emails <…>` form on 2026-12-04, so a Gmail filter can match them with `list:founder-emails.gravitykit.com`. Gmail filters cannot match `X-` headers.
- **Gravity SMTP "Resend" sends From hello@** (a new request, no token).
- **Settings writes while armed keep the stored sender.** Gravity SMTP's `Opts_Data_Store::save()` writes back the whole option as read, so `pre_update_option_gravitysmtp_<connector>` puts the stored From, name and Reply-To back (`keepStoredSender()`). Without it, an OAuth token refresh mid-send or a save after an attempt that never wrote its status would store the founder address.
- Filters: `customcrm/founder_sender/enabled`, `customcrm/founder_sender/senders`, `customcrm/founder_sender/connector` (default `amazon`, Gravity SMTP's name for SES).
- **After a Gravity SMTP update,** re-check: `Connector_Base::get_from()` still reads the forced From from settings, `Opts_Data_Store::get_opts()` still calls `get_option( 'gravitysmtp_<name>' )`, `Mail_Handler::mail()` and `Connector_Base::init()` still pass the original headers through the `wp_mail` filter, `Event_Model::update()` still fires `gravitysmtp_after_mail_updated`, and `Mail_Handler::mail()` still honors `[ 'force' => true, 'connector' => … ]` from `gravitysmtp_connector_for_sending`. A `GRAVITYSMTP_<CONNECTOR>_FROM_EMAIL` constant would override all of this.
- Unit tests: `tests/unit/FounderSenderTest.php`.

## Personal email template (`classes/Email/PersonalTemplate.php`)

Three kinds of FluentCRM email: **marketing** (any stock template), **transactional** (FluentCRM's "Mark This as a Transactional Email": no footer, no `List-Unsubscribe` header), and **personal**, the "Personal" template this plugin adds to the template picker (the second icon tab in the editor's Email-Body sidebar).

- A Personal email is sent as the body and the preheader only: no template styling, no footer or "view in browser" link, no `List-Unsubscribe` header (`fluent_crm/enable_unsub_header`), and no open pixel or click-tracking redirects. Tracking is turned off in two places, because the two send paths add it at different times. Campaigns and one-off emails: `fluentcrm_email_body_text` sets the campaign's trackers to `no` before FluentCRM adds click tracking. Automation emails: `FunnelCampaign::subscribe()` adds click tracking when the email is queued, from the cached site-wide setting, so the render hook swaps each `?ns_url=` link back to the URL stored in `fc_url_stores` (Smart Links stay tracked) and turns off open tracking on the campaign before FluentCRM adds the pixel.
- It has no unsubscribe link at all, so it is for personal check-ins (founder emails), not promotions.
- **The editor preview still draws FluentCRM's footer.** The block editor builds that preview from its own footer settings, not the template; the sent email has none. Check a real send (Mailpit locally) rather than the preview.
- Template ID `gk_personal`. Filter `customcrm/personal_template/enabled` turns it off; with no render callback, FluentCRM's template filter returns the bare body, so emails already saved with it would go out unstyled but with tracking and the unsubscribe header back on.

## Personal reply template (`classes/Email/PersonalReply.php`)

"Personal reply" (`gk_personal_reply`) sits next to "Personal" in the picker and sends the same way, plus: in an automation, it replies to the contact's last sent email from earlier in that same automation. The subject becomes "Re: <that email's subject>", `In-Reply-To` and `References` point at it, and its body is quoted underneath in Gmail's format, so mail apps show one conversation. Nothing is picked per email; the earlier email is found from the automation.

- **Falls back to a plain Personal email** (its own subject, no quote) when there is no earlier sent email in the automation, the earlier one has no stored Message-ID, or the email is not in an automation (a broadcast). Give every reply email a subject that works on its own.
- **The Message-ID comes from the provider, not WordPress.** SES and Mailgun replace the one PHPMailer writes. After every automation email, `http_api_debug` reads it from the SES `SendRawEmail` response (`<MessageId>` + `@<region>.amazonses.com`, `@email.amazonses.com` in us-east-1) or Mailgun's JSON `id`, and stores it in `fc_meta` (`object_type` `gk_campaign_email`, `object_id` the `fc_campaign_emails` ID, `key` `message_id`) with the references and subject a reply was sent with. Emails sent before this shipped have no row, so a reply to one falls back.
- **SES needs PHPMailer in `smtp` mode for a reply.** Gravity SMTP's SES connector builds the email with the shared PHPMailer, which in `mail` mode encodes any header over 47 characters; an encoded `In-Reply-To` threads nothing. On `gravitysmtp_after_connector_init` (priority 20, after the gravitykit mu-plugin's own switch for `List-Unsubscribe`) a reply sets `Mailer = smtp`, and the log's status update puts `mail` back. `smtp` opens no connection here: SES sends the built message.
- **Gravity SMTP drops a custom header whose value repeats another's** (`array_unique` in `get_filtered_message_headers()`), and on a first reply `References` equals `In-Reply-To`. `gravitysmtp_email_attribute_headers` moves `References` to a string key with a leading space, which Gravity SMTP trims when it writes the header.
- Gravity SMTP 2.3.3 runs the `wp_mail` filter twice per email (the handler's result is thrown away; the connector's `init()` keeps its own), so `applyReply()` gives the same result twice.
- Test locally without AWS: `pre_http_request` on `email.<region>.amazonaws.com` can save `RawMessage.Data` (the exact MIME SES would get), deliver it to Mailpit and return a `<MessageId>`; fire `http_api_debug` by hand, since `pre_http_request` skips it.

## Copy rules (Zack)

- **Ask, don't order.** When the email asks the reader to do something for us, say please: "If someone else approves purchases, please forward them this email." Offers of help stay as written ("just reply and we'll sort it out").
- A subject capitalizes the word after a colon: "Last reminder: You were about to upgrade to …".
- An email that may be forwarded opens by saying what was left unfinished, so a reader with no context knows what it is about.
- Open with "Hi {first name}", never "Hey". No em dashes, in subjects, preheaders or body; use a colon or a new sentence.
- Write to what the shopper is trying to get done, not a feature list ("toolbox of add-ons", "drag-and-drop" were cut). The new-purchase emails follow the Hidden Multipliers buyer research: someone asked for something the entries list can't produce, she values building it without a developer, and what stops her is doubting it fits her case.
- Anything that must not wrap away from its words (an emoji at the end of a sentence) goes behind `&nbsp;`.

## Email markup (FluentCRM)

- **FluentCRM rebuilds block styles when it sends, so check sizes and spacing in a real send, not in the builder output.** A paragraph's `"fontSize":"small"` preset renders as `font-size: var(--wp--preset--font-size--small)`, which no email defines, so the text stays at the 16px body size; set `"style":{"typography":{"fontSize":"14px"}}` instead. The template also forces `margin-bottom` with `!important` on every `p` (14px) and on unclassed top-level `div`s (10px), so spacing you need exactly goes in a `raw()` block with a classed `div`. Measure in a browser against the Mailpit copy (`getBoundingClientRect`, and CDP `CSS.getMatchedStylesForNode` to find which rule wins).
