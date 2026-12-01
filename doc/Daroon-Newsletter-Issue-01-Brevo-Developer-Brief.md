# Daroon Newsletter — Brevo Technical Setup Brief

**Prepared:** 23 November 2026  
**For:** Web/email developer  
**Scope:** Sending-domain authentication, DNS, Brevo configuration, tracking, unsubscribe handling, Google Postmaster Tools, and launch verification  
**Campaign:** Daroon newsletter, Issue 01  
**Audience:** ~20,000 contacts, weekly sending cadence  
**Sending platform:** Brevo  
**Sending domain:** `news.daroon.com`  
**Reference HTML:** `Daroon-Newsletter-Issue-01-Edited.html`  
**Content/HTML fixes:** covered separately in `Daroon-Newsletter-Issue-01-Email-Fixes.md`

---

## 1. Objective and deliverables

Set up Brevo so Daroon can send the newsletter from `news.daroon.com` with correct authentication, branding, tracking and unsubscribe handling.

The work is complete when:

1. `news.daroon.com` is authenticated in Brevo.
2. The required DNS records are live and verified.
3. The branded subdomain is configured if the Brevo account supports it.
4. The sender `hello@news.daroon.com` is configured with reply-to `hello@daroon.com`.
5. Google Postmaster Tools is verified for `news.daroon.com`.
6. A test email passes SPF, DKIM and DMARC and shows the correct `List-Unsubscribe` header.
7. Tracking links and image links use the branded domain.
8. The acceptance checklist in Section 9 is signed off.

---

## 2. Decision: use Brevo shared IPs, not a dedicated IP

Do **not** purchase or configure a dedicated IP for this launch.

Brevo recommends a dedicated IP only when the sender:

- sends **at least 3 campaigns per week to 3,000+ contacts**, **or**
- sends **more than 100,000 emails per month**, with no gaps longer than a week.

Daroon’s expected pattern — roughly one campaign per week to ~20,000 contacts — is below that recommendation. Brevo’s shared IPs are already warmed and maintained.

| Item | Decision |
|---|---|
| Dedicated IP | **No** for launch. |
| Cost if purchased | **$251/year** add-on on Professional and Enterprise; Enterprise includes one. |
| Starter/Standard plans | Not eligible for a dedicated IP. |
| IP warm-up | Not needed; shared IPs are pre-warmed. |
| Reverse DNS / PTR | Not needed; Brevo manages the shared sending infrastructure. |
| Dedicated-IP A record | Not needed. |
| Domain warm-up | **Yes** — the new sending domain still needs a gradual ramp. |
| When to revisit | 3+ campaigns/week to 3,000+ contacts, or >100k emails/month consistently; or if Brevo asks us to move. |

A dedicated IP used only once a week would be underused, harder to keep warm, and would need re-warming after 30 days of inactivity. Brevo does not replace “burnt” dedicated IPs.

---

## 3. Target architecture

| Component | Value | Notes |
|---|---|---|
| Authenticated sending domain | `news.daroon.com` | Dedicated marketing subdomain. Do not authenticate the root and send from the subdomain. |
| From address | `hello@news.daroon.com` | Real, monitored address; avoid `noreply@`. |
| From name | `Sara from Daroon` or `Daroon` | Must be consistent across campaigns. |
| Reply-to | `hello@daroon.com` | Monitored mailbox. |
| Branded subdomain (SPF / return-path) | `mail.news.daroon.com` | New Brevo flow; handles SPF, return-path, tracking and image links. |
| Tracking / click domain | `r.mail.news.daroon.com` | Automatic with the branded subdomain. |
| Image domain | `img.mail.news.daroon.com` | Automatic with the branded subdomain. |
| DMARC | `_dmarc.news.daroon.com` | Start at `p=none`; move to `quarantine`, then `reject`. |
| Google Postmaster Tools | `news.daroon.com` | Verify by DNS TXT. |

The exact hostnames above are the examples Brevo uses. Use the values shown in the Daroon Brevo account.

### Do not do this

- Do **not** authenticate `daroon.com` and send from `news.daroon.com`. Brevo states that DKIM validation will fail and the sender domain may be replaced with `brevosend.com`.
- Do **not** send from a free-mail address (`@gmail.com`, `@yahoo.com`, etc.).
- Do **not** use a “cousin” domain such as `daroon-news.com`; use a subdomain of the primary domain.

