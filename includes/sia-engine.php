<?php
/**
 * SIA Migration engine: archive format, database dump/import and search-replace.
 *
 * This file has NO WordPress dependency. It is used by the plugin and is also
 * embedded into the standalone installer.php, so both share exactly one engine.
 *
 * Everything here works in small time-boxed steps. The caller saves the state
 * array between HTTP requests, so there is no limit on file or database size:
 * a big job is simply more steps.
 */

if ( ! defined( 'SIA_MIGRATION_ENGINE' ) ) {

define( 'SIA_MIGRATION_ENGINE', '1.0.0' );

/**
 * Time budget for one step.
 */
class SIA_Timer {
	private $start;
	private $budget;

	public function __construct( $budget = null ) {
		$this->start  = microtime( true );
		$this->budget = null === $budget ? self::default_budget() : $budget;
	}

	public function expired() {
		return ( microtime( true ) - $this->start ) >= $this->budget;
	}

	public static function default_budget() {
		if ( defined( 'SIA_MIGRATION_STEP_SECONDS' ) ) {
			return (float) SIA_MIGRATION_STEP_SECONDS; // can be set in wp-config.php for slow hosts.
		}
		$max    = (int) ini_get( 'max_execution_time' );
		$budget = 20;
		if ( $max > 0 ) {
			$budget = max( 4, min( $budget, $max - 10 ) );
		}
		return $budget;
	}
}

/**
 * Small helpers.
 */
class SIA_Util {

	public static function prepare_request() {
		$budget = SIA_Timer::default_budget(); // read before set_time_limit changes the ini.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		@ignore_user_abort( true );
		$mem = ini_get( 'memory_limit' );
		if ( '-1' !== $mem && self::to_bytes( $mem ) < 268435456 ) {
			@ini_set( 'memory_limit', '256M' );
		}
		return $budget;
	}

	public static function to_bytes( $val ) {
		$val  = trim( (string) $val );
		$num  = (float) $val;
		$unit = strtolower( substr( $val, -1 ) );
		switch ( $unit ) {
			case 'g':
				$num *= 1024;
				// fall through.
			case 'm':
				$num *= 1024;
				// fall through.
			case 'k':
				$num *= 1024;
		}
		return (int) $num;
	}

	public static function json_read( $file ) {
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : null;
	}

	public static function json_write( $file, $data ) {
		$tmp = $file . '.' . mt_rand( 1000, 9999 ) . '.tmp';
		if ( false === file_put_contents( $tmp, json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) ) {
			throw new Exception( 'Cannot write file: ' . $file . ' (disk full or no permission?)' );
		}
		if ( ! @rename( $tmp, $file ) ) {
			@unlink( $file );
			@rename( $tmp, $file );
		}
	}

	public static function random( $len = 16 ) {
		$bytes = function_exists( 'random_bytes' ) ? random_bytes( $len ) : openssl_random_pseudo_bytes( $len );
		return substr( bin2hex( $bytes ), 0, $len );
	}

	/** Block web access to a folder (Apache, LiteSpeed, IIS) and hide its listing. */
	public static function protect_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}
		$files = array(
			'.htaccess'  => "# SIA Migration: deny web access\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'index.php'  => "<?php // Silence is golden.\n",
			'index.html' => '',
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				@file_put_contents( $dir . '/' . $name, $content );
			}
		}
	}

	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return @unlink( $dir );
		}
		$items = @scandir( $dir );
		if ( $items ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) && ! is_link( $path ) ) {
					self::rrmdir( $path );
				} else {
					@unlink( $path );
				}
			}
		}
		return @rmdir( $dir );
	}

	/** A relative archive path is safe if it cannot escape the target folder. */
	public static function safe_rel_path( $name ) {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name || '/' === $name[0] || preg_match( '#^[a-zA-Z]:#', $name ) || false !== strpos( $name, "\0" ) ) {
			return false;
		}
		foreach ( explode( '/', $name ) as $part ) {
			if ( '..' === $part ) {
				return false;
			}
		}
		return $name;
	}

	public static function human_size( $bytes ) {
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;
		$bytes = (float) $bytes;
		while ( $bytes >= 1024 && $i < 4 ) {
			$bytes /= 1024;
			$i++;
		}
		return round( $bytes, $i ? 2 : 0 ) . ' ' . $units[ $i ];
	}

	/** Files whose content is worth compressing. Media and archives are stored as they are. */
	public static function should_compress( $path, $size ) {
		if ( $size < 64 ) {
			return false;
		}
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$skip = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'ico', 'mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'mp3', 'm4a', 'ogg', 'wav', 'flac', 'aac', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'pdf', 'woff', 'woff2', 'siapkg', 'jar', 'docx', 'xlsx', 'pptx', 'odt' );
		return ! in_array( $ext, $skip, true );
	}
}

