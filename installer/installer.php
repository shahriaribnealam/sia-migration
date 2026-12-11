<?php
/**
 * SIA Migration Installer {{SIA_MIGRATION_VERSION}}
 *
 * Restores a SIA Migration (.siapkg) backup on any host.
 *
 *  1. Upload this file to the folder where the site should live (e.g. public_html).
 *  2. Open it in the browser: https://example.com/installer.php
 *  3. Choose or upload the backup file, enter the database details, click Install.
 *  4. Delete the installer files when it is finished (there is a button for that).
 *
 * Works in short steps, so there is no limit on site, file or database size.
 */

error_reporting( E_ALL & ~E_NOTICE & ~E_DEPRECATED );
@ini_set( 'display_errors', '0' );
if ( function_exists( 'header_remove' ) ) {
	@header_remove( 'X-Powered-By' );
}

/*SIA_ENGINE_START*/
require_once dirname( __DIR__ ) . '/includes/sia-engine.php';
/*SIA_ENGINE_END*/

class SIA_Installer {
	const VERSION = '{{SIA_MIGRATION_VERSION}}';

	public $root;
	public $self;
	public $conf_file;
	public $conf;
	public $work;
	public $job_file;

	public function __construct() {
		$this->root      = rtrim( str_replace( '\\', '/', __DIR__ ), '/' );
		$this->self      = basename( __FILE__ );
		$this->conf_file = $this->root . '/sia-installer-config.php';
		$this->conf      = $this->load_conf();
		$this->work      = $this->root . '/' . $this->conf['work'];
		$this->job_file  = $this->work . '/job.json';
		SIA_Util::protect_dir( $this->work );
	}

	// ------------------------------------------------------------------ config & auth

	private function load_conf() {
		$conf = null;
		if ( is_file( $this->conf_file ) ) {
			$raw  = (string) file_get_contents( $this->conf_file );
			$conf = json_decode( substr( $raw, strpos( $raw, "\n" ) + 1 ), true );
		}
		if ( ! is_array( $conf ) || empty( $conf['secret'] ) || empty( $conf['work'] ) ) {
			$conf = array(
				'secret'  => SIA_Util::random( 32 ),
				'work'    => 'sia-work-' . SIA_Util::random( 12 ),
				'created' => time(),
			);
			$this->conf = $conf;
			$this->save_conf();
		}
		return $conf;
	}

	private function save_conf() {
		$ok = @file_put_contents( $this->conf_file, "<?php exit; ?>\n" . json_encode( $this->conf, JSON_UNESCAPED_SLASHES ) );
		if ( false === $ok ) {
			$this->fatal( 'The installer cannot write files in ' . $this->root . '. Give the folder write permission (e.g. 755) and reload.' );
		}
	}

	private function token( $what ) {
		return hash_hmac( 'sha256', $what . '|' . $this->root, $this->conf['secret'] );
	}

	private function set_auth_cookie() {
		$secure = $this->is_https() ? '; Secure' : '';
		$path   = rtrim( dirname( $_SERVER['SCRIPT_NAME'] ), '/\\' ) . '/';
		header( 'Set-Cookie: sia_auth=' . $this->token( 'auth' ) . '; Path=' . $path . '; HttpOnly; SameSite=Lax' . $secure, false );
		$_COOKIE['sia_auth'] = $this->token( 'auth' );
	}

	/** Who may use the installer. */
	private function authenticate() {
		if ( isset( $_COOKIE['sia_auth'] ) && hash_equals( $this->token( 'auth' ), (string) $_COOKIE['sia_auth'] ) ) {
			return true;
		}
		// Started from the plugin with a one-time key.
		if ( ! empty( $this->conf['key_hash'] ) ) {
			if ( isset( $_GET['key'] ) && hash_equals( $this->conf['key_hash'], hash( 'sha256', (string) $_GET['key'] ) ) ) {
				$this->set_auth_cookie();
				return true;
			}
			return false;
		}
		// A WordPress site already exists here: only someone who knows its database password may continue.
		if ( $this->existing_config() ) {
			return false;
		}
		// Empty folder on a new host.
		$this->set_auth_cookie();
		return true;
	}