---

## 4. DNS records

Brevo generates unique values per account. Add **exactly** what the Brevo dashboard shows. The table below explains the purpose of each record and how to check it.

| Record | Example host | Type | Purpose | Notes |
|---|---|---|---|---|
| Brevo code | `news.daroon.com` | TXT | Proves ownership of the domain | Value from Brevo. |
| DKIM #1 | `brevo1._domainkey.news.daroon.com` | CNAME | Email signature | Some accounts get one TXT record instead of two CNAMEs. Use the format Brevo shows. |
| DKIM #2 | `brevo2._domainkey.news.daroon.com` | CNAME | Email signature | Same. |
| DMARC | `_dmarc.news.daroon.com` | TXT | Policy and reporting | Start at `p=none`; one record only at this host. |
| Branded subdomain — managed delegation | `mail.news.daroon.com` | NS | Brevo manages SPF and return-path for the branded subdomain | Preferred if the new flow is available. Add the two nameservers Brevo provides. |
| Branded subdomain — manual fallback | `mail.news.daroon.com` | A / MX / CNAME / TXT | Same purpose, manual records | Only if NS delegation is not possible. Add exactly what Brevo shows. |
| SPF for branded subdomain | `mail.news.daroon.com` | TXT | Authorizes Brevo’s return-path | **Only if Brevo displays one.** Do not add an SPF record on `news.daroon.com` or the root “just because”. |
| Custom tracking domain — legacy fallback | e.g. `click.news.daroon.com` | CNAME | Branded click links | Only if the account does not have the branded-subdomain flow. |
| Google Postmaster Tools | `news.daroon.com` | TXT | Google verification | Value from Postmaster Tools. |

### DMARC starting record

Use Brevo’s exact record if it provides one. Otherwise start with:

```text
v=DMARC1; p=none; rua=mailto:dmarc@daroon.com; fo=1
```

- `rua` must be a mailbox someone monitors.
- If Brevo requires its own reporting address, keep Brevo’s value and add ours as a second `rua` only if the syntax allows it.
- Do not create a second DMARC record at the same host. If one already exists, update or merge it.
- After 2–4 weeks of clean aggregate reports, move to `p=quarantine`, then `p=reject`.

### SPF: important correction

For Brevo’s standard shared-IP domain authentication, **SPF is not required on the sending domain**. Brevo uses its own return-path infrastructure, and DKIM provides the aligned authentication. If the branded subdomain is enabled, Brevo handles SPF on `mail.news.daroon.com`.

Therefore:

- Do **not** add `include:spf.brevo.com` to the root SPF for this newsletter.
- Do **not** create an SPF record on `news.daroon.com` unless Brevo explicitly shows one.
- Only add the SPF record Brevo displays for the branded subdomain, if any.
- If an SPF record already exists at the exact host Brevo specifies, merge it into one record. Never publish two SPF records at the same host.

### Do not do these

- **Do not change the root MX records.** That can break all company email.
- **Do not change the root SPF** unless Brevo explicitly requires it.
- **Do not create two SPF records** on the same host.
- **Do not create two DMARC records** at the same host.
- **Do not overwrite an existing DMARC record** because Brevo’s automatic flow offers to; review it first.
- **Do not CNAME the root domain.** CNAMEs on subdomains are fine.
- **Do not proxy mail-related CNAMEs through Cloudflare.** Set them to **DNS only** (grey cloud).
- **Do not send before Brevo shows the domain as authenticated.** If DKIM is missing, Brevo may rewrite the sender to `brevosend.com`.
- **Do not delete the existing website/MX records** while adding these records.

### Cloudflare / DNS-provider notes

- Cloudflare: mail-related CNAMEs must be **DNS only**. The orange-cloud proxy breaks DKIM and tracking.
- NS delegation for `mail.news.daroon.com` is not proxied; add it exactly as Brevo shows.
- Set a low TTL (300–3600 seconds) during setup; raise it later.
- DNS changes can take up to 48 hours to propagate and for Brevo to verify.
- Enter hostnames exactly as Brevo shows them. Watch for providers that append the zone name automatically, producing `news.daroon.com.daroon.com`.
- If the DNS provider does not support NS delegation for a subdomain, use Brevo’s manual records.

