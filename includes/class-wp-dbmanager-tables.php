<?php
/**
 * Operations against the site's tables.
 *
 * @package WP-DBManager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Optimize, repair, empty, drop, and the raw query console.
 *
 * Table names cannot be bound as query parameters, so every one of them is
 * checked against SHOW TABLES before it is allowed anywhere near a statement.
 * That check lives here, once, rather than being repeated - slightly
 * differently each time - on four separate admin screens.
 *
 * @since 3.0.0
 */
class WP_DBManager_Tables {

	/**
	 * Statements the query console will run.
	 */
	const ALLOWED_STATEMENTS = 'insert|update|replace|delete|create|alter';

	/**
	 * Statements the query console refuses.
	 */
	const REJECTED_STATEMENTS = 'select|drop|show|grant';

	/**
	 * Every table in the database.
	 *
	 * @return array
	 */
	public static function all() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This plugin's whole subject is the database's own tables, for which WordPress has no API. Caching the table list would make a table created a moment ago invisible to the screen that exists to act on it.
		return $wpdb->get_col( 'SHOW TABLES' );
	}

	/**
	 * Status rows for every table.
	 *
	 * @return array
	 */
	public static function status() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above. The row counts and overhead are the numbers the Optimize screen is for, so a cached copy would be advice about a database as it used to be.
		return $wpdb->get_results( 'SHOW TABLE STATUS' );
	}

	/**
	 * The MySQL server version.
	 *
	 * @return string
	 */
	public static function version() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The server version, which no WordPress API exposes and which cannot go stale within a request.
		return $wpdb->get_var( 'SELECT VERSION() AS version' );
	}

	/**
	 * Keep only the submitted names that are real tables.
	 *
	 * The names arrive as request *keys*, which is the awkward part: they cannot
	 * be sanitized into safety, they can only be matched against the real list.
	 *
	 * @param array  $submitted Submitted table name => value pairs.
	 * @param string $wanted    Only keep entries whose value is this.
	 * @return array Table names that exist.
	 */
	public static function filter( $submitted, $wanted ) {
		if ( ! is_array( $submitted ) || empty( $submitted ) ) {
			return array();
		}

		$valid    = self::all();
		$selected = array();

		foreach ( $submitted as $name => $value ) {
			if ( $wanted === $value && in_array( $name, $valid, true ) ) {
				$selected[] = $name;
			}
		}

		return $selected;
	}

	/**
	 * Run OPTIMIZE TABLE against a validated list.
	 *
	 * @param array $tables Table names, already filtered.
	 * @return bool
	 */
	public static function optimize( array $tables ) {
		global $wpdb;

		if ( empty( $tables ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- OPTIMIZE TABLE takes identifiers, and $wpdb->prepare() has no placeholder for an identifier. Every name has already been matched against SHOW TABLES by filter(), which is the only check that means anything here, and there is nothing about running OPTIMIZE to cache.
		return (bool) $wpdb->query( 'OPTIMIZE TABLE `' . implode( '`, `', $tables ) . '`' );
	}

	/**
	 * Run REPAIR TABLE against a validated list.
	 *
	 * @param array $tables Table names, already filtered.
	 * @return bool
	 */
	public static function repair( array $tables ) {
		global $wpdb;

		if ( empty( $tables ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- As optimize(): an identifier list that prepare() cannot bind, already filtered against SHOW TABLES.
		return (bool) $wpdb->query( 'REPAIR TABLE `' . implode( '`, `', $tables ) . '`' );
	}

	/**
	 * Empty a single table.
	 *
	 * @param string $table Table name, already validated.
	 * @return bool
	 */
	public static function truncate( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One identifier, which prepare() cannot bind, and which the caller has already matched against SHOW TABLES.
		return (bool) $wpdb->query( "TRUNCATE `$table`" );
	}

	/**
	 * Drop a validated list of tables.
	 *
	 * @param array $tables Table names, already filtered.
	 * @return bool
	 */
	public static function drop( array $tables ) {
		global $wpdb;

		if ( empty( $tables ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Dropping tables is a schema change on purpose: it is what the Empty/Drop screen is for. The names are identifiers prepare() cannot bind and have already been filtered against SHOW TABLES.
		return (bool) $wpdb->query( 'DROP TABLE `' . implode( '`, `', $tables ) . '`' );
	}

	/**
	 * Split a submitted console blob into statements, each ending at a semicolon.
	 *
	 * Splitting on new lines ran the first line of a multi-line DELETE without
	 * its WHERE. Semicolons inside quotes, backticks and comments do not end a
	 * statement, and comments are dropped so what is checked is what is sent.
	 *
	 * @param string $blob Raw textarea contents.
	 * @return array<int, string>
	 */
	public static function split_queries( $blob ) {
		$queries = array();
		$current = '';
		$quote   = '';
		$length  = strlen( $blob );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $blob[ $i ];
			$next = $i + 1 < $length ? $blob[ $i + 1 ] : '';

			if ( '' !== $quote ) {
				$current .= $char;

				if ( '\\' === $char && '`' !== $quote && '' !== $next ) {
					$current .= $next;
					++$i;
				} elseif ( $char === $quote ) {
					$quote = '';
				}
				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote    = $char;
				$current .= $char;
				continue;
			}

			// MySQL only reads "--" as a comment when whitespace follows it.
			if ( '#' === $char || ( '-' === $char && '-' === $next && ( $i + 2 >= $length || ctype_space( $blob[ $i + 2 ] ) ) ) ) {
				$end      = strpos( $blob, "\n", $i );
				$i        = false === $end ? $length : $end - 1;
				$current .= ' ';
				continue;
			}

			if ( '/' === $char && '*' === $next ) {
				$end      = strpos( $blob, '*/', $i + 2 );
				$i        = false === $end ? $length : $end + 1;
				$current .= ' ';
				continue;
			}

			if ( ';' === $char ) {
				$queries[] = $current;
				$current   = '';
				continue;
			}

			$current .= $char;
		}

		$queries[] = $current;

		return array_values( array_filter( array_map( 'trim', $queries ), static fn( $query ) => '' !== $query ) );
	}

	/**
	 * Run one console statement.
	 *
	 * @param string $query Statement to consider.
	 * @return string One of rejected, failed, ok, or ignored when it is neither
	 *                allowed nor explicitly refused.
	 */
	public static function run_query( $query ) {
		global $wpdb;

		// LOAD_FILE reads any file the database user can reach, which turns the
		// console into an arbitrary file read.
		if ( preg_match( '/LOAD_FILE/i', $query ) ) {
			return 'rejected';
		}

		if ( preg_match( '/^\s*(' . self::REJECTED_STATEMENTS . ') /i', $query ) ) {
			return 'rejected';
		}

		if ( preg_match( '/^\s*(' . self::ALLOWED_STATEMENTS . ') /i', $query ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- This is the Run SQL Query console. The statement is the site owner's own, typed behind the install_plugins capability and a nonce; preparing it would defeat the feature outright. The statement type is checked against the allow list above, and LOAD_FILE is refused.
			return $wpdb->query( $query ) ? 'ok' : 'failed';
		}

		return 'ignored';
	}
}
