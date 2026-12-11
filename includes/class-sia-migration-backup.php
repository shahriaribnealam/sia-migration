<?php
/**
 * Backup jobs: create a .siapkg package in small, resumable steps.
 *
 * @package SIA_Migration
 */

defined( 'ABSPATH' ) || exit;

class SIA_Migration_Backup {

	const PARTS = array( 'database', 'media', 'themes', 'plugins', 'core' );

	/** Folder that holds backups. Protected against direct web access. */
	public static function dir() {
		$dir = WP_CONTENT_DIR . '/sia-migration-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		SIA_Util::protect_dir( $dir );
		return $dir;
	}

	public static function abspath() {
		return rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
	}

	/** Path relative to ABSPATH, or false when the folder is outside it. */
	public static function rel( $path ) {
		$path = rtrim( str_replace( '\\', '/', $path ), '/' );
		$root = self::abspath();
		if ( $path === $root ) {
			return '';
		}
		if ( 0 === strpos( $path, $root . '/' ) ) {
			return substr( $path, strlen( $root ) + 1 );
		}
		return false;
	}

	public static function part_labels() {
		return array(
			'database' => __( 'Database', 'sia-migration' ),
			'media'    => __( 'Media files (uploads)', 'sia-migration' ),
			'themes'   => __( 'Themes', 'sia-migration' ),
			'plugins'  => __( 'Plugins', 'sia-migration' ),
			'core'     => __( 'WordPress core & all other files', 'sia-migration' ),
		);
	}

	/** Folders to archive for the chosen parts, relative to ABSPATH. */
	private static function roots( array $parts ) {
		if ( in_array( 'core', $parts, true ) ) {
			return array( '' ); // everything under ABSPATH.
		}
		$map   = array(
			'media'   => wp_upload_dir( null, false )['basedir'],
			'themes'  => get_theme_root(),
			'plugins' => WP_PLUGIN_DIR,
		);
		$roots = array();
		foreach ( $map as $part => $dir ) {
			if ( in_array( $part, $parts, true ) ) {
				$rel = self::rel( $dir );
				if ( false === $rel ) {
					throw new Exception( sprintf( 'The %s folder is outside the WordPress folder and cannot be backed up.', $part ) );
				}
				$roots[] = $rel;
			}
		}
		if ( in_array( 'plugins', $parts, true ) && is_dir( WPMU_PLUGIN_DIR ) && false !== self::rel( WPMU_PLUGIN_DIR ) ) {
			$roots[] = self::rel( WPMU_PLUGIN_DIR );
		}
		return $roots;
	}

	private static function default_excludes() {
		$list = array( self::rel( self::dir() ) );
		foreach ( array( 'cache', 'upgrade', 'upgrade-temp-backup', 'ai1wm-backups', 'backups-dup-lite', 'backups-dup-pro', 'updraft', 'wpvividbackups', 'backup-db', 'uploads/backwpup-logs' ) as $d ) {
			$list[] = self::rel( WP_CONTENT_DIR . '/' . $d );
		}
		return array_filter(
			$list,
			function ( $v ) {
				return false !== $v && '' !== $v;
			}
		);
	}

	private static function state_file( $id ) {
		return self::dir() . '/.job-' . $id . '.json';
	}

	private static function tmp_dir( $id ) {
		return self::dir() . '/.tmp-' . $id;
	}

	public static function active_job() {
		$id = get_option( 'sia_migration_active_job' );
		if ( $id && is_file( self::state_file( $id ) ) ) {
			return $id;
		}
		return null;
	}