---

## 5. Brevo configuration steps

1. **Add the domain**
   - Brevo → **Settings → Senders, Domains, IPs → Domains → Add domain**.
   - Enter `news.daroon.com` — the sending subdomain, not `daroon.com`.

2. **Authenticate**
   - Prefer **automatic authentication** if Brevo supports the DNS provider and the account owner approves it.
   - Otherwise use **manual authentication** and add the Brevo code, DKIM and DMARC records.
   - If the new **branded subdomain** flow is available, enable it. It provides:
     - SPF and return-path on `mail.news.daroon.com`
     - tracking links on `r.mail.news.daroon.com`
     - image links on `img.mail.news.daroon.com`
   - If the branded subdomain flow is not available, use standard domain authentication plus Brevo’s **custom tracking domain** CNAME.

3. **Add the sender**
   - Add `hello@news.daroon.com`.
   - Display name: `Sara from Daroon` or `Daroon`.
   - Reply-to: `hello@daroon.com`.
   - Do not use `noreply@` or a free-mail address.

4. **Configure unsubscribe and footer**
   - Brevo automatically includes the `List-Unsubscribe` header in campaigns.
   - The email body must still contain a visible unsubscribe link.
   - In custom HTML, use `{{ unsubscribe }}` for the unsubscribe URL.
   - Use `{{ mirror }}` for the “View in browser” URL.
   - Select the correct custom unsubscribe page and language in Brevo’s campaign settings.

5. **Enable double opt-in for new signups**
   - Turn on DOI in the signup form or automation.
   - Whether the existing list needs re-consent is a legal decision for Daroon; this setup only covers the technical DOI flow.

6. **Set up Google Postmaster Tools**
   - Add `news.daroon.com` in Google Postmaster Tools.
   - Verify with the DNS TXT record Google provides.
   - Monitor domain reputation, spam rate and authentication. Data may take days and sufficient volume to appear.

7. **Test before the first real send**
   - Confirm Brevo shows the domain as **Authenticated**.
   - Send to Gmail, Outlook, Yahoo and Apple Mail.
   - Inspect Gmail “Show original” for SPF, DKIM and DMARC results.
   - Confirm `List-Unsubscribe` is present and the visible unsubscribe link works.

---

## 6. Tracking, unsubscribe and list/API sync

### HTML placeholders

The final HTML must use Brevo’s tags:

```html
<a href="{{ mirror }}">View in browser</a>
<a href="{{ unsubscribe }}">Unsubscribe</a>
```

Do not replace these with `#` or hard-coded URLs.

### Tracking domain

- If the branded subdomain is enabled, Brevo rewrites click links to `r.mail.news.daroon.com` and image links to `img.mail.news.daroon.com`.
- If the branded subdomain is not available, configure Brevo’s **custom tracking domain** and add the CNAME Brevo provides.
- Test that links in the received email use the branded domain, not a generic Brevo domain.

### List-Unsubscribe

- Brevo includes the `List-Unsubscribe` header automatically for campaigns.
- Keep the visible body link as well.
- Verify the header in a test email and test the one-click flow.

### API / CRM sync

If the Daroon website or CRM syncs contacts with Brevo via API:

- Never re-import contacts who have unsubscribed or are blacklisted.
- Honor Brevo’s contact status, including `emailBlacklisted` and list-level unsubscription.
- Subscribe to Brevo’s unsubscribe webhook or poll the contact status so the CRM stays in sync.
- Do not overwrite a contact’s unsubscribed status during a bulk import.
- Use double opt-in for new website signups.
- Keep a suppression list for hard bounces and complaints.

### UTM parameters

UTM tagging is handled in the email content, but the developer should not strip query strings when rewriting links. Example:

```text
?utm_source=newsletter&utm_medium=email&utm_campaign=issue01
```

---

## 7. Domain warm-up and launch

Brevo’s shared IPs are already warm. The **domain** is new, so volume still needs to ramp.

### List readiness

Before the first send, confirm the list has been cleaned:

- Addresses verified with an email-verification tool.
- Hard bounces, complaints, unsubscribes and duplicates removed.
- Role-based addresses (`info@`, `admin@`, `support@`) reviewed and removed unless they are legitimate business contacts.
- No purchased, scraped or rented addresses.
- A suppression list exists for future hard bounces and complaints.

