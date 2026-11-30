<?php
/**
 * The backup files on disk.
 *
 * @package WP-DBManager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists, parses, prunes and serves the files in the backup folder.
 *
 * @since 3.0.0
 */
class WP_DBManager_Backups {

	/**
	 * Whether a folder can be used as the backup folder.
	 *
	 * Readable and a directory. The pre-3.0.0 version also tried to reject an
	 * empty folder with `scandir( $folder ) <= 2`, comparing an array to an
	 * integer - which is always false, so the check never once fired. Making it
	 * count() would have been worse than leaving it broken: a backup folder with
	 * nothing in it yet is perfectly valid, and rejecting it would have stopped
	 * scheduled backups on exactly the sites that had never taken one.
	 *
	 * @param string $folder Path to check.
	 * @return bool
	 */
	public static function is_folder_valid( $folder ) {
		if ( '' === $folder || ! is_readable( $folder ) ) {
			return false;
		}

		return is_dir( $folder );
	}

	/**
	 * The extension of a file name, without the dot.
	 *
	 * The false check is not decoration. strrchr() returns false for a name with
	 * no dot in it, and substr( '', 1 ) then returns false on PHP 7.4 but '' on
	 * PHP 8 - so without this the return type depended on the PHP version.
	 *
	 * @param string $file_name File name.
	 * @return string
	 */
	public static function file_ext( $file_name ) {
		$dot = strrchr( $file_name, '.' );

		return false === $dot ? '' : substr( $dot, 1 );
	}

	/**
	 * Format a byte count for display.
	 *
	 * @param int $raw_size Size in bytes.
	 * @return string Localised size with a unit.
	 */
	public static function format_size( $raw_size ) {
		if ( $raw_size / GB_IN_BYTES > 1 ) {
			return number_format_i18n( $raw_size / GB_IN_BYTES, 1 ) . ' ' . __( 'GiB', 'wp-dbmanager' );
		} elseif ( $raw_size / MB_IN_BYTES > 1 ) {
			return number_format_i18n( $raw_size / MB_IN_BYTES, 1 ) . ' ' . __( 'MiB', 'wp-dbmanager' );
		} elseif ( $raw_size / KB_IN_BYTES > 1 ) {
			return number_format_i18n( $raw_size / KB_IN_BYTES, 1 ) . ' ' . __( 'KiB', 'wp-dbmanager' );
		}

		return number_format_i18n( $raw_size, 0 ) . ' ' . __( 'bytes', 'wp-dbmanager' );
	}

	/**
	 * List the backup files in a folder, oldest first.
	 *
	 * Returned as a list rather than keyed by mtime: two files written in the
	 * same second would otherwise collide and one would never be seen.
	 *
	 * @param string|null $path Backup folder path, or null for the configured one.
	 * @return array List of arrays with name and mtime keys.
	 */
	public static function all( $path = null ) {
		$path  = ( null === $path ) ? WP_DBManager_Options::backup_path() : $path;
		$files = array();

		if ( ! self::is_folder_valid( $path ) ) {
			return $files;
		}

		$handle = opendir( $path );

		if ( false === $handle ) {
			return $files;
		}

		$file = readdir( $handle );

		while ( false !== $file ) {
			$ext = self::file_ext( $file );

			if ( '.' !== $file && '..' !== $file && '.htaccess' !== $file && ( 'sql' === $ext || 'gz' === $ext ) ) {
				$files[] = array(
					'name'  => $file,
					'mtime' => filemtime( $path . '/' . $file ),
				);
			}

			$file = readdir( $handle );
		}

		closedir( $handle );

		usort( $files, array( __CLASS__, 'compare' ) );

		return $files;
	}

	/**
	 * Compare two backup files by modification time.
	 *
	 * @param array $a First file, with name and mtime keys.
	 * @param array $b Second file, with name and mtime keys.
	 * @return int
	 */
	public static function compare( $a, $b ) {
		if ( $a['mtime'] === $b['mtime'] ) {
			return strcmp( $a['name'], $b['name'] );
		}

		return ( $a['mtime'] < $b['mtime'] ) ? -1 : 1;
	}