/**
 * Writes .siapkg archives.
 *
 * Format:  "SIAPKG1\n"  then entries, then "END!".
 * Entry:   "FILE" | name length (uint16) | name | size (uint64) | mtime (uint32) | flags (uint8) | data
 * Data:    flags & 1 (compressed): blocks of [uint32 length][raw deflate], ended by a 0 length.
 *          otherwise: exactly `size` raw bytes.
 *
 * Appending only ever adds to the end of the file, so the job can stop and
 * continue in any later request without rewriting what is already there.
 */
class SIA_Archive_Writer {
	const MAGIC        = "SIAPKG1\n";
	const F_COMPRESSED = 1;
	const BLOCK        = 1048576;

	private $fh;

	/**
	 * @param string   $path      Archive file.
	 * @param int|null $committed Size the archive had at the end of the last finished step.
	 *                            Anything after it (from a request that died) is cut off.
	 */
	public function __construct( $path, $committed = null ) {
		$this->fh = @fopen( $path, 'c+b' );
		if ( ! $this->fh ) {
			throw new Exception( 'Cannot open archive for writing: ' . $path );
		}
		if ( null !== $committed ) {
			ftruncate( $this->fh, (int) $committed );
		}
		fseek( $this->fh, 0, SEEK_END );
		if ( 0 === ftell( $this->fh ) ) {
			$this->raw( self::MAGIC );
		}
	}

	public function raw( $data ) {
		$len  = strlen( $data );
		$done = 0;
		while ( $done < $len ) {
			$w = fwrite( $this->fh, $done ? substr( $data, $done ) : $data );
			if ( ! $w ) {
				throw new Exception( 'Writing the backup file failed. Is the disk full?' );
			}
			$done += $w;
		}
	}

	public function begin_entry( $name, $size, $mtime, $flags ) {
		$this->raw( 'FILE' . pack( 'n', strlen( $name ) ) . $name . pack( 'J', (int) $size ) . pack( 'N', (int) $mtime ) . chr( (int) $flags ) );
	}

	public function block( $data ) {
		if ( '' === $data ) {
			return;
		}
		$c = gzdeflate( $data, 6 );
		$this->raw( pack( 'N', strlen( $c ) ) . $c );
	}

	public function end_compressed() {
		$this->raw( pack( 'N', 0 ) );
	}

	public function add_string( $name, $data ) {
		$this->begin_entry( $name, strlen( $data ), time(), self::F_COMPRESSED );
		for ( $i = 0, $n = strlen( $data ); $i < $n; $i += self::BLOCK ) {
			$this->block( substr( $data, $i, self::BLOCK ) );
		}
		$this->end_compressed();
	}

	/**
	 * Copies a file (or the rest of it) into the archive.
	 *
	 * @param array    $entry ['src','size','flags','offset']; offset is updated.
	 * @param SIA_Timer $timer
	 * @return bool true when the entry is complete, false when time ran out.
	 */
	public function copy_file( array &$entry, SIA_Timer $timer ) {
		$in = @fopen( $entry['src'], 'rb' );
		if ( $in && $entry['offset'] > 0 ) {
			fseek( $in, $entry['offset'] );
		}
		$compressed = $entry['flags'] & self::F_COMPRESSED;
		$remaining  = $entry['size'] - $entry['offset'];
		while ( $remaining > 0 ) {
			$want = (int) min( self::BLOCK, $remaining );
			$data = '';
			while ( $in && strlen( $data ) < $want && ! feof( $in ) ) {
				$chunk = fread( $in, $want - strlen( $data ) );
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				$data .= $chunk;
			}
			if ( strlen( $data ) < $want ) {
				// The file shrank while we were copying it: keep the archive consistent.
				$data .= str_repeat( "\0", $want - strlen( $data ) );
			}
			if ( $compressed ) {
				$this->block( $data );
			} else {
				$this->raw( $data );
			}
			$entry['offset'] += $want;
			$remaining       -= $want;
			if ( $remaining > 0 && $timer->expired() ) {
				if ( $in ) {
					fclose( $in );
				}
				return false;
			}
		}
		if ( $in ) {
			fclose( $in );
		}
		if ( $compressed ) {
			$this->end_compressed();
		}
		return true;
	}

	public function finish() {
		$this->raw( 'END!' );
	}

	public function size() {
		fflush( $this->fh );
		return ftell( $this->fh );
	}

	public function close() {
		if ( $this->fh ) {
			fflush( $this->fh );
			fclose( $this->fh );
			$this->fh = null;
		}
	}
}

/**
 * Reads .siapkg archives, in resumable steps.
 */
class SIA_Archive_Reader {
	private $fh;
	public $path;

	public function __construct( $path ) {
		$this->path = $path;
		$this->fh   = @fopen( $path, 'rb' );
		if ( ! $this->fh ) {
			throw new Exception( 'Cannot open the backup file: ' . basename( $path ) );
		}
		if ( SIA_Archive_Writer::MAGIC !== fread( $this->fh, strlen( SIA_Archive_Writer::MAGIC ) ) ) {
			throw new Exception( basename( $path ) . ' is not a SIA Migration backup file.' );
		}
	}

