-- Drops the mail log of the Mailer module (the module creates the table itself on the first use of the queue).
DROP TABLE IF EXISTS mailer_messages;
DROP TABLE IF EXISTS mailer_templates;
-- Marketing subscribers (together with the proof of consent: drop them only deliberately!)
DROP TABLE IF EXISTS mailer_subscribers;
DROP TABLE IF EXISTS mailer_campaign_recipients;
DROP TABLE IF EXISTS mailer_campaigns;
-- Optional: remove the settings of the module (after this the mail goes as if the module were absent)
DELETE FROM settings WHERE setting_key IN ('mail.driver', 'mailer.driver', 'mailer.queue', 'mailer.mk.optin', 'mailer.mk.form_footer', 'mailer.mk.form_checkout', 'mailer.mk.form_register', 'mailer.mk.per_minute', 'mailer.mk.per_day', 'mailer.mk.webhook_secret', 'mailer.mk.sendgrid_key', 'mailer.mk.ts_on', 'mailer.mk.ts_site', 'mailer.mk.ts_secret');
