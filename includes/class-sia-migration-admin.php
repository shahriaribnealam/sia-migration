<?php
/**
 * Admin screen, AJAX endpoints, downloads, uploads and restore launcher.
 *
 * @package SIA_Migration
 */

defined( 'ABSPATH' ) || exit;

class SIA_Migration_Admin {

	const CAP = 'manage_options';

	public static function init() {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		foreach ( array( 'start', 'step', 'cancel', 'delete', 'upload', 'restore', 'list' ) as $a ) {
			add_action( 'wp_ajax_sia_migration_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_post_sia_migration_download', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_sia_migration_installer', array( __CLASS__, 'download_installer' ) );
	}

	public static function menu() {
		add_menu_page(
			'SIA Migration',
			'SIA Migration',
			self::CAP,
			'sia-migration',
			array( __CLASS__, 'page' ),
			'dashicons-migrate',
			80
		);
	}

	public static function page_url() {
		return is_multisite() ? network_admin_url( 'admin.php?page=sia-migration' ) : admin_url( 'admin.php?page=sia-migration' );
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'sia-migration' ) ) {
			return;
		}
		wp_enqueue_style( 'sia-migration', SIA_MIGRATION_URL . 'assets/admin.css', array(), SIA_MIGRATION_VERSION );
		wp_enqueue_script( 'sia-migration', SIA_MIGRATION_URL . 'assets/admin.js', array(), SIA_MIGRATION_VERSION, true );
		wp_localize_script(
			'sia-migration',
			'SIAMigration',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'sia-migration' ),
				'activeJob' => SIA_Migration_Backup::active_job(),
				'chunk'     => self::chunk_size(),
				'i18n'      => array(
					'confirmDelete'  => __( 'Delete this backup from the server? This cannot be undone.', 'sia-migration' ),
					'confirmCancel'  => __( 'Stop this backup? The unfinished file will be deleted.', 'sia-migration' ),
					'confirmRestore' => __( "Restore this backup on THIS site?\n\nEverything in the backup will overwrite what is here now (database tables and files). Make sure you have a backup of the current site.", 'sia-migration' ),
					'retrying'       => __( 'Connection problem, retrying…', 'sia-migration' ),
					'failed'         => __( 'Failed:', 'sia-migration' ),
					'uploading'      => __( 'Uploading', 'sia-migration' ),
					'uploaded'       => __( 'Upload complete.', 'sia-migration' ),
					'notScpkg'       => __( 'Please choose a .siapkg backup file made by SIA Migration.', 'sia-migration' ),
					'chooseOne'      => __( 'Choose at least one thing to back up.', 'sia-migration' ),
					'downloaded'     => __( 'Downloaded? You can now delete it from the server.', 'sia-migration' ),
				),
			)
		);
	}

	/** Largest upload chunk the server accepts, capped at 8 MB. */
	public static function chunk_size() {
		$limits = array( 8 * 1048576 );
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $k ) {
			$v = SIA_Util::to_bytes( ini_get( $k ) );
			if ( $v > 0 ) {
				$limits[] = $v - 65536;
			}
		}
		return max( 262144, min( $limits ) );
	}

	private static function check() {
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( 'sia-migration', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied. Reload the page and try again.', 'sia-migration' ) ), 403 );
		}
	}

	private static function run( $callback ) {
		self::check();
		try {
			wp_send_json_success( call_user_func( $callback ) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		} catch ( Error $e ) {
			wp_send_json_error( array( 'message' => 'PHP error: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' ) );
		}
	}

	public static function ajax_start() {
		self::run(
			function () {
				$parts = isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array();
				$ex    = isset( $_POST['excludes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['excludes'] ) ) : '';
				update_option( 'sia_migration_last_parts', $parts, false );
				update_option( 'sia_migration_excludes', $ex, false );
				return SIA_Migration_Backup::start( $parts, $ex );
			}
		);
	}

	public static function ajax_step() {
		self::run(
			function () {
				$id = isset( $_POST['id'] ) ? preg_replace( '/[^a-z0-9]/', '', wp_unslash( $_POST['id'] ) ) : '';
				return SIA_Migration_Backup::step( $id );
			}
		);
	}

	public static function ajax_cancel() {
		self::run(
			function () {
				SIA_Migration_Backup::cancel( isset( $_POST['id'] ) ? wp_unslash( $_POST['id'] ) : '' );
				return true;
			}
		);
	}

	public static function ajax_delete() {
		self::run(
			function () {
				if ( ! SIA_Migration_Backup::delete( isset( $_POST['file'] ) ? wp_unslash( $_POST['file'] ) : '' ) ) {
					throw new Exception( __( 'The file could not be deleted.', 'sia-migration' ) );
				}
				return true;
			}
		);
	}

	public static function ajax_list() {
		self::run(
			function () {
				ob_start();
				self::backups_table();
				return array( 'html' => ob_get_clean() );
			}
		);
	}

	/**
	 * Receives one chunk of an uploaded backup. Chunks keep every request
	 * below the server's upload limit, so any size of file can be uploaded.
	 */
	public static function ajax_upload() {
		self::run(
			function () {
				$uid    = isset( $_POST['uid'] ) ? preg_replace( '/[^a-z0-9]/', '', wp_unslash( $_POST['uid'] ) ) : '';
				$offset = isset( $_POST['offset'] ) ? (float) $_POST['offset'] : 0;
				$total  = isset( $_POST['total'] ) ? (float) $_POST['total'] : 0;
				$name   = isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '';
				if ( ! $uid || empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) {
					throw new Exception( __( 'Upload failed: no data received. The server may block uploads of this size.', 'sia-migration' ) );
				}
				$part = SIA_Migration_Backup::dir() . '/.upload-' . $uid . '.part';
				clearstatcache();
				$have = is_file( $part ) ? (float) filesize( $part ) : 0;
				if ( $offset > $have ) {
					return array( 'offset' => $have ); // ask the browser to resend from here.
				}
				$out = fopen( $part, 'c+b' );
				ftruncate( $out, (int) $offset );
				fseek( $out, 0, SEEK_END );
				$in = fopen( $_FILES['chunk']['tmp_name'], 'rb' );
				stream_copy_to_stream( $in, $out );
				fclose( $in );
				fclose( $out );
				clearstatcache();
				$have = (float) filesize( $part );
				if ( $have < $total ) {
					return array( 'offset' => $have );
				}

				// Complete: check it is a SIA Migration file, then move it next to the other backups.
				try {
					SIA_Archive_Reader::read_manifest( $part );
				} catch ( Exception $e ) {
					@unlink( $part );
					throw $e;
				}
				$base = preg_replace( '/\.siapkg$/i', '', $name );
				$base = preg_replace( '/[^A-Za-z0-9._-]+/', '-', $base );
				$base = $base ? $base : 'uploaded-backup';
				$file = $base . '.siapkg';
				$i    = 1;
				while ( file_exists( SIA_Migration_Backup::dir() . '/' . $file ) ) {
					$file = $base . '-' . ( ++$i ) . '.siapkg';
				}
				rename( $part, SIA_Migration_Backup::dir() . '/' . $file );
				return array(
					'offset' => $have,
					'done'   => true,
					'file'   => $file,
				);
			}
		);
	}

	/** Puts the installer into the WordPress folder and returns its one-time URL. */
	public static function ajax_restore() {
		self::run(
			function () {
				$path = SIA_Migration_Backup::path( isset( $_POST['file'] ) ? wp_unslash( $_POST['file'] ) : '' );
				if ( ! $path ) {
					throw new Exception( __( 'Backup file not found.', 'sia-migration' ) );
				}
				SIA_Archive_Reader::read_manifest( $path ); // validates the file.

				$root = SIA_Migration_Backup::abspath();
				$key  = SIA_Util::random( 32 );
				$conf = array(
					'key_hash' => hash( 'sha256', $key ),
					'secret'   => SIA_Util::random( 32 ),
					'work'     => 'sia-work-' . SIA_Util::random( 12 ),
					'archive'  => $path,
					'created'  => time(),
				);
				if ( false === file_put_contents( $root . '/sia-installer.php', self::build_installer() ) ) {
					throw new Exception( __( 'Cannot write sia-installer.php into the WordPress folder. Check folder permissions.', 'sia-migration' ) );
				}
				file_put_contents( $root . '/sia-installer-config.php', "<?php exit; ?>\n" . wp_json_encode( $conf ) );
				return array( 'url' => site_url( 'sia-installer.php?key=' . $key ) );
			}
		);
	}

	/** Builds installer.php: the installer template with the engine embedded. */
	public static function build_installer() {
		$tpl    = file_get_contents( SIA_MIGRATION_DIR . 'installer/installer.php' );
		$engine = file_get_contents( SIA_MIGRATION_DIR . 'includes/sia-engine.php' );
		$engine = preg_replace( '/^<\?php\s*/', '', $engine );
		$start  = strpos( $tpl, '/*SIA_ENGINE_START*/' );
		$end    = strpos( $tpl, '/*SIA_ENGINE_END*/' );
		$out    = substr( $tpl, 0, $start ) . $engine . "\n" . substr( $tpl, $end + strlen( '/*SIA_ENGINE_END*/' ) );
		return str_replace( '{{SIA_MIGRATION_VERSION}}', SIA_MIGRATION_VERSION, $out );
	}

	public static function download_installer() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'sia_migration_installer' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'sia-migration' ) );
		}
		$php = self::build_installer();
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="installer.php"' );
		header( 'Content-Length: ' . strlen( $php ) );
		echo $php; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/** Streams a backup to the browser. Supports resuming (HTTP Range). */
	public static function download() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'sia_migration_download' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'sia-migration' ) );
		}
		$path = SIA_Migration_Backup::path( isset( $_GET['file'] ) ? wp_unslash( $_GET['file'] ) : '' );
		if ( ! $path ) {
			wp_die( esc_html__( 'Backup file not found.', 'sia-migration' ) );
		}
		SIA_Util::prepare_request();
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$size  = (float) filesize( $path );
		$start = 0;
		$end   = $size - 1;
		if ( isset( $_SERVER['HTTP_RANGE'] ) && preg_match( '/bytes=(\d*)-(\d*)/', wp_unslash( $_SERVER['HTTP_RANGE'] ), $m ) ) {
			if ( '' !== $m[1] ) {
				$start = (float) $m[1];
				$end   = '' !== $m[2] ? min( (float) $m[2], $size - 1 ) : $size - 1;
			} elseif ( '' !== $m[2] ) {
				$start = max( 0, $size - (float) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . sprintf( '%.0f-%.0f/%.0f', $start, $end, $size ) );
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . sprintf( '%.0f', $end - $start + 1 ) );
		header( 'X-Accel-Buffering: no' );

		$fh = fopen( $path, 'rb' );
		fseek( $fh, (int) $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) && ! connection_aborted() ) {
			$chunk = fread( $fh, (int) min( 1048576, $left ) );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput
			$left -= strlen( $chunk );
			flush();
		}
		fclose( $fh );
		exit;
	}

	private static function parts_text( $parts ) {
		$labels = SIA_Migration_Backup::part_labels();
		if ( 5 === count( (array) $parts ) ) {
			return '<strong>' . esc_html__( 'Full site', 'sia-migration' ) . '</strong>';
		}
		$out = array();
		foreach ( (array) $parts as $p ) {
			if ( isset( $labels[ $p ] ) ) {
				$out[] = $labels[ $p ];
			}
		}
		return esc_html( implode( ', ', $out ) );
	}

	public static function backups_table() {
		$list = SIA_Migration_Backup::list_backups();
		if ( ! $list ) {
			echo '<p class="sc-empty">' . esc_html__( 'No backups on the server yet.', 'sia-migration' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped sc-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Backup', 'sia-migration' ) . '</th><th>' . esc_html__( 'Contains', 'sia-migration' ) . '</th><th>' . esc_html__( 'Size', 'sia-migration' ) . '</th><th>' . esc_html__( 'Created', 'sia-migration' ) . '</th><th class="sc-actions-col">' . esc_html__( 'Actions', 'sia-migration' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $list as $b ) {
			$dl = wp_nonce_url( admin_url( 'admin-post.php?action=sia_migration_download&file=' . rawurlencode( $b['file'] ) ), 'sia_migration_download' );
			echo '<tr data-file="' . esc_attr( $b['file'] ) . '">';
			echo '<td class="sc-file"><code>' . esc_html( $b['file'] ) . '</code>';
			if ( ! empty( $b['site_url'] ) ) {
				echo '<br><span class="description">' . esc_html( $b['site_url'] ) . '</span>';
			}
			if ( ! empty( $b['error'] ) ) {
				echo '<br><span class="sc-error">' . esc_html( $b['error'] ) . '</span>';
			}
			if ( ! empty( $b['skipped'] ) ) {
				/* translators: %d: number of files */
				echo '<br><details><summary class="sc-warn">' . esc_html( sprintf( _n( '%d unreadable file was skipped', '%d unreadable files were skipped', count( $b['skipped'] ), 'sia-migration' ), count( $b['skipped'] ) ) ) . '</summary><pre>' . esc_html( implode( "\n", $b['skipped'] ) ) . '</pre></details>';
			}
			echo '</td>';
			echo '<td>' . self::parts_text( isset( $b['parts'] ) ? $b['parts'] : array() ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( size_format( $b['size'], 2 ) ) . '</td>';
			echo '<td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $b['created'] ) ) . '</td>';
			echo '<td class="sc-actions">';
			echo '<a class="button button-primary sc-download" href="' . esc_url( $dl ) . '"><span class="dashicons dashicons-download"></span> ' . esc_html__( 'Download', 'sia-migration' ) . '</a> ';
			echo '<button type="button" class="button sc-restore">' . esc_html__( 'Restore here', 'sia-migration' ) . '</button> ';
			echo '<button type="button" class="button sc-delete"><span class="dashicons dashicons-trash"></span> ' . esc_html__( 'Delete', 'sia-migration' ) . '</button>';
			echo '<div class="sc-row-note" hidden></div>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function free_space() {
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( SIA_Migration_Backup::dir() ) : false;
		return false === $free ? '' : size_format( $free, 1 );
	}

	public static function page() {
		$last     = get_option( 'sia_migration_last_parts', SIA_Migration_Backup::PARTS );
		$excludes = get_option( 'sia_migration_excludes', '' );
		$labels   = SIA_Migration_Backup::part_labels();
		$full     = 5 === count( $last );
		$inst_url = wp_nonce_url( admin_url( 'admin-post.php?action=sia_migration_installer' ), 'sia_migration_installer' );
		$free     = self::free_space();
		?>
		<div class="wrap sia-migration">
			<h1><span class="dashicons dashicons-migrate"></span> SIA Migration <span class="sc-sub"><?php esc_html_e( 'Backup & Restore', 'sia-migration' ); ?></span></h1>

			<div class="sc-grid">
				<div class="sc-card" id="sc-create">
					<h2><?php esc_html_e( '1. Create a backup', 'sia-migration' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Choose what to include. There is no size limit: big sites simply take longer.', 'sia-migration' ); ?></p>

					<label class="sc-choice sc-full">
						<input type="checkbox" id="sc-full" <?php checked( $full ); ?>>
						<span><strong><?php esc_html_e( 'Full site', 'sia-migration' ); ?></strong> — <?php esc_html_e( 'everything: database, media, themes, plugins and WordPress files. Use this to move the site to a new host.', 'sia-migration' ); ?></span>
					</label>
					<div class="sc-parts">
						<?php foreach ( $labels as $key => $label ) : ?>
							<label class="sc-choice">
								<input type="checkbox" name="parts[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $last, true ) ); ?>>
								<span><?php echo esc_html( $label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>

					<details class="sc-advanced">
						<summary><?php esc_html_e( 'Exclude files or folders (optional)', 'sia-migration' ); ?></summary>
						<p class="description"><?php esc_html_e( 'One path per line, relative to the WordPress folder, e.g. wp-content/uploads/big-videos', 'sia-migration' ); ?></p>
						<textarea id="sc-excludes" rows="4" class="large-text code"><?php echo esc_textarea( $excludes ); ?></textarea>
					</details>

					<p class="sc-buttons">
						<button type="button" class="button button-primary button-hero" id="sc-start"><?php esc_html_e( 'Create backup', 'sia-migration' ); ?></button>
						<?php if ( $free ) : ?>
							<span class="description">
							<?php
							/* translators: %s: free disk space */
							echo esc_html( sprintf( __( 'Free disk space: %s', 'sia-migration' ), $free ) );
							?>
							</span>
						<?php endif; ?>
					</p>

					<div id="sc-progress" hidden>
						<div class="sc-bar"><div class="sc-bar-fill"></div></div>
						<div class="sc-progress-line">
							<span class="sc-percent">0%</span>
							<span class="sc-message"></span>
							<span class="sc-elapsed"></span>
						</div>
						<p class="description"><?php esc_html_e( 'Keep this page open until the backup is finished. If you close it, come back and the backup continues where it stopped.', 'sia-migration' ); ?></p>
						<button type="button" class="button" id="sc-cancel"><?php esc_html_e( 'Cancel', 'sia-migration' ); ?></button>
					</div>
					<div id="sc-notice" hidden></div>
				</div>

				<div class="sc-card" id="sc-backups">
					<h2><?php esc_html_e( '2. Backups on this server', 'sia-migration' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Download a backup to your computer, then delete it from the server to free space.', 'sia-migration' ); ?></p>
					<div id="sc-list"><?php self::backups_table(); ?></div>
				</div>

				<div class="sc-card" id="sc-migrate">
					<h2><?php esc_html_e( '3. Move the site to a new host', 'sia-migration' ); ?></h2>
					<ol class="sc-steps">
						<li><?php esc_html_e( 'Create a Full site backup above and download it.', 'sia-migration' ); ?></li>
						<li>
							<?php esc_html_e( 'Download the installer:', 'sia-migration' ); ?>
							<a class="button" href="<?php echo esc_url( $inst_url ); ?>"><span class="dashicons dashicons-media-code"></span> <?php esc_html_e( 'Download installer.php', 'sia-migration' ); ?></a>
						</li>
						<li><?php esc_html_e( 'On the new host, create an empty database (name, user, password) in your hosting panel.', 'sia-migration' ); ?></li>
						<li><?php esc_html_e( 'Upload installer.php to the folder where the site should live (usually public_html). You can upload the backup file there too, or upload it from inside the installer — any size works.', 'sia-migration' ); ?></li>
						<li><?php esc_html_e( 'Open https://your-new-domain.com/installer.php in the browser, enter the database details and click Install. The new site URL is detected automatically and all links are updated.', 'sia-migration' ); ?></li>
						<li><?php esc_html_e( 'When it is finished, click "Delete installer files". Log in with the same username and password as the old site.', 'sia-migration' ); ?></li>
					</ol>
				</div>

				<div class="sc-card" id="sc-upload">
					<h2><?php esc_html_e( '4. Restore a backup on this site', 'sia-migration' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Upload a .siapkg backup (from this or another site) of any size. It appears in the list above; then click "Restore here".', 'sia-migration' ); ?></p>
					<p>
						<input type="file" id="sc-file" accept=".siapkg">
						<button type="button" class="button" id="sc-upload-btn"><?php esc_html_e( 'Upload', 'sia-migration' ); ?></button>
					</p>
					<div id="sc-upload-progress" hidden>
						<div class="sc-bar"><div class="sc-bar-fill"></div></div>
						<div class="sc-progress-line"><span class="sc-percent">0%</span> <span class="sc-message"></span></div>
					</div>
					<p class="description">
						<?php
						/* translators: %s: folder path */
						echo esc_html( sprintf( __( 'Tip: you can also copy .siapkg files by FTP into %s', 'sia-migration' ), str_replace( SIA_Migration_Backup::abspath(), '', str_replace( '\\', '/', SIA_Migration_Backup::dir() ) ) ) );
						?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}
}
