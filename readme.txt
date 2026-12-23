=== Emailit ===
Contributors: emailit
Tags: email, smtp, email log, transactional email, wp mail
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress email through the Emailit API with throttling, retries and an email log, and connect your forms and users to Emailit.

== Description ==

The official [Emailit](https://emailit.com) plugin. It sends every WordPress email through the Emailit API, keeps a log with delivery status, and brings your forms and users into Emailit, so you can run campaigns and automations on them.

= Reliable sending =

* **Emailit API by default.** Faster than SMTP and works on hosts that block SMTP ports. The SMTP relay is one click away if you need it.
* **Throttling based on Emailit's responses.** Every send reports your workspace's per-second limit and how much of today's limit is left. The plugin paces bursts to the per-second limit, queues emails that wouldn't fit in today's limit instead of sending them into an error, and honors `retry-after` when Emailit asks it to wait. A page load sends up to 10 emails right away and queues the rest, so bulk notifications never time out.
* **Retries that never send twice.** Timeouts, network errors, 429 and 5xx responses, a rejected key or an empty credit balance put the email in a queue that retries for about 30 hours. Every retry carries the same idempotency key, so Emailit delivers it once.
* **Smart From addresses.** Emails from domains that aren't verified in Emailit, like a contact form using the visitor's address, go out from your address, and replies still reach the visitor.

= Email log =

* Every email, with its recipients, subject, the plugin that sent it, and its status: queued, sent, delivered, opened, clicked, bounced or marked as spam.
* Delivery status arrives through a signed webhook that the plugin sets up for you.
* Read an email's content and send it again, to the same or another address.
* Filter by status, by sender plugin, or search by recipient, subject or Emailit ID.
* Every email carries metadata (wp_site, wp_source and, for WooCommerce, wc_email and wc_order_id), so you can find WordPress email in the Emailit dashboard too.

= WooCommerce =

WooCommerce's emails, like order confirmations and password resets, go through Emailit like every other email. Each one is tagged with its type and order (wc_email and wc_order_id), so you can find it in Emailit and in the log.

= Forms =

Save people who fill in your forms as Emailit contacts, subscribe them to an audience (always, or only when they tick a newsletter or consent box), tag them, and start automations with the c:form_submitted event. Works with:

* Contact Form 7
* WPForms
* Gravity Forms
* Elementor Pro forms
* Ninja Forms
* Fluent Forms
* Formidable Forms
* Forminator

The plugin finds the email address, names and consent checkbox in each form by field type and label, so there's nothing to map. Emailit gets those, and the c:form_submitted event adds the form's name and only the fields you list for it. Nothing else from a submission is sent.

Nothing is sent until you connect a form on Emailit > Integrations.

= WordPress users =

Add new users as contacts, tagged with their role, keep names and email addresses in sync, and add your existing users in one click.

= Privacy =

The email log is part of WordPress's personal data export and erasure tools (Tools > Export Personal Data and Erase Personal Data), and the plugin suggests text for your privacy policy. Emails with login, password reset or confirmation links never keep their content in the log. On multisite, only network administrators can read logged emails and send them again.

= Built for developers =

* Add metadata to any email with an `X-Emailit-Meta-<Name>: value` header. It's sent to Emailit as metadata and never reaches the recipient.
* Actions: `emailit_email_sent`, `emailit_email_queued`, `emailit_webhook_event` and `emailit_webhook_<type>` (for example `emailit_webhook_email.bounced`).
* Filters: `emailit_email_payload`, `emailit_contact`, `emailit_form_field_shareable`, `emailit_retry_delays`, `emailit_inline_limit`, `emailit_inline_wait` and more.
* Keep the API key in wp-config.php with `EMAILIT_API_KEY`. A key saved in the settings is stored encrypted.

= Requirements =

* An Emailit account: [sign up](https://dash.emailit.com/register).
* A sending domain verified in Emailit.
* An API key. A Sending Only key sends email; a Full Access key also enables contacts, audiences and automatic delivery tracking.

Just want SMTP? [Emailit SMTP](https://wordpress.org/plugins/emailit-smtp/) is a smaller plugin with the same throttling and retries.

== Installation ==

1. Install and activate Emailit from Plugins > Add New.
2. In Emailit, go to Email API > API Keys and create a key. Choose Full Access to use the integrations.
3. In WordPress, go to Emailit > Settings, paste the key, set the From email to an address on your verified domain, and save.
4. Send a test email from the same screen.
5. On Emailit > Integrations, turn on delivery tracking and connect your forms.

== Frequently Asked Questions ==

= What happens when I reach my sending limit? =

Emailit tells the plugin your limits with every email. Bursts are paced to your per-second limit. When today's limit is used up, new emails wait in the queue and are sent automatically after it resets at 00:00 UTC. Nothing is lost, and you can raise your limits from the Emailit dashboard.

= Can an email be sent twice when it's retried? =

No. Each email gets an idempotency key the first time it's sent, and every retry uses the same key, so Emailit accepts it once.

= Does wp_mail() return true for a queued email? =

Yes. A queued email has been accepted for delivery, so plugins don't show an error to your visitors. If it fails for good later, the wp_mail_failed action fires, so logging and alerting plugins still hear about it.

= How does delivery tracking work? =

Delivery tracking is off until you turn it on under Emailit > Integrations. With a Full Access key, turning it on creates a webhook in your Emailit workspace that only receives this site's emails, and the plugin stores its signing secret. Emailit then calls /wp-json/emailit/v1/webhook when an email is delivered, bounces, is opened or clicked, and the plugin checks every request's signature. Your site has to be reachable over HTTPS. With a Sending Only key, create the webhook in Emailit yourself and paste its signing secret.

= Does the plugin track my visitors or collect data about my site? =

No. The plugin adds nothing to your site's pages, and it doesn't report on you, your visitors or your site to Emailit or anyone else. It only talks to the Emailit account whose API key you saved, to do what you set up: send WordPress email, and, if you turn them on, delivery tracking and the form and user integrations. Everything it sends is listed under External services below.

Whether emails record opens and clicks is a setting of your sending domain in Emailit. You can turn it off for WordPress email under Emailit > Settings > Open and click tracking.

= How fast does the queue run? =

The queue runs on WP-Cron every minute while it has emails or sync jobs, and the plugin starts WP-Cron right after something is queued. If your site disables WP-Cron, run wp-cron.php from a system cron job every minute.

= Can I use it with another SMTP plugin? =

No, only one plugin can send WordPress email. Deactivate other SMTP and email plugins, including Emailit SMTP.

= Does it work on multisite? =

Yes. Each site has its own settings, log and integrations.

== Screenshots ==

1. Settings: status with your limits, connection, sender and delivery options, and a test email.
2. The email log with delivery status and the plugin that sent each email.
3. One email: details, delivery events, content, and Send again.
4. Integrations: delivery tracking, forms and WordPress users.

== External services ==

This plugin connects to Emailit, an email delivery and marketing service. Without it, the plugin does nothing.

* **Sending email** (api.emailit.com, or smtp.emailit.com when you choose SMTP): every email WordPress sends, with its recipients, sender, subject, content, headers, attachments and metadata (this site's address, the plugin that sent it, and for WooCommerce emails the email type and order number). Sent when WordPress sends an email, after you saved an API key.
* **Account checks** (api.emailit.com): which domains are verified and which audiences exist, when you open the plugin's screens (cached for 12 hours and 10 minutes).
* **Delivery tracking** (api.emailit.com): when you turn it on, the plugin creates a webhook in your Emailit workspace with this site's webhook address, and Emailit then sends delivery events to your site. Turning it off or deleting the plugin deletes that webhook.
* **Contacts and events** (api.emailit.com): only for the integrations you turn on. Submissions of the forms you connect (email address, names, newsletter consent, and only the fields you list for the c:form_submitted event) and new and updated WordPress users (email address, names, role).

Emailit [Terms of Service](https://emailit.com/terms-of-service/) and [Privacy Policy](https://emailit.com/privacy-policy/).

== Changelog ==

= 2.0.3 =
* The c:form_submitted event carries only the fields you list for each form under Emailit > Integrations > Event fields. Nothing else from a submission is sent to Emailit. If your automations use form fields, list them there.

= 2.0.2 =
* Attachments of queued emails are stored base64 encoded in uploads/emailit, so a stored file can never run as code. Emails queued by earlier versions are still sent with their attachments.
* Form submissions leave out password, payment, file, signature and captcha fields, now also from Fluent Forms, which doesn't say which type a submitted field is. Developers can exclude more fields with the `emailit_form_field_shareable` filter.
* The readme explains that delivery tracking is off until you turn it on, and what the plugin sends to Emailit.

= 2.0.1 =
* Updating from 1.x keeps customers' newsletter consent, the coupon links and the back in stock counters, so Emailit for WooCommerce can import them when you install it. Deleting this plugin removes them, unless Emailit for WooCommerce is installed.

= 2.0.0 =
* Version numbers now follow the Emailit API: 2.x talks to API v2.
* WooCommerce store sync (customers, consent, orders, products, carts, back in stock, coupons and the tracking script) moves to a dedicated extension, Emailit for WooCommerce. This plugin keeps sending WooCommerce's emails and tagging them with their type and order. Updating from 1.x removes the old store sync settings and queued sync jobs; WooCommerce coupons it created stay.
* Tested with WordPress 7.2.

= 1.1.0 =
* WooCommerce: email consent syncs both ways. Unsubscribes and resubscribes in Emailit are saved on the customer's account and shown on the Users screen, the profile and orders, and customers can change their subscription under My Account.
* WooCommerce: back in stock emails, with a Notify me form on sold-out products and variations, and a count of waiting shoppers on the product's Inventory tab.
* WooCommerce: link Emailit coupons to WooCommerce template coupons, so every Emailit code works at checkout. Codes are topped up before they run out.
* The newsletter checkbox at the classic checkout is hidden for signed-in customers who are already subscribed.

= 1.0.0 =
* First release: sending through the Emailit API or SMTP, throttling from Emailit's rate limit headers, queue and retries with idempotency keys, email log with delivery status, WooCommerce, form and user integrations.

== Upgrade Notice ==

= 2.0.3 =
The c:form_submitted event now carries only the fields you list for each form. If your automations use form fields, list them under Emailit > Integrations.

= 2.0.2 =
Form password, payment and captcha fields are left out, and queued attachments are stored encoded.

= 2.0.1 =
Updating from 1.x keeps customers' newsletter consent for Emailit for WooCommerce to import.

= 2.0.0 =
WooCommerce store sync moves to a dedicated extension, Emailit for WooCommerce. WooCommerce emails are still sent and tagged.

= 1.1.0 =
WooCommerce back in stock emails, email consent synced both ways, and Emailit coupon codes as WooCommerce coupons.

= 1.0.0 =
First release.