	public function seek( $pos ) {
		fseek( $this->fh, (int) $pos );
	}

	public function tell() {
		return ftell( $this->fh );
	}

	private function read_exact( $n ) {
		$data = '';
		while ( strlen( $data ) < $n ) {
			$chunk = fread( $this->fh, $n - strlen( $data ) );
			if ( false === $chunk || '' === $chunk ) {
				throw new Exception( 'The backup file ends too early. It is incomplete or was damaged during upload/download.' );
			}
			$data .= $chunk;
		}
		return $data;
	}

	/** Reads the next entry header. Returns null at the end of the archive. */
	public function next_header() {
		$at  = $this->tell();
		$tag = $this->read_exact( 4 );
		if ( 'END!' === $tag ) {
			return null;
		}
		if ( 'FILE' !== $tag ) {
			throw new Exception( 'The backup file is damaged (bad entry at byte ' . $at . ').' );
		}
		$nl    = unpack( 'n', $this->read_exact( 2 ) );
		$name  = $this->read_exact( $nl[1] );
		$size  = unpack( 'J', $this->read_exact( 8 ) );
		$mtime = unpack( 'N', $this->read_exact( 4 ) );
		$flags = ord( $this->read_exact( 1 ) );
		return array(
			'name'    => $name,
			'size'    => $size[1],
			'mtime'   => $mtime[1],
			'flags'   => $flags,
			'written' => 0,
			'dest'    => null,
		);
	}

	/**
	 * Extracts (or skips, when dest is null) the data of the current entry.
	 * The reader must be positioned at the entry's data, or where the last call stopped.
	 *
	 * @return bool true when the entry is complete, false when time ran out.
	 */
	public function extract_data( array &$entry, SIA_Timer $timer ) {
		$out = null;
		if ( ! empty( $entry['dest'] ) ) {
			$dir = dirname( $entry['dest'] );
			if ( ! is_dir( $dir ) ) {
				@mkdir( $dir, 0755, true );
			}
			if ( is_dir( $entry['dest'] ) ) {
				$entry['error'] = 'a folder with that name exists';
			} else {
				$out = @fopen( $entry['dest'], 'c+b' );
				if ( $out ) {
					ftruncate( $out, $entry['written'] );
					fseek( $out, 0, SEEK_END );
				} else {
					$entry['error'] = 'cannot write file (permissions?)';
				}
			}
		}

		if ( $entry['flags'] & SIA_Archive_Writer::F_COMPRESSED ) {
			while ( true ) {
				$n = unpack( 'N', $this->read_exact( 4 ) );
				$n = $n[1];
				if ( 0 === $n ) {
					break;
				}
				$raw = $this->read_exact( $n );
				if ( $out ) {
					$data = gzinflate( $raw );
					if ( false === $data ) {
						throw new Exception( 'The backup file is damaged (cannot decompress ' . $entry['name'] . ').' );
					}
					fwrite( $out, $data );
					$entry['written'] += strlen( $data );
				}
				if ( $timer->expired() ) {
					if ( $out ) {
						fclose( $out );
					}
					return false;
				}
			}
		} else {
			$remaining = $entry['size'] - $entry['written'];
			while ( $remaining > 0 ) {
				$chunk = $this->read_exact( (int) min( SIA_Archive_Writer::BLOCK, $remaining ) );
				if ( $out ) {
					fwrite( $out, $chunk );
				}
				$entry['written'] += strlen( $chunk );
				$remaining        -= strlen( $chunk );
				if ( $remaining > 0 && $timer->expired() ) {
					if ( $out ) {
						fclose( $out );
					}
					return false;
				}
			}
		}
		if ( $out ) {
			fclose( $out );
			if ( $entry['mtime'] ) {
				@touch( $entry['dest'], $entry['mtime'] );
			}
		}
		return true;
	}

	/** Reads a small entry completely into memory. */
	public function read_string( array $entry ) {
		$data = '';
		if ( $entry['flags'] & SIA_Archive_Writer::F_COMPRESSED ) {
			while ( true ) {
				$n = unpack( 'N', $this->read_exact( 4 ) );
				if ( 0 === $n[1] ) {
					break;
				}
				$data .= gzinflate( $this->read_exact( $n[1] ) );
			}
		} else {
			$data = $entry['size'] > 0 ? $this->read_exact( $entry['size'] ) : '';
		}
		return $data;
	}

	/** The manifest is always the first entry. */
	public static function read_manifest( $path ) {
		$r     = new self( $path );
		$entry = $r->next_header();
		if ( ! $entry || 'sia-manifest.json' !== $entry['name'] ) {
			throw new Exception( 'The backup file has no manifest.' );
		}
		$manifest = json_decode( $r->read_string( $entry ), true );
		if ( ! is_array( $manifest ) ) {
			throw new Exception( 'The backup manifest cannot be read.' );
		}
		$manifest['_data_start'] = strlen( SIA_Archive_Writer::MAGIC );
		$r->close();
		return $manifest;
	}

