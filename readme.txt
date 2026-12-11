=== SIA Migration ===
Requires at least: 5.2
Requires PHP: 7.2
Stable tag: 1.0.0
License: GPLv2 or later

Back up the full site, database, media, themes or plugins with no size limit, download it, and move the site to a new host with one installer file.

== How it works ==

* Every job runs in short steps (about 20 seconds each), so PHP time limits, memory limits
  and upload limits never stop it. A bigger site just takes more steps.
* Backups are stored in wp-content/sia-migration-backups (web access blocked) as .siapkg files.
  Text files and the database are compressed; images and videos are stored as they are.
* If the browser tab is closed, open the SIA Migration page again and the backup continues.

== Move a site to a new host ==

1. SIA Migration → tick "Full site" → Create backup → Download.
2. Click "Download installer.php".
3. On the new host create an empty database + user.
4. Upload installer.php to public_html (the backup file too, or upload it from inside the installer).
5. Open https://new-domain.com/installer.php, enter the database details, click Install.
   URLs and server paths are changed everywhere in the database (serialized data is handled safely).
6. Click "Delete installer files". Log in with the old username and password.

== Restore on the same site ==

Upload a .siapkg file in section 4 (or copy it by FTP into wp-content/sia-migration-backups),
then click "Restore here".

== Notes ==

* Slow or strict hosts: add define( 'SIA_MIGRATION_STEP_SECONDS', 10 ); to wp-config.php for shorter steps.
* Multisite networks can be backed up and restored on the same domain; moving a multisite to a new domain is not supported.
* On Nginx servers the .htaccess protection does not apply; backup file names contain a random part so they cannot be guessed. Delete backups from the server after downloading them.
