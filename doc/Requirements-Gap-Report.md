# Requirements gap report

**Date:** 1 December 2026
**Plugin version checked:** 0.0.4
**Compared against:** `Daroon-Newsletter-Issue-01-Brevo-Developer-Brief.md` and the requests made while the plugin was built

This lists what is still missing. Things that are already built are only mentioned where a part of them is missing.

## Summary

1. **Nothing has been run.** The plugin was written on a machine with no PHP and no WordPress. It has never been activated, linted or sent a single email. This is the largest gap.
2. **Most of the brief is DNS and Brevo dashboard work** that a plugin cannot do. None of it is done from this repo, and its status is unknown here.
3. **Domain warm-up is not built.** The plugin can send to the whole list at once, which the brief forbids for a new domain.
4. **Mailchimp and Google senders are not built.** Only Brevo and the site's own WordPress mailer exist.
5. **The starter template is not send-ready.** It still has four `#` links and `[Company Address]`. The plugin blocks sending until they are fixed.

---

## 1. Never tested

| Missing | Detail |
|---|---|
| PHP syntax check | No file has been through `php -l`. Only bracket balance was checked by hand. |
| Activation on a WordPress site | Table creation, the cron jobs and the admin pages are unproven. |
| Brevo API calls | Endpoints and field names were written from memory and not checked against Brevo's current API documentation or a real account. |
| Bookly data | The customer query has not been run against the real `bookly_customers` table. |
| Ban list | The fix for "23 ban rows, only 9 shown" (0.0.4) has not been confirmed on the live site. |
| A real test send | No email has been sent on either route. |

**Next step:** install on a staging copy of the site, activate, and send one test email on each route.

## 2. Brief items that must be done outside the plugin

The plugin does none of these. It only reads Brevo's "authenticated" flag and blocks sending while that flag is false.

| Brief section | Missing |
|---|---|
| §4 DNS | Brevo code TXT, DKIM, DMARC at `_dmarc.news.daroon.com`, branded subdomain `mail.news.daroon.com`, Cloudflare "DNS only" on mail records. |
| §5.1–5.3 | Add and authenticate `news.daroon.com` in Brevo; create sender `hello@news.daroon.com`. The plugin stores the sender name and address but does not create the sender in Brevo. |
| §5.4 | Choose the custom unsubscribe page and language in Brevo. |
| §5.6 | Google Postmaster Tools verification and monitoring. |
| §6 Tracking domain | Branded click and image domains. The plugin does not check which domain the links in a received email use. |
| §7 List readiness | Run the list through an email-verification tool. |
| §8 Evidence | Screenshots and Gmail "Show original" results. |
| §9 Checklist | The DNS, Postmaster and inbox-client rows (Gmail, Outlook, Yahoo, Apple Mail) need a person. |
| §11 Open questions | All eight are still unanswered, including whether the Brevo plan covers 20,000 sends per issue. |

## 3. Brief items the plugin could cover but does not

| Brief section | Missing | Effect |
|---|---|---|
| §7 Domain warm-up | No gradual send on the Brevo route. "Send now" and "Schedule" target the whole list. The plugin does not switch on Brevo's "Send gradually" option and does not warn about it. | Risk of sending 20,000 on day one from a new domain. For the first two issues, schedule from the Brevo dashboard with "Send gradually", or use the Audience page to send to a small group first. |
| §7 Manual batches | No batches by engagement (recent openers first). The Audience page allows a hand-picked group only. | The fallback warm-up plan has to be done by hand. |
| §7 Role addresses | `info@`, `admin@`, `support@` are not flagged or filtered. | They are sent to like any other address. |
| §5.5 Double opt-in | No signup form and no opt-in flow. Bookly customers are added without a consent check. | Whether the existing customers may be mailed is a legal decision for Daroon (the brief says the same). |
| §6 Honor Brevo status | The plugin learns about unsubscribes, hard bounces and complaints only through the webhook. It never asks Brevo for a contact's status. | If the webhook is not registered, or an event is missed, that address is imported into the list again at the next sync. Whether Brevo then keeps it blocked is unverified. |
| §6 Sync clean-up | A customer deleted from Bookly, or added to the local do-not-email list after a sync, is not removed from the Brevo list. Only banned and unticked customers are removed. | The Brevo list can hold people who are no longer customers. |
| §7 Metrics | Hard-bounce and complaint rates are shown after "Refresh stats", with a note when they pass 0.5% and 0.1%. There is no automatic pause and no alert email. | Someone has to look. |
| §9 "All links resolve" | The pre-send check finds `#` links and bracket placeholders. It does not open each link to see that it works. | A mistyped URL passes the check. |

## 4. Requests made during the build that are not finished

| Request | Missing |
|---|---|
| "Other senders like Mailchimp or Google" | No Mailchimp driver. No Google driver. The sender layer accepts new drivers, but only `brevo` and `wpmail` exist. Google Workspace allows about 2,000 recipients a day, so it cannot carry 20,000 weekly. |
| Use the site's WP SMTP setup | Built, with limits: no bounce or complaint data, no open or click tracking, and delivery depends on WP-Cron being triggered. At the default 300 emails an hour, 20,000 recipients take about 67 hours. |
| Weekly send | Each issue is scheduled by hand from its edit screen. The saved weekly day and time only pre-fill the date. Nothing sends by itself each week. |
| Banned customers | A ban added while a WordPress-mailer send is running does not apply to that send. On Brevo, a new ban applies only after the next sync. |
| Select users for a test run | Built. The limited-audience mode stays on until switched back to "Everyone"; nothing resets it after the test. |
| Real customer data in the template | Only first name, last name and email. No fallback when the first name is empty ("Hi ,"). No appointment, therapist or service fields. |
| Logs | Built for API calls, sync, webhook events and WordPress-mailer sends. On the Brevo route there is no per-recipient "sent" log; "delivered" events are logged only if switched on in Settings. No export to CSV. |

## 5. Content still to fix in the starter template

`templates/issue-starter.html`:

- Line 91: "Meet Sara on Daroon" links to `#`.
- Line 148: "Find a therapist for this" button links to `#`.
- Line 165: `[Company Address]` placeholder.
- Line 165: "Update preferences" links to `#`. The plugin has no preferences page; link it somewhere real or remove it.
- Line 165: "Privacy Policy" links to `#`.

The brief also refers to `Daroon-Newsletter-Issue-01-Email-Fixes.md` for content fixes. That file is not in `doc/`, so its items have not been checked.

## 6. Suggested order

1. Test on staging (section 1).
2. Finish DNS and Brevo setup, and answer the open questions (section 2).
3. Fix the template links and address (section 5).
4. Decide the warm-up method for the first two issues (section 3).
5. Then decide which of the remaining items in sections 3 and 4 are worth building.