Brevo will suppress future hard bounces and unsubscribes, but the initial import must be clean.

### Preferred: Brevo’s built-in domain warm-up

If the account shows **“New domain? Send gradually”** at the scheduling step:

- Use it for the first two campaigns with more than 2,000 recipients.
- Brevo recommends starting with **200 emails/hour** and a **1% hourly increase**.
- Brevo displays the estimated send duration. For ~20,000 recipients this is roughly 3 days.
- This option is not available with A/B tests, “Send at best time”, or “Send in batches”.

### Fallback: manual batches

If the built-in warm-up is not available, schedule batches to engaged contacts first:

| Stage | Audience | Volume |
|---|---|---|
| Batch 1 — Day 1 | Most recent/engaged subscribers (opened/clicked in last 30–90 days, recent signups) | 1,000–2,000 |
| Batch 2 — Day 3–4 | Next most engaged segment | 3,000–5,000 |
| Batch 3 — Day 6–7 | Broader list | 8,000–10,000 |
| Full list — Week 2 | Remaining contacts | Balance |

Do not use the built-in warm-up and manual “Send in batches” together. Do not send all 20,000 on day one from a brand-new domain.

### Metrics to watch

| Metric | Target |
|---|---|
| Hard bounce rate | < 0.5% |
| Spam complaint rate | < 0.1%, never near 0.3% |
| Google Postmaster domain reputation | Medium or High |
| Authentication | SPF, DKIM and DMARC pass |
| Delivery errors | Near zero |

Pause and investigate if bounces or complaints spike.

---

## 8. Verification commands and evidence

### PowerShell (Windows)

```powershell
Resolve-DnsName -Name news.daroon.com -Type TXT -Server 1.1.1.1
Resolve-DnsName -Name brevo1._domainkey.news.daroon.com -Type CNAME -Server 1.1.1.1
Resolve-DnsName -Name brevo2._domainkey.news.daroon.com -Type CNAME -Server 1.1.1.1
Resolve-DnsName -Name _dmarc.news.daroon.com -Type TXT -Server 1.1.1.1
Resolve-DnsName -Name mail.news.daroon.com -Type NS -Server 1.1.1.1
```

### macOS / Linux

```bash
dig +short TXT news.daroon.com @1.1.1.1
dig +short CNAME brevo1._domainkey.news.daroon.com @1.1.1.1
dig +short CNAME brevo2._domainkey.news.daroon.com @1.1.1.1
dig +short TXT _dmarc.news.daroon.com @1.1.1.1
dig +short NS mail.news.daroon.com @1.1.1.1
```

### Evidence to provide

1. Brevo domain page showing **Authenticated** and, if applicable, the branded subdomain verified.
2. DNS provider showing the added records (host and type visible; values may be partially masked).
3. Gmail “Show original” for a test email showing SPF, DKIM and DMARC pass.
4. Google Postmaster Tools showing `news.daroon.com` verified.
5. A test campaign showing branded tracking links and a working unsubscribe.

Useful external checks: MXToolbox, Google Admin Toolbox Dig, mail-tester.com.

---

## 9. Acceptance checklist

- [ ] `news.daroon.com` added in Brevo and status is **Authenticated**.
- [ ] Brevo code TXT record resolves at `news.daroon.com`.
- [ ] DKIM record(s) resolve; selector and value match Brevo exactly.
- [ ] Exactly one DMARC TXT record at `_dmarc.news.daroon.com`; `p=none` initially; `rua` is monitored.
- [ ] Branded subdomain `mail.news.daroon.com` verified, if the flow is available.
- [ ] Tracking links use `r.mail.news.daroon.com` (or the custom tracking domain).
- [ ] Image links use the branded image domain, if images are added.
- [ ] Root MX/SPF/DMARC records were not broken or duplicated.
- [ ] Cloudflare mail records are **DNS only**, not proxied.
- [ ] Google Postmaster Tools shows `news.daroon.com` as verified.
- [ ] Test email to Gmail shows **SPF: PASS, DKIM: PASS, DMARC: PASS**.
- [ ] `List-Unsubscribe` header is present and one-click unsubscribe works.
- [ ] Visible unsubscribe link (`{{ unsubscribe }}`) works and the contact becomes unsubscribed in Brevo.
- [ ] “View in browser” (`{{ mirror }}`) works.
- [ ] All links in the final HTML resolve; no `#` placeholders remain.
- [ ] HTML is under 102 KB (current file: 13.8 KB).
- [ ] Test campaign sent to the seed list and approved in Gmail, Outlook, Yahoo and Apple Mail.