	/**
	 * Starts a backup job.
	 *
	 * @param string[] $parts    Any of PARTS.
	 * @param string   $excludes Extra paths to skip, one per line, relative to the WordPress folder.
	 */
	public static function start( array $parts, $excludes = '' ) {
		global $wpdb;

		$parts = array_values( array_intersect( self::PARTS, $parts ) );
		if ( ! $parts ) {
			throw new Exception( __( 'Choose at least one thing to back up.', 'sia-migration' ) );
		}
		if ( self::active_job() ) {
			throw new Exception( __( 'Another backup is already running. Wait for it or cancel it.', 'sia-migration' ) );
		}

		$id  = SIA_Util::random( 12 );
		$tmp = self::tmp_dir( $id );
		wp_mkdir_p( $tmp );

		$all   = 5 === count( $parts );
		$label = $all ? 'full' : implode( '-', array_map( array( __CLASS__, 'short' ), $parts ) );
		$host  = preg_replace( '/[^a-z0-9.-]+/', '-', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$file  = 'sia-migration-' . $host . '-' . $label . '-' . gmdate( 'Ymd-His' ) . '-' . SIA_Util::random( 10 ) . '.siapkg';

		$has_db    = in_array( 'database', $parts, true );
		$roots     = self::roots( $parts );
		$ex        = self::default_excludes();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $excludes ) as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
			if ( '' !== $line && SIA_Util::safe_rel_path( $line ) ) {
				$ex[] = $line;
			}
		}

		$manifest = array(
			'generator'     => 'SIA Migration',
			'version'       => SIA_MIGRATION_VERSION,
			'created'       => time(),
			'parts'         => $parts,
			'full'          => $all,
			'has_db'        => $has_db,
			'has_files'     => (bool) $roots,
			'roots'         => $roots,
			'site_url'      => get_option( 'siteurl' ),
			'home_url'      => get_option( 'home' ),
			'abspath'       => self::abspath(),
			'table_prefix'  => $wpdb->base_prefix,
			'wp_version'    => get_bloginfo( 'version' ),
			'php_version'   => PHP_VERSION,
			'mysql_version' => $wpdb->db_version(),
			'multisite'     => is_multisite(),
			'site_name'     => get_bloginfo( 'name' ),
		);

		$writer = new SIA_Archive_Writer( $tmp . '/' . $file . '.part' );
		$writer->add_string( 'sia-manifest.json', wp_json_encode( $manifest ) );
		$size = $writer->size();
		$writer->close();

