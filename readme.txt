=== EmailZap ===
Contributors: grooveline
Tags: smtp, mail, email
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A lightweight and secure plugin that switches your WordPress email sending to SMTP.
Configure your SMTP server easily from the admin panel.

== Description ==
EmailZap is a simple and lightweight plugin that replaces WordPress's default mail sending with SMTP.
You can easily configure SMTP host, port, encryption method, authentication, username, and password from the admin settings page.

The SMTP password is encrypted (AES-256-GCM, with a key derived from your site's AUTH_SALT) before it is saved to the database.
The saved password is never shown in the settings page. To keep it, leave the password field blank when you save.

== Installation ==
1. Upload the `emailzap` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to "Settings > EmailZap SMTP" and fill in your SMTP information. Click "Save Changes."

== Frequently Asked Questions ==
= SMTP is not working after setup =
Please double-check your SMTP host, port, encryption, and credentials.
Also ensure your server can connect to the SMTP server (firewall settings, port availability, etc.).

= How do I change or delete the saved password? =
Type a new password to replace it. To delete it, check "Delete the saved password" and save.
If you leave the password field blank, the saved password is kept.

= The settings page says the password could not be decrypted =
The password is encrypted with a key derived from AUTH_SALT in wp-config.php. If those security keys change (for example, after moving the site), the saved password can no longer be read. Enter the password again and save.

== Changelog ==
= 1.0.2 - 2026.12.11 =
* Fix: Saving the settings again without retyping the password encrypted the saved password a second time, so SMTP authentication failed. The settings page no longer outputs the saved password, and passwords affected by this problem are repaired automatically.
* Security: The saved password is now encrypted with AES-256-GCM and a random IV. Existing passwords are converted automatically.
* Added an option to delete the saved password, and a notice when the saved password cannot be decrypted.
* Fix: The settings page title was not displayed.
* Fix: A PHP warning when authentication was enabled without a saved password.
* Fix: An empty SMTP port was saved as 0.
* Confirmed compatibility with WordPress 7.2.

= 1.0.1 - 2026.08.20 =
* Confirmed compatibility with WordPress 7.1.

= 1.0.0 - 2025.07.19 =
* Initial release

== Upgrade Notice ==
= 1.0.2 =
Fixes a bug where saving the settings again broke the saved SMTP password. Affected passwords are repaired automatically. Recommended for all users.