	public function close() {
		if ( $this->fh ) {
			fclose( $this->fh );
			$this->fh = null;
		}
	}
}

/**
 * Minimal mysqli wrapper (independent of $wpdb, so the installer can use it too).
 */
class SIA_DB {
	public $link;

	public function __construct( $host, $user, $pass, $name ) {
		if ( ! function_exists( 'mysqli_init' ) ) {
			throw new Exception( 'The PHP mysqli extension is required.' );
		}
		mysqli_report( MYSQLI_REPORT_OFF );
		list( $h, $port, $socket ) = self::parse_host( $host );
		$this->link = mysqli_init();
		@mysqli_options( $this->link, MYSQLI_OPT_CONNECT_TIMEOUT, 15 );
		if ( ! @mysqli_real_connect( $this->link, $h, $user, $pass, $name, $port, $socket ) ) {
			throw new Exception( 'Database connection failed: ' . mysqli_connect_error() );
		}
		if ( ! @mysqli_set_charset( $this->link, 'utf8mb4' ) ) {
			@mysqli_set_charset( $this->link, 'utf8' );
		}
		@mysqli_query( $this->link, "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
	}

	/** Same rules as WordPress: "host", "host:port", "host:/path/socket", "[ipv6]:port". */
	public static function parse_host( $host ) {
		$port   = null;
		$socket = null;
		$host   = trim( $host );
		if ( '' === $host ) {
			$host = 'localhost';
		}
		if ( preg_match( '/^\[([^\]]+)\](?::(\d+))?$/', $host, $m ) ) {
			return array( $m[1], isset( $m[2] ) ? (int) $m[2] : null, null );
		}
		$pos = strpos( $host, ':' );
		if ( false !== $pos && substr_count( $host, ':' ) === 1 ) {
			$rest = substr( $host, $pos + 1 );
			$host = substr( $host, 0, $pos );
			if ( ctype_digit( $rest ) ) {
				$port = (int) $rest;
			} else {
				$socket = $rest;
			}
		} elseif ( false === $pos && '/' === $host[0] ) {
			$socket = $host;
			$host   = 'localhost';
		}
		return array( $host, $port, $socket );
	}

	public function query( $sql ) {
		return mysqli_query( $this->link, $sql );
	}

	public function error() {
		return mysqli_error( $this->link );
	}

	public function errno() {
		return mysqli_errno( $this->link );
	}

	public function esc( $s ) {
		return mysqli_real_escape_string( $this->link, (string) $s );
	}

	public function rows( $sql, $mode = MYSQLI_ASSOC ) {
		$res = $this->query( $sql );
		if ( ! $res ) {
			throw new Exception( 'Database error: ' . $this->error() );
		}
		$rows = array();
		while ( $row = mysqli_fetch_array( $res, $mode ) ) {
			$rows[] = $row;
		}
		mysqli_free_result( $res );
		return $rows;
	}

	public function col( $sql, $i = 0 ) {
		$out = array();
		foreach ( $this->rows( $sql, MYSQLI_NUM ) as $r ) {
			$out[] = $r[ $i ];
		}
		return $out;
	}

	public static function q( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	public function tables_with_prefix( $prefix ) {
		$out = array();
		foreach ( $this->rows( 'SHOW FULL TABLES', MYSQLI_NUM ) as $r ) {
			if ( 'BASE TABLE' === strtoupper( $r[1] ) && ( '' === $prefix || 0 === strpos( $r[0], $prefix ) ) ) {
				$out[] = $r[0];
			}
		}
		return $out;
	}

	/** Column info and primary key of a table. */
	public function table_info( $table ) {
		$cols = array();
		$pk   = array();
		foreach ( $this->rows( 'SHOW FULL COLUMNS FROM ' . self::q( $table ) ) as $c ) {
			$generated = false !== stripos( $c['Extra'], 'GENERATED' );
			$cols[]    = array(
				'name'      => $c['Field'],
				'type'      => strtolower( $c['Type'] ),
				'generated' => $generated,
			);
			if ( 'PRI' === $c['Key'] ) {
				$pk[] = $c['Field'];
			}
		}
		$int_pk = false;
		if ( 1 === count( $pk ) ) {
			foreach ( $cols as $c ) {
				if ( $c['name'] === $pk[0] && preg_match( '/^(tiny|small|medium|big)?int/', $c['type'] ) ) {
					$int_pk = true;
				}
			}
		}
		return array(
			'cols'   => $cols,
			'pk'     => $pk,
			'int_pk' => $int_pk,
		);
	}

	public function close() {
		if ( $this->link ) {
			@mysqli_close( $this->link );
			$this->link = null;
		}
	}
}

/**
 * Dumps tables as SQL into an archive entry, a few thousand rows at a time.
 * Every statement is on one line, so the importer can read it line by line.
 */
class SIA_DB_Dumper {
	const ROWS     = 1000;
	const STMT_MAX = 1000000;
	const BUF_MAX  = 2000000;

	private $db;
	private $writer;
	private $buf = '';

	public function __construct( SIA_DB $db, SIA_Archive_Writer $writer ) {
		$this->db     = $db;
		$this->writer = $writer;
	}

	public static function init_state( SIA_DB $db, $prefix ) {
		$tables = $db->tables_with_prefix( $prefix );
		$total  = 0;
		foreach ( $db->rows( 'SHOW TABLE STATUS' ) as $s ) {
			if ( in_array( $s['Name'], $tables, true ) ) {
				$total += (int) $s['Rows'];
			}
		}
		return array(
			'tables'     => $tables,
			'ti'         => 0,
			'started'    => false,
			'last'       => null,
			'offset'     => 0,
			'rows_done'  => 0,
			'rows_total' => max( 1, $total ),
			'header'     => false,
		);
	}

	private function out( $s ) {
		$this->buf .= $s;
		if ( strlen( $this->buf ) >= self::BUF_MAX ) {
			$this->flush();
		}
	}

	private function flush() {
		$this->writer->block( $this->buf );
		$this->buf = '';
	}

	/** @return bool true when all tables are dumped. */
	public function step( array &$st, SIA_Timer $timer ) {
		if ( ! $st['header'] ) {
			$this->out( "-- SIA Migration database dump\n" );
			$this->out( "SET NAMES utf8mb4;\n" );
			$this->out( "SET foreign_key_checks = 0;\n" );
			$this->out( "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n" );
			$st['header'] = true;
		}
		while ( $st['ti'] < count( $st['tables'] ) ) {
			$table = $st['tables'][ $st['ti'] ];
			if ( ! $st['started'] ) {
				$this->begin_table( $table, $st );
			}
			if ( $this->dump_rows( $table, $st, $timer ) ) {
				$st['ti']++;
				$st['started'] = false;
			}
			if ( $timer->expired() ) {
				break;
			}
		}
		$this->flush();
		return $st['ti'] >= count( $st['tables'] );
	}

	private function begin_table( $table, array &$st ) {
		$create = $this->db->rows( 'SHOW CREATE TABLE ' . SIA_DB::q( $table ), MYSQLI_NUM );
		$sql    = str_replace( array( "\r\n", "\r", "\n" ), ' ', $create[0][1] );
		$this->out( 'DROP TABLE IF EXISTS ' . SIA_DB::q( $table ) . ";\n" );
		$this->out( $sql . ";\n" );

		$info = $this->db->table_info( $table );
		$cols = array();
		foreach ( $info['cols'] as $c ) {
			if ( ! $c['generated'] ) {
				$cols[] = $c['name'];
			}
		}
		$st['cols']    = $cols;
		$st['pk']      = $info['pk'];
		$st['int_pk']  = $info['int_pk'];
		$st['last']    = null;
		$st['offset']  = 0;
		$st['started'] = true;
	}

	private function dump_rows( $table, array &$st, SIA_Timer $timer ) {
		$qcols  = implode( ', ', array_map( array( 'SIA_DB', 'q' ), $st['cols'] ) );
		$insert = 'INSERT INTO ' . SIA_DB::q( $table ) . ' (' . $qcols . ') VALUES ';
		$pk_idx = $st['int_pk'] ? array_search( $st['pk'][0], $st['cols'], true ) : false;

		while ( true ) {
			if ( false !== $pk_idx ) {
				$where = null === $st['last'] ? '' : ' WHERE ' . SIA_DB::q( $st['pk'][0] ) . ' > ' . $st['last'];
				$sql   = "SELECT $qcols FROM " . SIA_DB::q( $table ) . $where . ' ORDER BY ' . SIA_DB::q( $st['pk'][0] ) . ' LIMIT ' . self::ROWS;
			} else {
				$order = $st['pk'] ? ' ORDER BY ' . implode( ', ', array_map( array( 'SIA_DB', 'q' ), $st['pk'] ) ) : '';
				$sql   = "SELECT $qcols FROM " . SIA_DB::q( $table ) . $order . ' LIMIT ' . (int) $st['offset'] . ', ' . self::ROWS;
			}
			$res = $this->db->query( $sql );
			if ( ! $res ) {
				throw new Exception( 'Reading table ' . $table . ' failed: ' . $this->db->error() );
			}
			$hex = array();
			foreach ( mysqli_fetch_fields( $res ) as $i => $f ) {
				$binary_types = array( MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_VAR_STRING, MYSQLI_TYPE_STRING, MYSQLI_TYPE_BIT, MYSQLI_TYPE_GEOMETRY );
				if ( 63 === (int) $f->charsetnr && in_array( $f->type, $binary_types, true ) ) {
					$hex[ $i ] = true;
				}
			}
			$count = 0;
			$stmt  = '';
			while ( $row = mysqli_fetch_row( $res ) ) {
				$vals = array();
				foreach ( $row as $i => $v ) {
					if ( null === $v ) {
						$vals[] = 'NULL';
					} elseif ( isset( $hex[ $i ] ) ) {
						$vals[] = '' === $v ? "''" : '0x' . bin2hex( $v );
					} else {
						$vals[] = "'" . $this->db->esc( $v ) . "'";
					}
				}
				$tuple = '(' . implode( ',', $vals ) . ')';
				if ( '' === $stmt ) {
					$stmt = $insert . $tuple;
				} else {
					$stmt .= ',' . $tuple;
				}
				if ( strlen( $stmt ) >= self::STMT_MAX ) {
					$this->out( $stmt . ";\n" );
					$stmt = '';
				}
				if ( false !== $pk_idx ) {
					$st['last'] = (string) (int) $row[ $pk_idx ] === (string) $row[ $pk_idx ] ? $row[ $pk_idx ] : "'" . $this->db->esc( $row[ $pk_idx ] ) . "'";
				}
				$count++;
			}
			mysqli_free_result( $res );
			if ( '' !== $stmt ) {
				$this->out( $stmt . ";\n" );
			}
			$st['offset']    += $count;
			$st['rows_done'] += $count;

			if ( $count < self::ROWS ) {
				return true;
			}
			if ( $timer->expired() ) {
				return false;
			}
		}
	}
}

/**
 * Imports a SIA Migration SQL file in resumable steps.
 */
class SIA_DB_Importer {

	public static function init_state( $sql_file ) {
		return array(
			'pos'    => 0,
			'size'   => max( 1, (int) @filesize( $sql_file ) ),
			'done_q' => 0,
			'errors' => array(),
			'nerr'   => 0,
		);
	}

	/** @return bool true when the whole file is imported. */
	public static function step( SIA_DB $db, $sql_file, array &$st, SIA_Timer $timer ) {
		$fh = @fopen( $sql_file, 'rb' );
		if ( ! $fh ) {
			throw new Exception( 'Cannot read the database file.' );
		}
		fseek( $fh, $st['pos'] );
		$stmt = '';
		while ( true ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			$stmt .= $line;
			$trim  = rtrim( $stmt );
			if ( '' === $trim || 0 === strpos( $trim, '-- ' ) ) {
				$stmt       = '';
				$st['pos']  = ftell( $fh );
				continue;
			}
			if ( ';' !== substr( $trim, -1 ) ) {
				continue; // statement continues on the next line.
			}
			self::run( $db, $trim, $st );
			$stmt      = '';
			$st['pos'] = ftell( $fh );
			$st['done_q']++;
			if ( $timer->expired() ) {
				break;
			}
		}
		$eof = feof( $fh ) && '' === $stmt;
		fclose( $fh );
		return $eof;
	}

	private static function run( SIA_DB $db, $sql, array &$st ) {
		if ( $db->query( $sql ) ) {
			return;
		}
		$errno = $db->errno();
		// Collation/charset from a newer MySQL/MariaDB than this server knows.
		if ( 1273 === $errno || 1115 === $errno ) {
			$fixed = preg_replace( '/utf8mb4_(0900|uca1400)_[a-z0-9_]+/i', 'utf8mb4_unicode_ci', $sql );
			$fixed = preg_replace( '/utf8mb3_[a-z0-9_]+/i', 'utf8_general_ci', $fixed );
			$fixed = str_ireplace( 'utf8mb3', 'utf8', $fixed );
			if ( $db->query( $fixed ) ) {
				return;
			}
			$fixed = str_ireplace( array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', 'utf8mb4' ), array( 'utf8_unicode_ci', 'utf8_unicode_ci', 'utf8' ), $fixed );
			if ( $db->query( $fixed ) ) {
				return;
			}
		}
		$st['nerr']++;
		if ( count( $st['errors'] ) < 50 ) {
			$st['errors'][] = $db->error() . ' — ' . substr( $sql, 0, 200 );
		}
	}
}

/**
 * Replaces strings inside serialized PHP data without unserializing it, so
 * objects of classes that are not loaded keep working and lengths stay correct.
 */
class SIA_Serial {

	public static function looks_serialized( $s ) {
		return strlen( $s ) >= 4 && preg_match( '/^(a|O|s|i|b|d|C):|^N;$/', $s ) && ( ';' === substr( $s, -1 ) || '}' === substr( $s, -1 ) );
	}

	/** @return string|false Replaced serialized string, or false when $s is not valid serialized data. */
	public static function replace( $s, array $pairs ) {
		$p   = 0;
		$out = '';
		if ( ! self::value( $s, $p, $out, $pairs ) || strlen( $s ) !== $p ) {
			return false;
		}
		return $out;
	}

	public static function replace_any( $s, array $pairs ) {
		if ( self::looks_serialized( $s ) ) {
			$r = self::replace( $s, $pairs );
			if ( false !== $r ) {
				return $r;
			}
		}
		return strtr( $s, $pairs );
	}

	private static function value( $s, &$p, &$out, $pairs ) {
		$len = strlen( $s );
		if ( $p >= $len ) {
			return false;
		}
		$t = $s[ $p ];
		switch ( $t ) {
			case 'N':
				if ( 'N;' !== substr( $s, $p, 2 ) ) {
					return false;
				}
				$out .= 'N;';
				$p   += 2;
				return true;

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				if ( ':' !== substr( $s, $p + 1, 1 ) ) {
					return false;
				}
				$e = strpos( $s, ';', $p );
				if ( false === $e ) {
					return false;
				}
				$out .= substr( $s, $p, $e - $p + 1 );
				$p    = $e + 1;
				return true;

			case 's':
				if ( ':' !== substr( $s, $p + 1, 1 ) ) {
					return false;
				}
				$c = strpos( $s, ':', $p + 2 );
				if ( false === $c ) {
					return false;
				}
				$n = substr( $s, $p + 2, $c - $p - 2 );
				if ( ! ctype_digit( $n ) ) {
					return false;
				}
				$n = (int) $n;
				if ( '"' !== substr( $s, $c + 1, 1 ) || '";' !== substr( $s, $c + 2 + $n, 2 ) ) {
					return false;
				}
				$str = substr( $s, $c + 2, $n );
				$new = self::replace_any( $str, $pairs );
				$out .= 's:' . strlen( $new ) . ':"' . $new . '";';
				$p    = $c + 4 + $n;
				return true;

			case 'a':
				if ( ! preg_match( '/\Ga:(\d+):\{/', $s, $m, 0, $p ) ) {
					return false;
				}
				$out .= $m[0];
				$p   += strlen( $m[0] );
				for ( $i = 0, $n = 2 * (int) $m[1]; $i < $n; $i++ ) {
					if ( ! self::value( $s, $p, $out, $pairs ) ) {
						return false;
					}
				}
				if ( '}' !== substr( $s, $p, 1 ) ) {
					return false;
				}
				$out .= '}';
				$p++;
				return true;

			case 'O':
				if ( ! preg_match( '/\GO:(\d+):"/', $s, $m, 0, $p ) ) {
					return false;
				}
				$cl  = (int) $m[1];
				$hdr = strlen( $m[0] ) + $cl;
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $p + $hdr ) ) {
					return false;
				}
				$out .= substr( $s, $p, $hdr ) . $m2[0];
				$p   += $hdr + strlen( $m2[0] );
				for ( $i = 0, $n = 2 * (int) $m2[1]; $i < $n; $i++ ) {
					if ( ! self::value( $s, $p, $out, $pairs ) ) {
						return false;
					}
				}
				if ( '}' !== substr( $s, $p, 1 ) ) {
					return false;
				}
				$out .= '}';
				$p++;
				return true;

			case 'C':
				// Custom-serialized object: opaque payload, copied as is.
				if ( ! preg_match( '/\GC:(\d+):"/', $s, $m, 0, $p ) ) {
					return false;
				}
				$hdr = strlen( $m[0] ) + (int) $m[1];
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $p + $hdr ) ) {
					return false;
				}
				$total = $hdr + strlen( $m2[0] ) + (int) $m2[1] + 1;
				if ( '}' !== substr( $s, $p + $total - 1, 1 ) ) {
					return false;
				}
				$out .= substr( $s, $p, $total );
				$p   += $total;
				return true;

			case 'E':
				if ( ! preg_match( '/\GE:(\d+):"/', $s, $m, 0, $p ) ) {
					return false;
				}
				$total = strlen( $m[0] ) + (int) $m[1] + 2;
				$out  .= substr( $s, $p, $total );
				$p    += $total;
				return true;
		}
		return false;
	}
}