		$state = array(
			'id'        => $id,
			'file'      => $file,
			'parts'     => $parts,
			'manifest'  => $manifest,
			'phase'     => $has_db ? 'db' : 'scan',
			'committed' => $size,
			'excludes'  => array_values( array_unique( $ex ) ),
			'started'   => time(),
			'db'        => null,
			'scan'      => array(
				'stack'     => $roots,
				'list_size' => 0,
				'files'     => 0,
				'bytes'     => 0,
			),
			'files'     => array(
				'list_pos'   => 0,
				'cur'        => null,
				'done_files' => 0,
				'done_bytes' => 0,
				'skipped'    => array(),
			),
		);
		if ( $has_db ) {
			$db          = self::db();
			$state['db'] = SIA_DB_Dumper::init_state( $db, $wpdb->base_prefix );
			$db->close();
			$state['db']['entry_started'] = false;
		}
		SIA_Util::json_write( self::state_file( $id ), $state );
		update_option( 'sia_migration_active_job', $id, false );
		return self::status( $state );
	}

	private static function short( $part ) {
		$map = array(
			'database' => 'db',
			'media'    => 'media',
			'themes'   => 'themes',
			'plugins'  => 'plugins',
			'core'     => 'core',
		);
		return $map[ $part ];
	}

	private static function db() {
		return new SIA_DB( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
	}

	/** Runs the job for one time slice. */
	public static function step( $id ) {
		$file  = self::state_file( $id );
		$state = SIA_Util::json_read( $file );
		if ( ! $state ) {
			throw new Exception( __( 'This backup job no longer exists.', 'sia-migration' ) );
		}

		$lock = fopen( $file . '.lock', 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			return array( 'status' => 'busy' );
		}

		try {
			$budget = SIA_Util::prepare_request();
			$timer  = new SIA_Timer( $budget );
			$tmp    = self::tmp_dir( $id );

			while ( 'done' !== $state['phase'] && ! $timer->expired() ) {
				switch ( $state['phase'] ) {
					case 'db':
						self::phase_db( $state, $timer );
						break;
					case 'scan':
						self::phase_scan( $state, $timer );
						break;
					case 'files':
						self::phase_files( $state, $timer );
						break;
					case 'finalize':
						self::phase_finalize( $state );
						break;
				}
				if ( 'done' !== $state['phase'] ) {
					SIA_Util::json_write( $file, $state );
				}
			}
		} catch ( Exception $e ) {
			flock( $lock, LOCK_UN );
			fclose( $lock );
			throw $e;
		}

		flock( $lock, LOCK_UN );
		fclose( $lock );
		if ( 'done' === $state['phase'] ) {
			@unlink( $file . '.lock' );
			@unlink( $file );
			SIA_Util::rrmdir( $tmp );
			delete_option( 'sia_migration_active_job' );
		}
		return self::status( $state );
	}

	private static function writer( array $state ) {
		return new SIA_Archive_Writer( self::tmp_dir( $state['id'] ) . '/' . $state['file'] . '.part', $state['committed'] );
	}

	private static function phase_db( array &$state, SIA_Timer $timer ) {
		$writer = self::writer( $state );
		if ( empty( $state['db']['entry_started'] ) ) {
			$writer->begin_entry( 'sia-database.sql', 0, time(), SIA_Archive_Writer::F_COMPRESSED );
			$state['db']['entry_started'] = true;
		}
		$db     = self::db();
		$dumper = new SIA_DB_Dumper( $db, $writer );
		$done   = $dumper->step( $state['db'], $timer );
		$db->close();
		if ( $done ) {
			$writer->end_compressed();
			$state['phase'] = $state['manifest']['has_files'] ? 'scan' : 'finalize';
		}
		$state['committed'] = $writer->size();
		$writer->close();
	}

	/** Lists every file to back up into a plain text file, one path per line. */
	private static function phase_scan( array &$state, SIA_Timer $timer ) {
		$root     = self::abspath();
		$list     = self::tmp_dir( $state['id'] ) . '/files.txt';
		$scan     = &$state['scan'];
		$excludes = array_flip( $state['excludes'] );
		$fh       = fopen( $list, 'c' );
		ftruncate( $fh, $scan['list_size'] );
		fseek( $fh, 0, SEEK_END );

		// wp-config.php may live one folder above WordPress.
		if ( 0 === $scan['list_size'] && in_array( '', $state['manifest']['roots'], true ) && ! file_exists( $root . '/wp-config.php' ) && file_exists( dirname( $root ) . '/wp-config.php' ) ) {
			fwrite( $fh, "wp-config.php\n" );
			$scan['files']++;
			$scan['bytes'] += filesize( dirname( $root ) . '/wp-config.php' );
		}

		while ( $scan['stack'] && ! $timer->expired() ) {
			$rel   = array_pop( $scan['stack'] );
			$dir   = '' === $rel ? $root : $root . '/' . $rel;
			$items = @scandir( $dir );
			if ( false === $items ) {
				$state['files']['skipped'][] = $rel . '/ (unreadable folder)';
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$r    = '' === $rel ? $item : $rel . '/' . $item;
				$path = $root . '/' . $r;
				if ( isset( $excludes[ $r ] ) || false !== strpos( $r, "\n" ) || strlen( $r ) > 65000 ) {
					continue;
				}
				if ( '' === $rel && ( preg_match( '/^sia-(installer|work-)/', $item ) || '.siapkg' === substr( $item, -6 ) ) ) {
					continue; // leftovers from a restore.
				}
				if ( is_link( $path ) && is_dir( $path ) ) {
					continue; // avoid loops through linked folders.
				}
				if ( is_dir( $path ) ) {
					$scan['stack'][] = $r;
				} elseif ( is_file( $path ) ) {
					fwrite( $fh, $r . "\n" );
					$scan['files']++;
					$scan['bytes'] += (float) @filesize( $path );
				}
			}
		}
		fflush( $fh );
		$scan['list_size'] = ftell( $fh );
		fclose( $fh );
		if ( ! $scan['stack'] ) {
			$state['phase'] = 'files';
		}
	}

	private static function src( $rel ) {
		$root = self::abspath();
		if ( 'wp-config.php' === $rel && ! file_exists( $root . '/wp-config.php' ) ) {
			return dirname( $root ) . '/wp-config.php';
		}
		return $root . '/' . $rel;
	}

	private static function phase_files( array &$state, SIA_Timer $timer ) {
		$f      = &$state['files'];
		$writer = self::writer( $state );
		$fh     = fopen( self::tmp_dir( $state['id'] ) . '/files.txt', 'rb' );
		fseek( $fh, $f['list_pos'] );

		while ( ! $timer->expired() ) {
			if ( $f['cur'] ) {
				$before = $f['cur']['offset'];
				$done   = $writer->copy_file( $f['cur'], $timer );
				$f['done_bytes'] += $f['cur']['offset'] - $before;
				if ( ! $done ) {
					break;
				}
				$f['cur'] = null;
				$f['done_files']++;
				continue;
			}
			$line = fgets( $fh );
			if ( false === $line ) {
				$state['phase'] = 'finalize';
				break;
			}
			$f['list_pos'] = ftell( $fh );
			$rel           = rtrim( $line, "\n" );
			$src           = self::src( $rel );
			if ( ! is_file( $src ) || ! is_readable( $src ) ) {
				if ( count( $f['skipped'] ) < 200 ) {
					$f['skipped'][] = $rel;
				}
				continue;
			}
			$size = (float) filesize( $src );
			$f['cur'] = array(
				'src'    => $src,
				'size'   => $size,
				'offset' => 0,
				'flags'  => SIA_Util::should_compress( $rel, $size ) ? SIA_Archive_Writer::F_COMPRESSED : 0,
			);
			$writer->begin_entry( $rel, $size, (int) @filemtime( $src ), $f['cur']['flags'] );
		}
		fclose( $fh );
		$state['committed'] = $writer->size();
		$writer->close();
	}

	private static function phase_finalize( array &$state ) {
		$writer = self::writer( $state );
		$writer->finish();
		$size = $writer->size();
		$writer->close();

		$dest = self::dir() . '/' . $state['file'];
		if ( ! @rename( self::tmp_dir( $state['id'] ) . '/' . $state['file'] . '.part', $dest ) ) {
			throw new Exception( __( 'Could not move the finished backup into place.', 'sia-migration' ) );
		}
		$meta = array(
			'file'      => $state['file'],
			'size'      => $size,
			'parts'     => $state['parts'],
			'created'   => $state['manifest']['created'],
			'files'     => $state['files']['done_files'],
			'tables'    => $state['db'] ? count( $state['db']['tables'] ) : 0,
			'skipped'   => $state['files']['skipped'],
			'duration'  => time() - $state['started'],
			'site_url'  => $state['manifest']['home_url'],
		);
		SIA_Util::json_write( $dest . '.json', $meta );
		$state['phase'] = 'done';
		$state['meta']  = $meta;
	}

	public static function status( array $state ) {
		$has_db    = $state['manifest']['has_db'];
		$has_files = $state['manifest']['has_files'];
		$db_share  = $has_db ? ( $has_files ? 25 : 99 ) : 0;
		$scan_end  = $db_share + ( $has_files ? 3 : 0 );
		$progress  = 0;
		$message   = '';

		switch ( $state['phase'] ) {
			case 'db':
				$d        = $state['db'];
				$progress = $db_share * min( 1, $d['rows_done'] / $d['rows_total'] );
				$table    = isset( $d['tables'][ $d['ti'] ] ) ? $d['tables'][ $d['ti'] ] : '';
				/* translators: 1: table name, 2: number, 3: number */
				$message = sprintf( __( 'Exporting database: table %1$s (%2$d of %3$d)', 'sia-migration' ), $table, min( $d['ti'] + 1, count( $d['tables'] ) ), count( $d['tables'] ) );
				break;
			case 'scan':
				$progress = $db_share + 1;
				/* translators: %s: number of files */
				$message = sprintf( __( 'Scanning files: %s found', 'sia-migration' ), number_format_i18n( $state['scan']['files'] ) );
				break;
			case 'files':
				$s        = $state['scan'];
				$f        = $state['files'];
				$progress = $scan_end + ( 99 - $scan_end ) * ( $s['bytes'] > 0 ? min( 1, $f['done_bytes'] / $s['bytes'] ) : 1 );
				/* translators: 1: files done, 2: total files, 3: size done, 4: total size */
				$message = sprintf( __( 'Archiving files: %1$s of %2$s (%3$s of %4$s)', 'sia-migration' ), number_format_i18n( $f['done_files'] ), number_format_i18n( $s['files'] ), size_format( $f['done_bytes'], 1 ), size_format( $s['bytes'], 1 ) );
				break;
			case 'finalize':
				$progress = 99;
				$message  = __( 'Finishing…', 'sia-migration' );
				break;
			case 'done':
				$progress = 100;
				$message  = __( 'Backup complete.', 'sia-migration' );
				break;
		}
		return array(
			'status'   => 'done' === $state['phase'] ? 'done' : 'running',
			'id'       => $state['id'],
			'phase'    => $state['phase'],
			'progress' => round( $progress, 1 ),
			'message'  => $message,
			'meta'     => isset( $state['meta'] ) ? $state['meta'] : null,
		);
	}

	public static function current_status( $id ) {
		$state = SIA_Util::json_read( self::state_file( $id ) );
		return $state ? self::status( $state ) : null;
	}

	public static function cancel( $id ) {
		$id = preg_replace( '/[^a-z0-9]/', '', $id );
		@unlink( self::state_file( $id ) );
		@unlink( self::state_file( $id ) . '.lock' );
		SIA_Util::rrmdir( self::tmp_dir( $id ) );
		delete_option( 'sia_migration_active_job' );
	}

	/** Finished backups, newest first. */
	public static function list_backups() {
		$out = array();
		foreach ( (array) glob( self::dir() . '/*.siapkg' ) as $path ) {
			$meta = SIA_Util::json_read( $path . '.json' );
			if ( ! $meta ) {
				$meta = array( 'file' => basename( $path ) );
				try {
					$m               = SIA_Archive_Reader::read_manifest( $path );
					$meta['parts']   = isset( $m['parts'] ) ? $m['parts'] : array();
					$meta['created'] = isset( $m['created'] ) ? $m['created'] : filemtime( $path );
					$meta['site_url'] = isset( $m['home_url'] ) ? $m['home_url'] : '';
				} catch ( Exception $e ) {
					$meta['error'] = $e->getMessage();
				}
			}
			$meta['size']    = filesize( $path );
			$meta['file']    = basename( $path );
			$meta['created'] = isset( $meta['created'] ) ? $meta['created'] : filemtime( $path );
			$out[]           = $meta;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['created'] - $a['created'];
			}
		);
		return $out;
	}

	/** Resolves a backup file name to its path, or false. Never trusts the name. */
	public static function path( $name ) {
		$name = basename( (string) $name );
		if ( ! preg_match( '/^[A-Za-z0-9._-]+\.siapkg$/', $name ) ) {
			return false;
		}
		$path = self::dir() . '/' . $name;
		return is_file( $path ) ? $path : false;
	}

	public static function delete( $name ) {
		$path = self::path( $name );
		if ( ! $path ) {
			return false;
		}
		@unlink( $path . '.json' );
		return @unlink( $path );
	}
}
