=== Google Drive Upload ===
Contributors: riseweb
Tags: google drive, upload, oauth, file upload, shortcode
Requires at least: 5.8
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let visitors enter their email and upload a file. The file is saved to a folder
(named from the email) inside the site owner's Google Drive, using OAuth 2.0.

== Description ==

This simple plugin adds a shortcode:

    [google-drive-upload]

When placed on a page it shows an email field. After a visitor enters a valid
email address, a popup opens where they can upload a file. The file is uploaded
into a folder in *your* Google Drive. The folder name is the part of the email
before the "@" (for example, john.smith@example.com uses a folder named
"john.smith"). If that folder already exists it is reused.

Only the website administrator connects Google Drive, using Google OAuth 2.0.
No Gmail password is ever requested or stored. All Google credentials stay on
the server and are never exposed to the browser.

Flow:

    Visitor (email + file) -> WordPress -> Google Drive API -> Your Google Drive

== Features ==

* Simple [google-drive-upload] shortcode.
* Email validation on the browser AND on the server.
* Clean, responsive popup/modal (no frameworks, no jQuery).
* Google OAuth 2.0 connect flow with a "Test Connection" button.
* One folder per visitor email; existing folders are reused.
* Server-side validation of file type and size.
* Temporary server files are deleted after a successful upload.
* CSS/JS load only on pages that use the shortcode.

== Installation ==

1. Upload the `google-drive-upload` folder to `/wp-content/plugins/`, or install
   the ZIP via Plugins -> Add New Plugin -> Upload Plugin.
2. Activate the plugin through the "Plugins" menu in WordPress.
3. Set up Google (see "Google setup" below).
4. Go to Settings -> Google Drive Upload, enter your Client ID and Client
   Secret, and click "Save Settings".
5. Click "Connect Google Drive" and approve access to your Google account.
6. Click "Test Google Drive Connection" to confirm it works.
7. Add the shortcode `[google-drive-upload]` to any page.

== Google setup ==

You need a free Google Cloud project with the Drive API enabled and OAuth
credentials. Step by step:

1. Go to the Google Cloud Console: https://console.cloud.google.com/
2. Create a new project (top bar -> project selector -> New Project).
3. In "APIs & Services" -> "Library", search for "Google Drive API" and enable it.
4. In "APIs & Services" -> "OAuth consent screen":
   * Choose "External" (or "Internal" for a Workspace account).
   * Fill in the app name and your email, then save.
   * Add your Google account as a "Test user" while the app is in testing.
5. In "APIs & Services" -> "Credentials" -> "Create Credentials" ->
   "OAuth client ID":
   * Application type: "Web application".
   * Under "Authorized redirect URIs", add the exact Redirect URI shown on the
     plugin settings page. It looks like:

     https://your-site.com/wp-admin/options-general.php?page=google-drive-upload&gdu_action=oauth-callback

   * Click "Create".
6. Copy the "Client ID" and "Client Secret".
7. In WordPress, go to Settings -> Google Drive Upload, paste the Client ID and
   Client Secret, and click "Save Settings".
8. Click "Connect Google Drive" and approve access. You will be redirected back
   and the plugin will store a refresh token automatically.

Do NOT enter your Gmail password anywhere. Authentication is done entirely
through Google OAuth.

== Usage ==

Add this shortcode to any page or post:

    [google-drive-upload]

A visitor enters their email, clicks "Continue", chooses a file in the popup,
and clicks "Upload File". The file appears in your Google Drive inside a folder
named after their email prefix.

== Allowed files and size ==

By default these file types are allowed: pdf, doc, docx, xls, xlsx, jpg, jpeg,
png, txt. The maximum size is 10 MB. Both can be changed near the top of
`includes/class-google-drive-upload.php`.

== Frequently Asked Questions ==

= Where are files stored? =
In the root ("My Drive") of the Google account you connected, inside a folder
named after the visitor's email prefix.

= Does the visitor need a Google account? =
No. Only the site administrator connects Google Drive once.

= Is my Gmail password used? =
Never. The plugin only uses Google OAuth 2.0 (Client ID, Client Secret and a
refresh token).

== Changelog ==

= 1.0.0 =
* First release.