/**
 * Replaces the old site URL and path with the new ones in every table, in steps.
 */
class SIA_Search_Replace {
	const ROWS = 500;

	/** Builds the replacement pairs for a move from old URL/path to new URL/path. */
	public static function pairs( $old_url, $new_url, $old_path, $new_path ) {
		$pairs   = array();
		$old_url = rtrim( $old_url, '/' );
		$new_url = rtrim( $new_url, '/' );
		if ( $old_url && $new_url && $old_url !== $new_url ) {
			$old_rel = preg_replace( '#^https?:#i', '', $old_url ); // //example.com/path
			$new_rel = preg_replace( '#^https?:#i', '', $new_url );
			$variants = array(
				'http:' . $old_rel  => $new_url,
				'https:' . $old_rel => $new_url,
				$old_rel            => $new_rel,
			);
			foreach ( $variants as $from => $to ) {
				$pairs[ $from ]                           = $to;
				$pairs[ str_replace( '/', '\/', $from ) ] = str_replace( '/', '\/', $to );
				$pairs[ rawurlencode( $from ) ]           = rawurlencode( $to );
			}
		}
		$old_path = rtrim( str_replace( '\\', '/', (string) $old_path ), '/' );
		$new_path = rtrim( str_replace( '\\', '/', (string) $new_path ), '/' );
		if ( strlen( $old_path ) > 1 && $new_path && $old_path !== $new_path ) {
			$pairs[ $old_path . '/' ]                           = $new_path . '/';
			$pairs[ str_replace( '/', '\/', $old_path . '/' ) ] = str_replace( '/', '\/', $new_path . '/' );
		}
		foreach ( $pairs as $from => $to ) {
			if ( $from === $to ) {
				unset( $pairs[ $from ] );
			}
		}
		return $pairs;
	}