---

## 10. Risks and common mistakes

| Risk | Consequence | Prevention |
|---|---|---|
| Authenticating the root but sending from the subdomain | DKIM failure; sender rewritten to `brevosend.com` | Authenticate `news.daroon.com` exactly. |
| Adding Brevo to the root SPF unnecessarily | SPF conflicts; risk to existing email | Do not add `include:spf.brevo.com` for this shared-IP setup. |
| Duplicate SPF or DMARC records | Authentication failures | One record per host; merge if needed. |
| Cloudflare proxy on mail CNAMEs | DKIM/tracking breaks | Set to DNS only. |
| Sending before authentication | Spam folder, blocks, sender rewrite | Wait for Brevo “Authenticated” status. |
| Buying a dedicated IP too early | Underused IP, warm-up burden, cost | Stay on shared IP until volume justifies it. |
| Re-importing unsubscribed contacts | Complaints and legal risk | Honor Brevo’s blacklist/unsubscribe status in every sync. |
| Blasting 20k on day one | Reputation damage | Use Brevo’s gradual send or manual batches. |

---

## 11. Open questions / dependencies

- Which DNS provider/registrar hosts `daroon.com` (Cloudflare, GoDaddy, Namecheap, etc.)?
- Does the Brevo account have the new **branded subdomain** flow yet?
- Does the account use **two DKIM CNAMEs** or **one DKIM TXT** record?
- Does Brevo require its own `rua` address in the DMARC record?
- Is `news.daroon.com` used on any other Brevo account or email platform? It must not be.
- Does the current Brevo plan cover ~20k campaign sends per issue?
- Is there an existing CRM/website API sync for contacts and unsubscribes?
- Who owns the final HTML import and campaign scheduling?

---

## 12. Sources

- Brevo — Introduction to dedicated IPs: <https://help.brevo.com/hc/en-us/articles/208835449-Introduction-to-dedicated-IPs>
- Brevo — Set up your dedicated IP: <https://help.brevo.com/hc/en-us/articles/115000240344-Set-up-your-dedicated-IP-in-Brevo>
- Brevo — Domain setup for better email deliverability: <https://help.brevo.com/hc/en-us/articles/35852083084178-Domain-setup-for-better-email-deliverability>
- Brevo — FAQs about branded subdomains: <https://help.brevo.com/hc/en-us/articles/35946791638802-FAQs-About-branded-subdomains>
- Brevo — Authenticate your domain (Brevo code, DKIM, DMARC): <https://help.brevo.com/hc/en-us/articles/12163873383186-Authenticate-your-domain-with-Brevo-Brevo-code-DKIM-DMARC>
- Brevo — Warm up your domain on a shared IP: <https://help.brevo.com/hc/en-us/articles/40508217606674-Warm-up-your-domain-when-sending-email-campaigns-from-a-shared-IP>
- Brevo — List-unsubscribe headers FAQ: <https://help.brevo.com/hc/en-us/articles/19100260472850-FAQs-About-list-unsubscribe-and-list-help-headers-in-emails>
- Brevo — Custom unsubscribe link: <https://help.brevo.com/hc/en-us/articles/209553645-Insert-a-custom-unsubscribe-link-in-your-emails>
- Brevo — Mirror link (“View in browser”): <https://help.brevo.com/hc/en-us/articles/5316043391122-Add-a-mirror-link-to-your-emails-View-in-Browser>
- Brevo — HTML limitations: <https://help.brevo.com/hc/en-us/articles/6632412983186-Limitations-when-using-HTML-for-your-email-campaigns>
- Brevo — Gmail/Yahoo/Microsoft sender requirements: <https://help.brevo.com/hc/en-us/articles/14925263522578-Comply-with-Gmail-Yahoo-and-Microsoft-s-requirements-for-email-senders>
- Google — Email sender guidelines: <https://support.google.com/a/answer/81126>
- Google Postmaster Tools: <https://postmaster.google.com>