	private function is_https() {
		return ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( $_SERVER['HTTPS'] ) )
			|| ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) )
			|| ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] );
	}

	// ------------------------------------------------------------------ wp-config helpers

	private function config_path() {
		if ( is_file( $this->root . '/wp-config.php' ) ) {
			return $this->root . '/wp-config.php';
		}
		$up = dirname( $this->root ) . '/wp-config.php';
		if ( is_file( $up ) && ! is_file( dirname( $this->root ) . '/wp-settings.php' ) ) {
			return $up;
		}
		return null;
	}

	/** Reads DB settings from an existing wp-config.php without running it. */
	private function existing_config() {
		$file = $this->config_path();
		if ( ! $file ) {
			return null;
		}
		$src = (string) file_get_contents( $file );
		$out = array();
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ) as $c ) {
			$out[ $c ] = preg_match( self::define_regex( $c ), $src, $m ) ? self::unquote( $m[2] ) : '';
		}
		$out['table_prefix'] = preg_match( '/\$table_prefix\s*=\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*;/', $src, $m ) ? self::unquote( $m[1] ) : '';
		return $out;
	}

	private static function define_regex( $name ) {
		return '/define\s*\(\s*([\'"])' . preg_quote( $name, '/' ) . '\1\s*,\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*(?:,\s*(?:true|false)\s*)?\)\s*;/i';
	}

	private static function unquote( $q ) {
		$inner = substr( $q, 1, -1 );
		return "'" === $q[0] ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $inner ) : stripcslashes( $inner );
	}

	/** Sets a define() in wp-config source, adding it when missing. */
	private static function set_define( $src, $name, $value ) {
		$line = "define( '" . $name . "', " . var_export( (string) $value, true ) . ' );';
		$re   = self::define_regex( $name );
		if ( preg_match( $re, $src ) ) {
			return preg_replace_callback(
				$re,
				function () use ( $line ) {
					return $line;
				},
				$src,
				1
			);
		}
		return preg_replace( '/^<\?php\s*/', "<?php\n" . $line . "\n", $src, 1 );
	}

	// ------------------------------------------------------------------ archives

	/** Backup files the installer can use: next to it, uploaded through it, or chosen in the plugin. */
	private function archives() {
		$paths = array_merge( (array) glob( $this->root . '/*.siapkg' ), (array) glob( $this->work . '/*.siapkg' ) );
		if ( ! empty( $this->conf['archive'] ) && is_file( $this->conf['archive'] ) ) {
			array_unshift( $paths, $this->conf['archive'] );
		}
		$out = array();
		foreach ( array_unique( array_filter( $paths ) ) as $p ) {
			$out[ md5( $p ) ] = $p;
		}
		return $out;
	}

	private function archive_by_id( $id ) {
		$list = $this->archives();
		if ( ! isset( $list[ $id ] ) ) {
			throw new Exception( 'Backup file not found. Reload the page.' );
		}
		return $list[ $id ];
	}

	private function url_guess() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost';
		$path = rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ) ), '/' );
		return ( $this->is_https() ? 'https' : 'http' ) . '://' . $host . $path;
	}

	// ------------------------------------------------------------------ request handling

	public function handle() {
		$authed = $this->authenticate();
		$action = isset( $_POST['sc_action'] ) ? (string) $_POST['sc_action'] : '';

		if ( '' === $action ) {
			$this->render( $authed );
			return;
		}

		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		try {
			if ( 'unlock' === $action ) {
				$this->send( $this->action_unlock() );
			}
			if ( ! $authed ) {
				throw new Exception( 'Not allowed. Reload the page.' );
			}
			if ( ! isset( $_POST['csrf'] ) || ! hash_equals( $this->token( 'csrf' ), (string) $_POST['csrf'] ) ) {
				throw new Exception( 'Security token expired. Reload the page.' );
			}
			if ( ! empty( $this->conf['completed'] ) && ! in_array( $action, array( 'cleanup', 'info' ), true ) ) {
				throw new Exception( 'The installation is already complete.' );
			}
			$method = 'action_' . preg_replace( '/[^a-z_]/', '', $action );
			if ( ! method_exists( $this, $method ) ) {
				throw new Exception( 'Unknown action.' );
			}
			$this->send( $this->$method() );
		} catch ( Exception $e ) {
			$this->send( array( 'error' => $e->getMessage() ) );
		} catch ( Error $e ) {
			$this->send( array( 'error' => 'PHP error: ' . $e->getMessage() . ' (line ' . $e->getLine() . ')' ) );
		}
	}

	private function send( $data ) {
		echo json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
		exit;
	}

	private function fatal( $msg ) {
		if ( isset( $_POST['sc_action'] ) ) {
			$this->send( array( 'error' => $msg ) );
		}
		echo '<!DOCTYPE html><meta charset="utf-8"><title>SIA Migration Installer</title><div style="font:16px sans-serif;max-width:640px;margin:60px auto;padding:20px;border-left:4px solid #d63638;background:#fcf0f1">' . htmlspecialchars( $msg ) . '</div>';
		exit;
	}

	private function post( $key, $default = '' ) {
		return isset( $_POST[ $key ] ) ? (string) $_POST[ $key ] : $default;
	}

	private function action_unlock() {
		$pass = $this->post( 'password' );
		$cfg  = $this->existing_config();
		$job  = SIA_Util::json_read( $this->job_file );
		$ok   = ( $cfg && '' !== $pass && hash_equals( (string) $cfg['DB_PASSWORD'], $pass ) )
			|| ( $job && isset( $job['db']['pass'] ) && '' !== $pass && hash_equals( (string) $job['db']['pass'], $pass ) );
		if ( ! $ok ) {
			sleep( 2 );
			throw new Exception( 'Wrong password.' );
		}
		$this->set_auth_cookie();
		return array( 'ok' => true );
	}

	private function action_info() {
		$list = array();
		foreach ( $this->archives() as $id => $p ) {
			$list[] = array(
				'id'   => $id,
				'name' => basename( $p ),
				'size' => SIA_Util::human_size( (float) filesize( $p ) ),
			);
		}
		$job    = SIA_Util::json_read( $this->job_file );
		$prefill = $this->existing_config();
		return array(
			'archives' => $list,
			'url'      => $this->url_guess(),
			'prefill'  => $prefill ? array(
				'host' => $prefill['DB_HOST'],
				'name' => $prefill['DB_NAME'],
				'user' => $prefill['DB_USER'],
				'pass' => $prefill['DB_PASSWORD'],
			) : null,
			'job'      => $job ? $this->status( $job ) : null,
		);
	}

	private function action_upload() {
		$uid    = preg_replace( '/[^a-z0-9]/', '', $this->post( 'uid' ) );
		$offset = (float) $this->post( 'offset', '0' );
		$total  = (float) $this->post( 'total', '0' );
		if ( ! $uid || empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) {
			$err = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : -1;
			throw new Exception( 'Upload failed (no data received, code ' . $err . '). The server may limit upload size.' );
		}
		$part = $this->work . '/.upload-' . $uid . '.part';
		clearstatcache();
		$have = is_file( $part ) ? (float) filesize( $part ) : 0;
		if ( $offset > $have ) {
			return array( 'offset' => $have );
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
		try {
			SIA_Archive_Reader::read_manifest( $part );
		} catch ( Exception $e ) {
			@unlink( $part );
			throw $e;
		}
		$base = preg_replace( '/[^A-Za-z0-9._-]+/', '-', preg_replace( '/\.siapkg$/i', '', $this->post( 'name' ) ) );
		$dest = $this->work . '/' . ( $base ? $base : 'backup' ) . '.siapkg';
		@unlink( $dest );
		rename( $part, $dest );
		return array(
			'offset' => $have,
			'done'   => true,
			'id'     => md5( $dest ),
		);
	}

	private function action_inspect() {
		$path = $this->archive_by_id( $this->post( 'archive' ) );
		$m    = SIA_Archive_Reader::read_manifest( $path );
		$warn = array();
		if ( ! empty( $m['multisite'] ) ) {
			$warn[] = 'This backup is from a WordPress Multisite network. Moving a multisite to a different domain is not supported; restoring it on the same domain works.';
		}
		if ( ! empty( $m['php_version'] ) && version_compare( PHP_VERSION, '7.0', '<' ) ) {
			$warn[] = 'This server runs PHP ' . PHP_VERSION . '. WordPress needs PHP 7 or newer.';
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $this->root ) : false;
		if ( false !== $free && $free < filesize( $path ) * 1.5 ) {
			$warn[] = 'Free disk space looks low (' . SIA_Util::human_size( $free ) . '). Extracting may need more than the backup size.';
		}
		if ( ! empty( $m['full'] ) && is_file( $this->root . '/wp-config.php' ) && empty( $this->conf['key_hash'] ) ) {
			$warn[] = 'A WordPress site already exists in this folder. Its files and database tables will be overwritten.';
		}
		$labels = array(
			'database' => 'Database',
			'media'    => 'Media',
			'themes'   => 'Themes',
			'plugins'  => 'Plugins',
			'core'     => 'WordPress files',
		);
		$parts = array();
		foreach ( (array) $m['parts'] as $p ) {
			$parts[] = isset( $labels[ $p ] ) ? $labels[ $p ] : $p;
		}
		return array(
			'site_name' => isset( $m['site_name'] ) ? $m['site_name'] : '',
			'old_url'   => $m['home_url'],
			'created'   => gmdate( 'Y-m-d H:i', $m['created'] ) . ' UTC',
			'contents'  => ! empty( $m['full'] ) ? 'Full site' : implode( ', ', $parts ),
			'has_db'    => ! empty( $m['has_db'] ),
			'wp'        => isset( $m['wp_version'] ) ? $m['wp_version'] : '',
			'size'      => SIA_Util::human_size( (float) filesize( $path ) ),
			'prefix'    => $m['table_prefix'],
			'warnings'  => $warn,
		);
	}

	private function db_from_post() {
		return array(
			'host' => trim( $this->post( 'db_host', 'localhost' ) ),
			'name' => trim( $this->post( 'db_name' ) ),
			'user' => trim( $this->post( 'db_user' ) ),
			'pass' => $this->post( 'db_pass' ),
		);
	}

	private static function connect( array $d ) {
		if ( '' === $d['name'] || '' === $d['user'] ) {
			throw new Exception( 'Enter the database name and user.' );
		}
		return new SIA_DB( $d['host'], $d['user'], $d['pass'], $d['name'] );
	}

	private function action_testdb() {
		$d      = $this->db_from_post();
		$db     = self::connect( $d );
		$prefix = $this->post( 'prefix' );
		$tables = $db->tables_with_prefix( '' );
		$same   = $prefix ? count( $db->tables_with_prefix( $prefix ) ) : 0;
		$ver    = $db->rows( 'SELECT VERSION() AS v' );
		$db->close();
		$msg = 'Connected (MySQL ' . $ver[0]['v'] . ').';
		if ( $same ) {
			$msg .= ' ' . $same . ' existing table(s) with prefix "' . $prefix . '" will be replaced.';
		} elseif ( $tables ) {
			$msg .= ' The database has ' . count( $tables ) . ' other table(s); they are left untouched.';
		} else {
			$msg .= ' The database is empty.';
		}
		return array( 'ok' => true, 'message' => $msg );
	}

	private function action_start() {
		$path = $this->archive_by_id( $this->post( 'archive' ) );
		$m    = SIA_Archive_Reader::read_manifest( $path );
		$url  = rtrim( trim( $this->post( 'url' ) ), '/' );
		if ( ! preg_match( '#^https?://[^/\s]+#i', $url ) ) {
			throw new Exception( 'Enter a valid site URL starting with http:// or https://' );
		}
		$db = null;
		if ( ! empty( $m['has_db'] ) ) {
			$db   = $this->db_from_post();
			$link = self::connect( $db );
			$link->close();
		}
		$old_site = rtrim( $m['site_url'], '/' );
		$old_home = rtrim( $m['home_url'], '/' );
		$new_home = $url;
		// WordPress in a subfolder of its home URL (siteurl = home + "/wp").
		if ( $old_site !== $old_home && 0 === strpos( $old_site, $old_home ) ) {
			$suffix = substr( $old_site, strlen( $old_home ) );
			if ( substr( $url, -strlen( $suffix ) ) === $suffix ) {
				$new_home = substr( $url, 0, -strlen( $suffix ) );
			}
		}
		$job = array(
			'archive'  => $path,
			'manifest' => $m,
			'db'       => $db,
			'new_site' => $url,
			'new_home' => $new_home,
			'phase'    => 'extract',
			'started'  => time(),
			'extract'  => array(
				'pos'    => $m['_data_start'],
				'entry'  => null,
				'files'  => 0,
				'size'   => (float) filesize( $path ),
				'errors' => array(),
				'nerr'   => 0,
			),
			'import'   => null,
			'replace'  => null,
		);
		SIA_Util::json_write( $this->job_file, $job );
		return $this->status( $job );
	}

	private function action_step() {
		$job = SIA_Util::json_read( $this->job_file );
		if ( ! $job ) {
			throw new Exception( 'No installation is running. Reload the page.' );
		}
		$lock = fopen( $this->job_file . '.lock', 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			return array( 'busy' => true );
		}
		$budget = SIA_Util::prepare_request();
		$timer  = new SIA_Timer( $budget );
		while ( 'done' !== $job['phase'] && ! $timer->expired() ) {
			switch ( $job['phase'] ) {
				case 'extract':
					$this->phase_extract( $job, $timer );
					break;
				case 'db':
					$this->phase_db( $job, $timer );
					break;
				case 'replace':
					$this->phase_replace( $job, $timer );
					break;
				case 'finalize':
					$this->phase_finalize( $job );
					break;
			}
			SIA_Util::json_write( $this->job_file, $job );
		}
		flock( $lock, LOCK_UN );
		fclose( $lock );
		return $this->status( $job );
	}

	// ------------------------------------------------------------------ install phases

	private function dest_for( $name ) {
		if ( 'sia-manifest.json' === $name ) {
			return null;
		}
		if ( 'sia-database.sql' === $name ) {
			return $this->work . '/database.sql';
		}
		$rel = SIA_Util::safe_rel_path( $name );
		if ( false === $rel ) {
			return false;
		}
		$first = strtok( $rel, '/' );
		if ( $rel === $this->self || 'sia-installer-config.php' === $rel || $first === $this->conf['work'] || 0 === strpos( $first, 'sia-work-' ) ) {
			return null;
		}
		// These can break PHP for the rest of the install if they point to old paths: placed at the end.
		if ( in_array( $rel, array( '.htaccess', '.user.ini', 'php.ini' ), true ) ) {
			return $this->work . '/root' . $rel;
		}
		return $this->root . '/' . $rel;
	}

	private function phase_extract( array &$job, SIA_Timer $timer ) {
		$x      = &$job['extract'];
		$reader = new SIA_Archive_Reader( $job['archive'] );
		$reader->seek( $x['pos'] );
		while ( ! $timer->expired() ) {
			if ( ! $x['entry'] ) {
				$entry = $reader->next_header();
				if ( null === $entry ) {
					$job['phase'] = ! empty( $job['manifest']['has_db'] ) ? 'db' : 'finalize';
					break;
				}
				$dest = $this->dest_for( $entry['name'] );
				if ( false === $dest ) {
					$this->note( $x, 'Skipped unsafe path: ' . $entry['name'] );
					$dest = null;
				}
				$entry['dest'] = $dest;
				$x['entry']    = $entry;
				$x['pos']      = $reader->tell();
			}
			$done      = $reader->extract_data( $x['entry'], $timer );
			$x['pos']  = $reader->tell();
			if ( ! $done ) {
				break;
			}
			if ( ! empty( $x['entry']['error'] ) ) {
				$this->note( $x, $x['entry']['name'] . ': ' . $x['entry']['error'] );
			}
			$x['entry'] = null;
			$x['files']++;
		}
		$reader->close();
	}

	private function note( array &$x, $msg ) {
		$x['nerr']++;
		if ( count( $x['errors'] ) < 100 ) {
			$x['errors'][] = $msg;
		}
	}

	private function phase_db( array &$job, SIA_Timer $timer ) {
		$sql = $this->work . '/database.sql';
		if ( ! is_file( $sql ) ) {
			throw new Exception( 'The database file is missing from the backup.' );
		}
		if ( ! $job['import'] ) {
			$job['import'] = SIA_DB_Importer::init_state( $sql );
		}
		$db = self::connect( $job['db'] );
		if ( SIA_DB_Importer::step( $db, $sql, $job['import'], $timer ) ) {
			$job['phase'] = 'replace';
		}
		$db->close();
	}

	private function pairs( array $job ) {
		$m     = $job['manifest'];
		$pairs = SIA_Search_Replace::pairs( $m['site_url'], $job['new_site'], $m['abspath'], $this->root );
		$pairs += SIA_Search_Replace::pairs( $m['home_url'], $job['new_home'], '', '' );
		uksort(
			$pairs,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		return $pairs;
	}

	private function phase_replace( array &$job, SIA_Timer $timer ) {
		$db = self::connect( $job['db'] );
		if ( ! $job['replace'] ) {
			$job['replace'] = SIA_Search_Replace::init_state( $db, $job['manifest']['table_prefix'] );
		}
		if ( SIA_Search_Replace::step( $db, $this->pairs( $job ), $job['replace'], $timer ) ) {
			$job['phase'] = 'finalize';
		}
		$db->close();
	}

	private function phase_finalize( array &$job ) {
		$m        = $job['manifest'];
		$old_path = rtrim( str_replace( '\\', '/', $m['abspath'] ), '/' );
		$fix_path = function ( $s ) use ( $old_path ) {
			return ( $old_path && $old_path !== $this->root ) ? str_replace( $old_path . '/', $this->root . '/', $s ) : $s;
		};

		// 1. wp-config.php: new database details, prefix and URLs.
		if ( ! empty( $m['has_db'] ) ) {
			$cfg = $this->config_path();
			if ( ! $cfg && is_file( $this->root . '/wp-config-sample.php' ) ) {
				$cfg = $this->root . '/wp-config.php';
				$src = $this->fresh_config();
			} else {
				$src = $cfg ? (string) file_get_contents( $cfg ) : '';
			}
			if ( $cfg ) {
				$src = $fix_path( $src );
				$src = self::set_define( $src, 'DB_NAME', $job['db']['name'] );
				$src = self::set_define( $src, 'DB_USER', $job['db']['user'] );
				$src = self::set_define( $src, 'DB_PASSWORD', $job['db']['pass'] );
				$src = self::set_define( $src, 'DB_HOST', $job['db']['host'] );
				foreach ( array( 'WP_HOME' => $job['new_home'], 'WP_SITEURL' => $job['new_site'] ) as $c => $v ) {
					if ( preg_match( self::define_regex( $c ), $src ) ) {
						$src = self::set_define( $src, $c, $v );
					}
				}
				$prefix = var_export( (string) $m['table_prefix'], true );
				if ( preg_match( '/\$table_prefix\s*=\s*[^;]+;/', $src ) ) {
					$src = preg_replace_callback(
						'/\$table_prefix\s*=\s*[^;]+;/',
						function () use ( $prefix ) {
							return '$table_prefix = ' . $prefix . ';';
						},
						$src,
						1
					);
				} else {
					$src = preg_replace( '/^<\?php\s*/', "<?php\n\$table_prefix = " . $prefix . ";\n", $src, 1 );
				}
				// Old domain in cookie settings would block logins.
				$src = preg_replace( '/^\s*define\s*\(\s*[\'"](COOKIE_DOMAIN|DOMAIN_CURRENT_SITE)[\'"].*$/mi', '// $0 // disabled by SIA Migration', $src );
				if ( false === @file_put_contents( $cfg, $src ) ) {
					throw new Exception( 'Cannot write wp-config.php. Check file permissions.' );
				}
			}
		}

		// 2. Files that may hold the old server path.
		foreach ( array( 'wordfence-waf.php', 'wp-content/advanced-cache.php', 'wp-content/wp-cache-config.php' ) as $f ) {
			$p = $this->root . '/' . $f;
			if ( is_file( $p ) ) {
				$c = (string) file_get_contents( $p );
				$n = $fix_path( $c );
				if ( $n !== $c ) {
					@file_put_contents( $p, $n );
				}
			}
		}
		foreach ( array( '.user.ini', 'php.ini', '.htaccess' ) as $f ) {
			$held = $this->work . '/root' . $f;
			if ( ! is_file( $held ) ) {
				continue;
			}
			$c = $fix_path( (string) file_get_contents( $held ) );
			if ( '.htaccess' === $f ) {
				$c = $this->fix_htaccess( $c, $job );
			}
			if ( is_file( $this->root . '/' . $f ) ) {
				@copy( $this->root . '/' . $f, $this->root . '/' . $f . '.before-sia-migration' );
			}
			@file_put_contents( $this->root . '/' . $f, $c );
			@unlink( $held );
		}

		// 3. Database: make sure the URLs are right and permalinks are rebuilt.
		if ( ! empty( $m['has_db'] ) ) {
			$db = self::connect( $job['db'] );
			$t  = SIA_DB::q( $m['table_prefix'] . 'options' );
			$db->query( "UPDATE $t SET option_value = '" . $db->esc( $job['new_site'] ) . "' WHERE option_name = 'siteurl'" );
			$db->query( "UPDATE $t SET option_value = '" . $db->esc( $job['new_home'] ) . "' WHERE option_name = 'home'" );
			$db->query( "DELETE FROM $t WHERE option_name = 'rewrite_rules'" );
			$db->close();
		}

		@unlink( $this->work . '/database.sql' );
		$job['finished'] = time();
		$job['phase']    = 'done';
		if ( isset( $job['db']['pass'] ) ) {
			$job['db']['pass'] = '';
		}
		$this->conf['completed'] = time();
		$this->save_conf();
	}

	private function fresh_config() {
		$src  = (string) file_get_contents( $this->root . '/wp-config-sample.php' );
		$keys = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );
		foreach ( $keys as $k ) {
			$src = self::set_define( $src, $k, SIA_Util::random( 64 ) );
		}
		return $src;
	}

	/** Rewrites the WordPress block of .htaccess when the site moves to another folder. */
	private function fix_htaccess( $c, array $job ) {
		$old = rtrim( (string) parse_url( $job['manifest']['home_url'], PHP_URL_PATH ), '/' ) . '/';
		$new = rtrim( (string) parse_url( $job['new_home'], PHP_URL_PATH ), '/' ) . '/';
		if ( $old === $new || $job['new_home'] !== $job['new_site'] ) {
			return $c;
		}
		$block = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase $new\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$new}index.php [L]\n</IfModule>\n# END WordPress";
		$out   = preg_replace_callback(
			'/# BEGIN WordPress.*?# END WordPress/s',
			function () use ( $block ) {
				return $block;
			},
			$c,
			1,
			$count
		);
		return $count ? $out : $c;
	}

	private function status( array $job ) {
		$m      = $job['manifest'];
		$has_db = ! empty( $m['has_db'] );
		$x      = $job['extract'];
		$ext    = $has_db ? 60 : 99;
		$p      = 0;
		$msg    = '';
		switch ( $job['phase'] ) {
			case 'extract':
				$p   = $ext * min( 1, $x['pos'] / max( 1, $x['size'] ) );
				$msg = 'Extracting files: ' . number_format( $x['files'] ) . ' done (' . SIA_Util::human_size( $x['pos'] ) . ' of ' . SIA_Util::human_size( $x['size'] ) . ')';
				break;
			case 'db':
				$i   = $job['import'];
				$p   = $ext + 30 * ( $i ? min( 1, $i['pos'] / $i['size'] ) : 0 );
				$msg = 'Importing database: ' . ( $i ? number_format( $i['done_q'] ) : 0 ) . ' queries';
				break;
			case 'replace':
				$r   = $job['replace'];
				$p   = 90 + 9 * ( $r ? $r['ti'] / max( 1, count( $r['tables'] ) ) : 0 );
				$msg = 'Updating URLs and paths' . ( $r && isset( $r['tables'][ $r['ti'] ] ) ? ': ' . $r['tables'][ $r['ti'] ] : '' );
				break;
			case 'finalize':
				$p   = 99;
				$msg = 'Finishing…';
				break;
			case 'done':
				$p   = 100;
				$msg = 'Done!';
				break;
		}
		$errors = $x['errors'];
		if ( $job['import'] ) {
			$errors = array_merge( $errors, $job['import']['errors'] );
		}
		return array(
			'phase'    => $job['phase'],
			'progress' => round( $p, 1 ),
			'message'  => $msg,
			'errors'   => $errors,
			'site'     => $job['new_home'],
			'login'    => $job['new_site'] . '/wp-login.php',
			'has_db'   => $has_db,
			'changed'  => $job['replace'] ? $job['replace']['changed'] : 0,
		);
	}

	private function action_cleanup() {
		$job   = SIA_Util::json_read( $this->job_file );
		$site  = $job ? $job['new_home'] : $this->url_guess();
		$files = '1' === $this->post( 'delete_archive' );
		if ( $files ) {
			$used = $job ? array( $job['archive'] ) : $this->archives();
			foreach ( $used as $p ) {
				@unlink( $p );
				@unlink( $p . '.json' );
			}
		}
		SIA_Util::rrmdir( $this->work );
		@unlink( $this->conf_file );
		@unlink( __FILE__ );
		return array(
			'ok'   => true,
			'site' => $site,
		);
	}

	// ------------------------------------------------------------------ page

	private function render( $authed ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		header( 'X-Robots-Tag: noindex' );
		$state = 'wizard';
		if ( ! empty( $this->conf['completed'] ) ) {
			$state = $authed ? 'done' : 'locked-done';
		} elseif ( ! $authed ) {
			$state = 'locked';
		}
		$boot = array(
			'state' => $state,
			'csrf'  => $authed ? $this->token( 'csrf' ) : '',
			'chunk' => $this->chunk_size(),
			'self'  => $this->self,
			'fromPlugin' => ! empty( $this->conf['key_hash'] ),
		);
		?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>SIA Migration Installer</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f0f2f5;color:#1d2327;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Noto Sans Bengali",sans-serif}
.wrap{max-width:760px;margin:40px auto;padding:0 16px}
header{display:flex;align-items:center;gap:10px;margin-bottom:18px}
header .logo{width:46px;font-size:15px !important;height:38px;border-radius:9px;background:#2271b1;color:#fff;display:grid;place-items:center;font-weight:700;font-size:20px}
header h1{font-size:22px;margin:0}
header small{color:#646970;font-weight:400}
.card{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:22px 26px;margin-bottom:18px}
.card h2{margin:0 0 12px;font-size:18px}
.steps{display:flex;gap:6px;margin-bottom:18px}
.steps span{flex:1;text-align:center;padding:7px 4px;border-radius:6px;background:#e5e7eb;color:#50575e;font-size:13px}
.steps span.on{background:#2271b1;color:#fff}
.steps span.ok{background:#d1e7dd;color:#0a3622}
label.f{display:block;margin:12px 0 4px;font-weight:600;font-size:14px}
input[type=text],input[type=password],input[type=url]{width:100%;padding:9px 11px;border:1px solid #8c8f94;border-radius:6px;font-size:15px}
.row{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
button,.btn{display:inline-block;padding:10px 20px;border-radius:6px;border:1px solid #2271b1;background:#2271b1;color:#fff;font-size:15px;cursor:pointer;text-decoration:none}
button.sec,.btn.sec{background:#fff;color:#2271b1}
button.danger{background:#b32d2e;border-color:#b32d2e}
button:disabled{opacity:.5;cursor:default}
.actions{margin-top:20px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.archive{display:flex;gap:10px;align-items:center;padding:10px 12px;border:1px solid #dcdcde;border-radius:6px;margin-bottom:8px;cursor:pointer}
.archive:hover{background:#f6f7f7}
.archive code{word-break:break-all;font-size:13px}
.archive .sz{margin-left:auto;color:#646970;white-space:nowrap}
.muted{color:#646970;font-size:13px}
.msg{padding:10px 14px;border-radius:6px;margin-top:12px;font-size:14px}
.msg.ok{background:#edfaef;border-left:4px solid #00a32a}
.msg.err{background:#fcf0f1;border-left:4px solid #d63638}
.msg.warn{background:#fcf9e8;border-left:4px solid #dba617}
.bar{height:16px;background:#f0f0f1;border-radius:8px;overflow:hidden;margin:16px 0 8px}
.bar div{height:100%;width:0;background:linear-gradient(90deg,#2271b1,#3582c4);transition:width .4s}
table.info{border-collapse:collapse;width:100%;font-size:14px}
table.info td{padding:5px 8px;border-bottom:1px solid #f0f0f1;vertical-align:top}
table.info td:first-child{color:#646970;width:150px}
details pre{max-height:240px;overflow:auto;background:#f6f7f7;padding:10px;font-size:12px;white-space:pre-wrap}
.hidden{display:none}
.or{margin:16px 0 8px;color:#646970;font-size:13px;text-transform:uppercase;letter-spacing:.05em}
</style>
</head>
<body>
<div class="wrap">
	<header><div class="logo">SIA</div><h1>SIA Migration Installer <small>v<?php echo htmlspecialchars( self::VERSION ); ?></small></h1></header>

	<div id="locked" class="card hidden">
		<h2>Protected</h2>
		<p>A WordPress site already exists in this folder. To protect it, enter its <strong>database password</strong> (you can find it in <code>wp-config.php</code>) to continue.</p>
		<label class="f" for="unlock-pass">Database password</label>
		<input type="password" id="unlock-pass" autocomplete="off">
		<div class="actions"><button id="unlock-btn">Continue</button></div>
		<div id="unlock-msg"></div>
	</div>

	<div id="locked-done" class="card hidden">
		<h2>Installation complete</h2>
		<p>This installer has finished. For security, delete <code><?php echo htmlspecialchars( $this->self ); ?></code> and the <code>sia-*</code> files from the server.</p>
	</div>

	<div id="wizard" class="hidden">
		<div class="steps"><span data-s="1">1. Backup file</span><span data-s="2">2. Settings</span><span data-s="3">3. Install</span><span data-s="4">4. Done</span></div>

		<div class="card" id="s1">
			<h2>Choose the backup file</h2>
			<div id="archives"></div>
			<div class="or" id="or">or upload it from your computer</div>
			<input type="file" id="file" accept=".siapkg">
			<button class="sec" id="upload-btn">Upload</button>
			<p class="muted">Any size works: the file is sent in small pieces. For very large files you can also upload it next to this installer with FTP / File Manager and reload this page.</p>
			<div id="upload-box" class="hidden"><div class="bar"><div></div></div><div id="upload-msg" class="muted"></div></div>
			<div id="s1-msg"></div>
		</div>

		<div class="card hidden" id="s2">
			<h2>Settings</h2>
			<table class="info" id="info"></table>
			<div id="warnings"></div>
			<div id="db-box">
				<h3>New database</h3>
				<p class="muted">Create an empty database and a user in your hosting panel (cPanel → MySQL Databases), then enter the details here.</p>
				<div class="row">
					<div><label class="f" for="db_host">Database host</label><input type="text" id="db_host" value="localhost"></div>
					<div><label class="f" for="db_name">Database name</label><input type="text" id="db_name"></div>
					<div><label class="f" for="db_user">Database user</label><input type="text" id="db_user" autocomplete="off"></div>
					<div><label class="f" for="db_pass">Database password</label><input type="password" id="db_pass" autocomplete="new-password"></div>
				</div>
				<div class="actions"><button class="sec" id="test-btn">Test connection</button></div>
				<div id="test-msg"></div>
			</div>
			<label class="f" for="url">New site URL</label>
			<input type="url" id="url">
			<p class="muted">Detected from this page. All links in the database are changed from the old URL to this one.</p>
			<label style="display:flex;gap:8px;margin-top:14px"><input type="checkbox" id="agree"> <span>I understand that existing files and database tables with the same names will be overwritten.</span></label>
			<div class="actions"><button class="sec" id="back-btn">Back</button><button id="install-btn">Install</button></div>
			<div id="s2-msg"></div>
		</div>

		<div class="card hidden" id="s3">
			<h2>Installing…</h2>
			<div class="bar"><div id="bar"></div></div>
			<div style="display:flex;gap:12px"><strong id="pct">0%</strong><span id="phase-msg"></span><span id="elapsed" class="muted" style="margin-left:auto"></span></div>
			<p class="muted">Keep this page open. If it is interrupted, reload the page and it continues where it stopped.</p>
			<div id="s3-msg"></div>
		</div>
	</div>

	<div class="card hidden" id="s4">
		<h2>🎉 Your site is ready</h2>
		<p id="done-text">The backup was restored successfully.</p>
		<div class="actions"><a class="btn" id="site-link" target="_blank">Open the site</a><a class="btn sec" id="login-link" target="_blank">Log in</a></div>
		<p class="muted">Log in with the same username and password as on the old site.</p>
		<div id="done-errors"></div>
		<div class="msg warn">
			<strong>Important:</strong> delete the installer now, so nobody else can use it.
			<label style="display:flex;gap:8px;margin-top:8px"><input type="checkbox" id="del-archive" checked> <span>Also delete the backup file from this server</span></label>
			<div class="actions"><button class="danger" id="cleanup-btn">Delete installer files</button></div>
			<div id="cleanup-msg"></div>
		</div>
	</div>
</div>
<script>
var SC = <?php echo json_encode( $boot ); ?>;
(function () {
	'use strict';
	var $ = function (id) { return document.getElementById(id); };
	var show = function (el, on) { (typeof el === 'string' ? $(el) : el).classList.toggle('hidden', !on); };
	var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
	var sleep = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };
	var msg = function (id, text, kind) { $(id).innerHTML = text ? '<div class="msg ' + (kind || 'ok') + '">' + text + '</div>' : ''; };
	var archive = null, info = null, startedAt = 0;

	function call(action, data, tries) {
		tries = tries === undefined ? 1 : tries;
		var fd = data instanceof FormData ? data : new FormData();
		if (!(data instanceof FormData)) { Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); }); }
		fd.set('sc_action', action);
		fd.set('csrf', SC.csrf);
		return fetch(SC.self, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
			return r.text().then(function (t) {
				var j;
				try { j = JSON.parse(t); } catch (e) {
					var err = new Error('Server error (HTTP ' + r.status + '): ' + t.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300));
					err.retry = true; throw err;
				}
				if (j.error) { var e2 = new Error(j.error); e2.retry = false; throw e2; }
				return j;
			});
		}).catch(function (err) {
			if (err.retry === false || tries <= 1) { throw err; }
			return sleep(4000).then(function () { return call(action, data, tries - 1); });
		});
	}

	function step(n) {
		[1, 2, 3].forEach(function (i) { show('s' + i, i === n); });
		show('s4', n === 4);
		show('wizard', n < 4);
		document.querySelectorAll('.steps span').forEach(function (s) {
			var i = +s.getAttribute('data-s');
			s.className = i === n ? 'on' : (i < n ? 'ok' : '');
		});
	}

	// ---- locked screens
	if (SC.state === 'locked') {
		show('locked', true);
		$('unlock-btn').onclick = function () {
			call('unlock', { password: $('unlock-pass').value }).then(function () { location.reload(); })
				.catch(function (e) { msg('unlock-msg', esc(e.message), 'err'); });
		};
		return;
	}
	if (SC.state === 'locked-done') { show('locked-done', true); return; }
	if (SC.state === 'done') {
		call('info').catch(function () { return {}; }).then(function (d) { finish(d && d.job ? d.job : null); });
		return;
	}

	// ---- step 1: archives
	function loadInfo() {
		return call('info').then(function (d) {
			info = d;
			if (d.job && d.job.phase !== 'done') { step(3); run(); return; }
			var box = $('archives');
			box.innerHTML = '';
			d.archives.forEach(function (a) {
				var el = document.createElement('label');
				el.className = 'archive';
				el.innerHTML = '<input type="radio" name="archive"> <code>' + esc(a.name) + '</code><span class="sz">' + esc(a.size) + '</span>';
				el.querySelector('input').onchange = function () { choose(a.id); };
				box.appendChild(el);
			});
			if (!d.archives.length) { box.innerHTML = '<p class="muted">No backup file found next to the installer yet.</p>'; $('or').textContent = 'Upload the backup file (.siapkg) from your computer'; }
			if (d.prefill) {
				$('db_host').value = d.prefill.host || 'localhost';
				$('db_name').value = d.prefill.name || '';
				$('db_user').value = d.prefill.user || '';
				$('db_pass').value = d.prefill.pass || '';
			}
			$('url').value = d.url;
			step(1);
			if (d.archives.length === 1) { box.querySelector('input').checked = true; choose(d.archives[0].id); }
		}).catch(function (e) { step(1); msg('s1-msg', esc(e.message), 'err'); });
	}

	function choose(id) {
		archive = id;
		msg('s1-msg', 'Reading backup…', 'ok');
		call('inspect', { archive: id }).then(function (m) {
			msg('s1-msg', '');
			var rows = [['Site', m.site_name], ['Old URL', m.old_url], ['Created', m.created], ['Contains', m.contents], ['Size', m.size], ['WordPress', m.wp]];
			$('info').innerHTML = rows.map(function (r) { return '<tr><td>' + esc(r[0]) + '</td><td>' + esc(r[1]) + '</td></tr>'; }).join('');
			$('warnings').innerHTML = m.warnings.map(function (w) { return '<div class="msg warn">' + esc(w) + '</div>'; }).join('');
			show('db-box', m.has_db);
			SC.prefix = m.prefix;
			step(2);
		}).catch(function (e) { msg('s1-msg', esc(e.message), 'err'); });
	}

	$('upload-btn').onclick = function () {
		var file = $('file').files[0];
		if (!file) { return; }
		if (!/\.siapkg$/i.test(file.name)) { msg('s1-msg', 'Please choose a .siapkg file made by SIA Migration.', 'err'); return; }
		var uid = Math.random().toString(36).slice(2) + Date.now().toString(36);
		$('upload-btn').disabled = true;
		show('upload-box', true);
		var t0 = Date.now();
		var send = function (offset) {
			var pct = file.size ? offset / file.size * 100 : 100;
			document.querySelector('#upload-box .bar div').style.width = pct + '%';
			var secs = (Date.now() - t0) / 1000, rate = secs > 1 ? offset / secs : 0;
			$('upload-msg').textContent = Math.floor(pct) + '% — ' + (offset / 1048576).toFixed(1) + ' of ' + (file.size / 1048576).toFixed(1) + ' MB' + (rate ? ' (' + (rate / 1048576).toFixed(1) + ' MB/s)' : '');
			var fd = new FormData();
			fd.append('uid', uid); fd.append('offset', offset); fd.append('total', file.size); fd.append('name', file.name);
			fd.append('chunk', file.slice(offset, offset + SC.chunk), 'chunk');
			return call('upload', fd, 6).then(function (d) { return d.done ? d : send(d.offset); });
		};
		send(0).then(function (d) {
			$('upload-msg').textContent = 'Upload complete.';
			return loadInfo().then(function () {
				document.querySelectorAll('#archives input').forEach(function (r) { r.checked = false; });
				choose(d.id);
			});
		}).catch(function (e) { msg('s1-msg', esc(e.message), 'err'); }).then(function () { $('upload-btn').disabled = false; });
	};

	// ---- step 2: settings
	function dbData() {
		return { db_host: $('db_host').value, db_name: $('db_name').value, db_user: $('db_user').value, db_pass: $('db_pass').value, prefix: SC.prefix || '' };
	}
	$('test-btn').onclick = function () {
		msg('test-msg', 'Connecting…', 'ok');
		call('testdb', dbData()).then(function (d) { msg('test-msg', '✔ ' + esc(d.message), 'ok'); })
			.catch(function (e) { msg('test-msg', esc(e.message), 'err'); });
	};
	$('back-btn').onclick = function () { step(1); };
	$('install-btn').onclick = function () {
		if (!$('agree').checked) { msg('s2-msg', 'Please tick the checkbox to confirm.', 'err'); return; }
		var d = dbData(); d.archive = archive; d.url = $('url').value;
		$('install-btn').disabled = true;
		msg('s2-msg', 'Starting…', 'ok');
		call('start', d).then(function () { msg('s2-msg', ''); step(3); run(); })
			.catch(function (e) { msg('s2-msg', esc(e.message), 'err'); })
			.then(function () { $('install-btn').disabled = false; });
	};

	// ---- step 3: run
	function run() {
		startedAt = Date.now();
		var timer = setInterval(function () {
			var s = Math.round((Date.now() - startedAt) / 1000);
			$('elapsed').textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
		}, 1000);
		var loop = function () {
			return call('step', {}, 8).then(function (st) {
				if (st.busy) { return sleep(2000).then(loop); }
				$('bar').style.width = st.progress + '%';
				$('pct').textContent = Math.floor(st.progress) + '%';
				$('phase-msg').textContent = st.message;
				return st.phase === 'done' ? st : loop();
			});
		};
		loop().then(function (st) { clearInterval(timer); finish(st); })
			.catch(function (e) { clearInterval(timer); msg('s3-msg', esc(e.message) + '<br>Reload the page to try again; it continues where it stopped.', 'err'); });
	}

	// ---- step 4: done
	function finish(st) {
		step(4);
		if (SC.fromPlugin) { $('del-archive').checked = false; }
		if (st) {
			$('site-link').href = st.site;
			$('login-link').href = st.login;
			if (!st.has_db) { show('login-link', false); }
			if (st.errors && st.errors.length) {
				$('done-errors').innerHTML = '<details class="msg warn"><summary>' + st.errors.length + ' warning(s) during install</summary><pre>' + esc(st.errors.join('\n')) + '</pre></details>';
			}
		} else {
			show('site-link', false); show('login-link', false);
		}
	}
	$('cleanup-btn').onclick = function () {
		$('cleanup-btn').disabled = true;
		call('cleanup', { delete_archive: $('del-archive').checked ? '1' : '0' }).then(function (d) {
			msg('cleanup-msg', 'Installer files deleted. Redirecting to your site…', 'ok');
			setTimeout(function () { location.href = d.site; }, 1500);
		}).catch(function (e) { $('cleanup-btn').disabled = false; msg('cleanup-msg', esc(e.message), 'err'); });
	};

	loadInfo();
})();
</script>
</body>
</html>
		<?php
	}

	private function chunk_size() {
		$limits = array( 8 * 1048576 );
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $k ) {
			$v = SIA_Util::to_bytes( ini_get( $k ) );
			if ( $v > 0 ) {
				$limits[] = $v - 65536;
			}
		}
		return max( 262144, min( $limits ) );
	}
}

$sc_installer = new SIA_Installer();
$sc_installer->handle();