	public static function init_state( SIA_DB $db, $prefix ) {
		return array(
			'tables'  => $db->tables_with_prefix( $prefix ),
			'ti'      => 0,
			'started' => false,
			'last'    => null,
			'offset'  => 0,
			'changed' => 0,
		);
	}

	/** @return bool true when all tables are done. */
	public static function step( SIA_DB $db, array $pairs, array &$st, SIA_Timer $timer ) {
		if ( ! $pairs ) {
			return true;
		}
		while ( $st['ti'] < count( $st['tables'] ) ) {
			if ( self::table( $db, $st['tables'][ $st['ti'] ], $pairs, $st, $timer ) ) {
				$st['ti']++;
				$st['started'] = false;
			}
			if ( $timer->expired() ) {
				break;
			}
		}
		return $st['ti'] >= count( $st['tables'] );
	}

	private static function table( SIA_DB $db, $table, array $pairs, array &$st, SIA_Timer $timer ) {
		if ( ! $st['started'] ) {
			$info = $db->table_info( $table );
			$text = array();
			foreach ( $info['cols'] as $c ) {
				if ( ! $c['generated'] && preg_match( '/char|text|json|enum|set/', $c['type'] ) && ! preg_match( '/^(enum|set)/', $c['type'] ) ) {
					$text[] = $c['name'];
				}
			}
			$st['text']    = $text;
			$st['pk']      = $info['pk'];
			$st['int_pk']  = $info['int_pk'];
			$st['allcols'] = array_map(
				function ( $c ) {
					return $c['name'];
				},
				array_filter(
					$info['cols'],
					function ( $c ) {
						return ! $c['generated'];
					}
				)
			);
			$st['last']    = null;
			$st['offset']  = 0;
			$st['started'] = true;
		}
		if ( ! $st['text'] ) {
			return true;
		}
		$qt   = SIA_DB::q( $table );
		$keys = $st['pk'] ? $st['pk'] : array_values( $st['allcols'] );
		$sel  = array_unique( array_merge( $keys, $st['text'] ) );
		$qsel = implode( ', ', array_map( array( 'SIA_DB', 'q' ), $sel ) );

		// Only rows that contain one of the search strings.
		$likes = array();
		foreach ( $st['text'] as $c ) {
			foreach ( array_keys( $pairs ) as $from ) {
				$likes[] = SIA_DB::q( $c ) . " LIKE '%" . $db->esc( addcslashes( $from, '\\%_' ) ) . "%'";
			}
		}
		$filter = '(' . implode( ' OR ', $likes ) . ')';

		while ( true ) {
			if ( $st['int_pk'] ) {
				$pk    = SIA_DB::q( $st['pk'][0] );
				$where = ' WHERE ' . $filter . ( null === $st['last'] ? '' : " AND $pk > " . (int) $st['last'] );
				$sql   = "SELECT $qsel FROM $qt $where ORDER BY $pk LIMIT " . self::ROWS;
			} else {
				// Rows stop matching once they are replaced, so the offset only counts rows we left unchanged.
				$order = $st['pk'] ? ' ORDER BY ' . implode( ', ', array_map( array( 'SIA_DB', 'q' ), $st['pk'] ) ) : '';
				$sql   = "SELECT $qsel FROM $qt WHERE $filter $order LIMIT " . (int) $st['offset'] . ', ' . self::ROWS;
			}
			$rows = $db->rows( $sql );
			foreach ( $rows as $row ) {
				$set = array();
				foreach ( $st['text'] as $c ) {
					if ( null === $row[ $c ] || '' === $row[ $c ] ) {
						continue;
					}
					$new = SIA_Serial::replace_any( $row[ $c ], $pairs );
					if ( $new !== $row[ $c ] ) {
						$set[] = SIA_DB::q( $c ) . " = '" . $db->esc( $new ) . "'";
					}
				}
				if ( $st['int_pk'] ) {
					$st['last'] = $row[ $st['pk'][0] ];
				}
				if ( ! $set ) {
					$st['offset']++;
					continue;
				}
				$where = array();
				foreach ( $keys as $k ) {
					$where[] = null === $row[ $k ] ? SIA_DB::q( $k ) . ' IS NULL' : SIA_DB::q( $k ) . " = '" . $db->esc( $row[ $k ] ) . "'";
				}
				if ( $db->query( "UPDATE $qt SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) . ' LIMIT 1' ) ) {
					$st['changed']++;
				} else {
					$st['offset']++; // could not update: do not select it again.
				}
			}
			if ( count( $rows ) < self::ROWS ) {
				return true;
			}
			if ( $timer->expired() ) {
				return false;
			}
		}
	}
}

} // end if SIA_MIGRATION_ENGINE
