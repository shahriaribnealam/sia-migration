
# SIA Migration

A powerful WordPress plugin to back up your full website, database, media files, themes, and plugins with no size limit. Download your backups and move your site to a new host using a single installer file.

## Author

- **Name:** Shahriar Ibne Alam (SIA)
- **Website:** [https://www.shahriaribnealam.dev](https://www.shahriaribnealam.dev)

## Requirements

- **WordPress:** 5.2 or later
- **PHP:** 7.2 or later

## How It Works

- **No time or size limits:** Every job runs in short steps (about 20 seconds each), so PHP execution time limits, memory limits, and upload limits won't stop the process. Larger websites simply take more steps.
- **Secure backup storage:** Backups are stored in `wp-content/sia-migration-backups` (web access blocked) as `.siapkg` files.
- **Smart compression:** Text files and the database are compressed, while images and videos are stored as they are.
- **Automatic continuation:** If you close the browser tab, simply open the SIA Migration page again, and the backup process will continue.

## Move a Site to a New Host

Follow these steps to migrate your website to a new hosting provider:

1. Go to **SIA Migration → Full Site**, tick the **Full Site** option, click **Create Backup**, and download the backup file.
2. Click **Download installer.php**.
3. On your new host, create an empty database and database user.
4. Upload `installer.php` to the `public_html` directory. Upload the backup file as well, or upload it directly through the installer.
5. Open `https://new-domain.com/installer.php`, enter your database details, and click **Install**.

   SIA Migration automatically updates website URLs and server paths throughout the database, safely handling serialized data.

6. Click **Delete Installer Files** and log in using your old WordPress username and password.

## Restore on the Same Site

To restore a backup on the same website:

1. Upload a `.siapkg` backup file through **Section 4**, or copy it via FTP into `wp-content/sia-migration-backups`.
2. Click **Restore Here**.

## Notes

- **Slow or strict hosting environments:** Add the following line to your `wp-config.php` file to use shorter processing steps:

  ```php
  define( 'SIA_MIGRATION_STEP_SECONDS', 10 );
  ```

- **Multisite support:** Multisite networks can be backed up and restored on the same domain. Moving a multisite network to a new domain is not supported.

- **Nginx servers:** The `.htaccess` protection does not apply to Nginx servers. Backup filenames contain a random component to make them difficult to guess. Delete backup files from your server after downloading them.

## License

GPL-2.0-or-later

---

**Developed by [Shahriar Ibne Alam (SIA)](https://www.shahriaribnealam.dev)**
