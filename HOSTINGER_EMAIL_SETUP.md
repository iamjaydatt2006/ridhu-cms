# Outgoing email (SMTP) on Hostinger

Ridhu CMS sends these emails:
- password reset links and the "your password was changed" confirmation;
- replies to contact-form messages;
- newsroom notifications (assignments, mentions, reviews), if staff chose email;
- backup notifications for administrators.

Without SMTP, the CMS uses PHP `mail()`. On shared hosting that mail often lands in spam, is rate-limited or is
disabled. Set up SMTP with a real mailbox.

## Hostinger Email

1. In hPanel, open **Emails** and create a mailbox on your domain, for example `news@your-domain.com`. Note its
   password. This is the mailbox password, not your hPanel password.
2. In the Ridhu CMS admin, open **System → Hosting & Server → Email (SMTP)** and enter:

   | Field | Value |
   |---|---|
   | SMTP server | `smtp.hostinger.com` |
   | Encryption | SSL (port 465) |
   | Port | `465` |
   | Username | the full mailbox address, `news@your-domain.com` |
   | Password | the mailbox password |
   | Sender address | the same mailbox address |
   | Sender name | your site name (optional) |

   If SSL on port 465 fails, use **TLS / STARTTLS** on port **587**.
3. **Save email settings**, then **Send test email** to your own address. The page reports whether the mail server
   accepted the message. Check the inbox and the spam folder.

Hostinger only accepts mail whose sender is the mailbox you sign in with. Keep the sender address and the username
the same.

## Other SMTP providers

Any SMTP service works. Use the values your provider gives you. Common ones:

| Provider | Server | Port / encryption | Username |
|---|---|---|---|
| Google Workspace / Gmail | `smtp.gmail.com` | 587 TLS | the full address (with an app password) |
| Microsoft 365 | `smtp.office365.com` | 587 TLS | the full address |
| Brevo | `smtp-relay.brevo.com` | 587 TLS | your Brevo SMTP login |
| SendGrid | `smtp.sendgrid.net` | 587 TLS | `apikey` (the password is the API key) |
| Amazon SES | `email-smtp.<region>.amazonaws.com` | 587 TLS | the SMTP credentials from SES |

## Where the settings are stored

The settings are saved in `config/mail.php` with mode 640:
- The folder is denied to the web.
- The file is not in the database, so the password is never part of a backup or a database export.
- The file is never shipped in a release or overwritten by an update.

The admin never shows the password again. Leave the field empty to keep it.

Without `config/mail.php`, the CMS reads a `'mail'` block in `config/config.php`, if you prefer to edit that file
(see `config/config.sample.php`). **Remove these settings** in the admin deletes `config/mail.php`.

## Deliverability

To keep mail out of spam folders, your domain needs SPF, DKIM and DMARC DNS records for the service that sends the
mail. When the domain uses Hostinger's nameservers and Hostinger Email, hPanel shows the recommended records under
Emails. For another provider, add the records it gives you.

## Troubleshooting

| Message | Cause |
|---|---|
| "Could not connect to the SMTP server" | Wrong server name or port, or the host blocks that outgoing port. Try 587 with TLS. |
| "did not accept the user name and password (535 …)" | Wrong username or password. On Hostinger use the full mailbox address and the mailbox password. |
| "The TLS connection … could not be established" | Use the encryption that matches the port: SSL with 465, TLS with 587. |
| The test is accepted but nothing arrives | Check spam, the sender address (it must be the mailbox), and the SPF/DKIM records. |