	/**
	 * Put a random token in front of a file name.
	 *
	 * Forty characters, so that it cannot be mistaken for an md5.
	 *
	 * @since 4.0.1
	 *
	 * @param string $filename File name.
	 * @return string
	 */
	public static function unguessable_name( $filename ) {
		return bin2hex( random_bytes( 20 ) ) . '_-_' . $filename;
	}

	/**
	 * Rename the dumps that earlier versions left under a guessable name.
	 *
	 * Not given their md5: hashing a large dump here could time out the request
	 * that runs the upgrade.
	 *
	 * @since 4.0.1
	 *
	 * @return void
	 */
	public static function secure_names() {
		$path = WP_DBManager_Options::backup_path();

		if ( ! self::is_folder_valid( $path ) || ! wp_is_writable( $path ) ) {
			return;
		}

		foreach ( self::all( $path ) as $file ) {
			$filepath = $path . '/' . $file['name'];

			if ( preg_match( '/^\d+_-_/', $file['name'] ) && is_file( $filepath ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- WP_Filesystem is not initialised on the front-end request an upgrade can run on, and its move() copies when it cannot rename.
				rename( $filepath, $path . '/' . self::unguessable_name( $file['name'] ) );
			}
		}

		// No later backup overwrites this one, and it may hold the password.
		if ( is_file( $path . '/wp-dbmanager.bat' ) ) {
			wp_delete_file( $path . '/wp-dbmanager.bat' );
		}
	}

	/**
	 * Break a backup file name into its parts.
	 *
	 * @param string $filename Backup file name.
	 * @return array Checksum, timestamp, database, name and formatted date.
	 */
	public static function parse_filename( $filename ) {
		$parts = explode( '_-_', $filename );

		if ( count( $parts ) > 2 ) {
			$file = array(
				// A name still carrying its random token has no checksum yet.
				'checksum'  => preg_match( '/^[0-9a-f]{40}$/', $parts[0] ) ? '-' : $parts[0],
				'timestamp' => $parts[1],
				'database'  => $parts[2],
			);
		} else {
			$file = array(
				'checksum'  => '-',
				'timestamp' => $parts[0],
				'database'  => ! empty( $parts[1] ) ? $parts[1] : $filename,
			);
		}

		$file['name'] = $filename;

		if ( is_numeric( $file['timestamp'] ) ) {
			$file['formatted_date'] = WP_DBManager::format_timestamp( $file['timestamp'] );
		} else {
			$file['formatted_date'] = '-';
		}

		return $file;
	}

	/**
	 * The parsed name of a backup file along with its size.
	 *
	 * @param string $filepath Full path to the backup file.
	 * @return array File parts plus path, size and formatted size.
	 */
	public static function parse_file( $filepath ) {
		$file = self::parse_filename( basename( $filepath ) );

		$file['path']           = dirname( $filepath );
		$file['size']           = filesize( $filepath );
		$file['formatted_size'] = self::format_size( $file['size'] );

		return $file;
	}

	/**
	 * Prune the oldest backups so the configured maximum is not exceeded.
	 *
	 * Leaves room for the backup that is about to be written, which is why the
	 * comparison is >= rather than >.
	 *
	 * @return void
	 */
	public static function prune() {
		$options    = WP_DBManager_Options::get();
		$max_backup = (int) $options['max_backup'];

		// A limit below one is treated as no limit. Deleting every backup the
		// site has is never what somebody meant by "maximum 0".
		if ( $max_backup < 1 ) {
			return;
		}

		$files = self::all( $options['path'] );
		$total = count( $files );

		while ( $total >= $max_backup && ! empty( $files ) ) {
			--$total;
			$oldest = array_shift( $files );
			wp_delete_file( $options['path'] . '/' . $oldest['name'] );
		}
	}

	/**
	 * Resolve a submitted file name to a real file inside the backup folder.
	 *
	 * @param string $filename Submitted file name.
	 * @return string|false Absolute path, or false when it is not a backup file.
	 */
	public static function resolve( $filename ) {
		$options = WP_DBManager_Options::get();

		$clean = sanitize_file_name( $filename );
		$clean = str_replace( 'sql_.gz', 'sql.gz', $clean );

		// Check the name that is actually read, not the one that was submitted.
		if ( substr( $clean, -4 ) !== '.sql' && substr( $clean, -7 ) !== '.sql.gz' ) {
			return false;
		}

		// Resolve both ends and confirm the file really sits inside the folder,
		// so a name that climbs out with .. cannot be read.
		$backup_dir = realpath( $options['path'] );
		$file_path  = realpath( $options['path'] . '/' . $clean );

		if ( false === $backup_dir || false === $file_path ) {
			return false;
		}

		if ( strpos( $file_path, $backup_dir . DIRECTORY_SEPARATOR ) !== 0 ) {
			return false;
		}

		return is_file( $file_path ) ? $file_path : false;
	}

	/**
	 * Send a backup file to the browser as a download.
	 *
	 * Runs on init, because a file download has to answer before a single byte
	 * of an admin screen has been printed. Every request it does not recognise,
	 * and every one it refuses, is handed back for the screen to deal with.
	 *
	 * @return void
	 */
	public static function maybe_download() {
		// The Manage screen posts its bulk action in "action" at the top of the
		// table and "action2" at the bottom, exactly as core's list tables do.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only decides whether this request is ours; check_admin_referer() runs below, before anything is read.
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';

		if ( 'download' !== $action ) {
			$action = isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : '';
		}

		if ( 'download' !== $action || empty( $_POST['backups'] ) ) {
			return;
		}

		$selected = array_map( 'sanitize_file_name', (array) wp_unslash( $_POST['backups'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Downloading sends one file. A multiple selection is refused by the
		// screen rather than resolved to whichever came first.
		if ( count( $selected ) !== 1 ) {
			return;
		}

		WP_DBManager_Admin::check_capability( 'download' );

		check_admin_referer( WP_DBManager_Backups_Table::nonce_action() );

		// A name that does not resolve to a file inside the backup folder is not
		// a download, and this is not the place that can say so: init runs before
		// any screen has been chosen, so there is nowhere to print to. Returning
		// leaves the request to finish as the ordinary Manage screen submit it
		// already is, and that screen raises "Invalid Database Backup File" for
		// exactly this case. Exiting here instead - which is what this did until
		// 4.0.0 - answered a refused download with a 200 and an empty body, so a
		// name the plugin was right to refuse looked like a broken site.
		if ( ! self::send( reset( $selected ) ) ) {
			return;
		}

		exit;
	}

	/**
	 * Stream one backup file to the browser as an attachment.
	 *
	 * The name is resolved here rather than by the caller so that no later
	 * caller can hand this method a path nothing has checked. A dump holds the
	 * users table and the name arrives as a checkbox value, which makes it
	 * whatever the request says it is.
	 *
	 * It is also the half of maybe_download() a test can reach: that method ends
	 * the request, and a test cannot follow it there.
	 *
	 * @param string $filename Submitted backup file name.
	 * @return bool Whether a file was sent.
	 */
	public static function send( $filename ) {
		$file_path = self::resolve( sanitize_file_name( $filename ) );

		if ( false === $file_path ) {
			return false;
		}

		// Guarded the way wp-polls and wp-postratings guard setcookie(). header()
		// does nothing once output has begun except raise a warning, so this
		// changes nothing about what reaches the browser: on a real request
		// maybe_download() answers during init and nothing has printed yet, and
		// on a request where something already has, the download was going to be
		// malformed with or without the warning. What it does buy is that the
		// streaming half is reachable from a test at all -- the PHPUnit bootstrap
		// has written to stdout long before any test runs, so an unguarded
		// header() is a warning, and the shared config makes a warning fatal.
		if ( ! headers_sent() ) {
			header( 'Pragma: public' );
			header( 'Expires: 0' );
			header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
			header( 'Content-Type: application/octet-stream' );
			header( 'Content-Disposition: attachment; filename=' . basename( $file_path ) . ';' );
			header( 'Content-Transfer-Encoding: binary' );
			header( 'Content-Length: ' . filesize( $file_path ) );
		}

		// readfile() streams; every alternative buffers. WP_Filesystem's
		// get_contents() and file_get_contents() both pull the whole dump
		// into memory first, and a database backup is routinely larger than
		// the PHP memory limit -- which turns a working download into a
		// fatal. The file has already been resolved to inside the backup
		// folder by resolve() above.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- See above: the sniff's alternatives cannot stream, and this response is a multi-gigabyte file.
		readfile( $file_path );

		return true;
	}
}
