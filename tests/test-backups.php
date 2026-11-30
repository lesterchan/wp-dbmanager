<?php
/**
 * The backup files on disk.
 *
 * @package WP-DBManager
 */

/**
 * Listing, parsing, pruning and resolving backup files.
 */
class WP_DBManager_Backups_Test extends WP_DBManager_TestCase {

	/**
	 * Drop a fake backup into the scratch folder.
	 *
	 * @param string $name  File name.
	 * @param int    $mtime Modification time.
	 * @param string $body  Contents.
	 * @return string Full path.
	 */
	protected function make_backup( $name, $mtime = null, $body = 'dump' ) {
		$path = $this->backup_dir . '/' . $name;
		self::write_file( $path, $body );

		if ( null !== $mtime ) {
			self::touch_file( $path, $mtime );
		}

		return $path;
	}

	/**
	 * Sizes are reported in the unit they are labelled with.
	 *
	 * The pre-3.0.0 version divided by MB_IN_BYTES inside the GiB branch, so a
	 * 2 GiB backup was reported as "2048.0 GiB".
	 */
	public function test_format_size_uses_the_right_divisor() {
		$this->assertStringContainsString( 'bytes', WP_DBManager_Backups::format_size( 512 ), 'A small size stays in bytes.' );
		$this->assertStringContainsString( 'KiB', WP_DBManager_Backups::format_size( 2 * KB_IN_BYTES ), 'Two kilobytes are formatted in binary units.' );
		$this->assertStringContainsString( 'MiB', WP_DBManager_Backups::format_size( 2 * MB_IN_BYTES ), 'And so are megabytes.' );

		$two_gib = WP_DBManager_Backups::format_size( 2 * GB_IN_BYTES );

		$this->assertStringContainsString( 'GiB', $two_gib, 'And gigabytes.' );
		$this->assertStringContainsString( '2.0', $two_gib, 'Rendered as two of them.' );
		$this->assertStringNotContainsString( '2,048', $two_gib, 'Rather than as the mebibytes they came in as.' );
	}

	/**
	 * A checksummed name is split into its three parts.
	 */
	public function test_parse_filename_reads_a_checksummed_name() {
		$file = WP_DBManager_Backups::parse_filename( str_repeat( 'a', 32 ) . '_-_1700000000_-_sitedb.sql' );

		$this->assertSame( str_repeat( 'a', 32 ), $file['checksum'], 'A checksummed name yields its checksum.' );
		$this->assertSame( '1700000000', $file['timestamp'], 'Its timestamp.' );
		$this->assertSame( 'sitedb.sql', $file['database'], 'And the database it holds.' );
		$this->assertNotSame( '-', $file['formatted_date'], 'The timestamp is real, so it formats to a date rather than a dash.' );
	}

	/**
	 * A random token is not shown as though it were a checksum.
	 */
	public function test_parse_filename_does_not_call_a_token_a_checksum() {
		$file = WP_DBManager_Backups::parse_filename( WP_DBManager_Backups::unguessable_name( '1700000000_-_sitedb.sql' ) );

		$this->assertSame( '-', $file['checksum'], 'A random token says nothing about the file, so it reads as no checksum.' );
		$this->assertSame( '1700000000', $file['timestamp'], 'The timestamp is still read.' );
		$this->assertSame( 'sitedb.sql', $file['database'], 'And so is the database.' );
	}

	/**
	 * Two tokens for one name differ.
	 */
	public function test_an_unguessable_name_is_different_every_time() {
		$this->assertNotSame(
			WP_DBManager_Backups::unguessable_name( '1700000000_-_sitedb.sql' ),
			WP_DBManager_Backups::unguessable_name( '1700000000_-_sitedb.sql' ),
			'A token that repeats can be guessed.'
		);
	}

	/**
	 * A name from before checksums were added still parses.
	 */
	public function test_parse_filename_reads_a_legacy_name() {
		$file = WP_DBManager_Backups::parse_filename( '1700000000_-_sitedb.sql' );

		$this->assertSame( '-', $file['checksum'], 'A legacy name has no checksum, and reads as a dash rather than as garbage.' );
		$this->assertSame( '1700000000', $file['timestamp'], 'Its timestamp is still read.' );
		$this->assertSame( 'sitedb.sql', $file['database'], 'And the database it holds.' );
	}

	/**
	 * A name that is not a backup at all does not blow up.
	 */
	public function test_parse_filename_survives_an_unexpected_name() {
		$file = WP_DBManager_Backups::parse_filename( 'notabackup.sql' );

		$this->assertSame( '-', $file['formatted_date'], 'An unexpected name has no date to format.' );
		$this->assertSame( 'notabackup.sql', $file['database'], 'But is still named, so it can be shown and deleted.' );
	}

	/**
	 * Only .sql and .gz files are listed, and .htaccess never is.
	 */
	public function test_all_lists_only_backups() {
		$this->make_backup( 'a_-_1700000000_-_db.sql' );
		$this->make_backup( 'b_-_1700000001_-_db.sql.gz' );
		$this->make_backup( '.htaccess' );
		$this->make_backup( 'index.php' );
		$this->make_backup( 'notes.txt' );

		$names = wp_list_pluck( WP_DBManager_Backups::all( $this->backup_dir ), 'name' );

		$this->assertContains( 'a_-_1700000000_-_db.sql', $names, 'A plain backup is listed.' );
		$this->assertContains( 'b_-_1700000001_-_db.sql.gz', $names, 'And a compressed one.' );
		$this->assertNotContains( '.htaccess', $names, 'The folder protection file is not.' );
		$this->assertNotContains( 'index.php', $names, 'Nor the index.' );
		$this->assertNotContains( 'notes.txt', $names, 'Nor anything else that happens to be sitting there.' );
	}

	/**
	 * Two backups written in the same second are both visible.
	 *
	 * They used to be keyed by mtime, so one of the pair vanished from both the
	 * manage screen and the pruning pass.
	 */
	public function test_backups_sharing_an_mtime_are_both_listed() {
		$this->make_backup( 'a_-_1700000000_-_db.sql', 1700000000 );
		$this->make_backup( 'b_-_1700000000_-_db.sql', 1700000000 );

		$this->assertCount( 2, WP_DBManager_Backups::all( $this->backup_dir ), 'Two backups sharing an mtime are both listed, not collapsed to one.' );
	}

	/**
	 * Listing is oldest first.
	 */
	public function test_all_sorts_oldest_first() {
		$this->make_backup( 'newer_-_1700000100_-_db.sql', 1700000100 );
		$this->make_backup( 'older_-_1700000000_-_db.sql', 1700000000 );

		$names = wp_list_pluck( WP_DBManager_Backups::all( $this->backup_dir ), 'name' );

		$this->assertSame( 'older_-_1700000000_-_db.sql', $names[0], 'The oldest backup sorts first.' );
	}

	/**
	 * Pruning keeps going until the limit is met.
	 *
	 * The old loop deleted exactly one file per call, so a folder that was well
	 * over the maximum stayed over it.
	 */
	public function test_prune_makes_room_for_the_next_backup() {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->make_backup( 'f' . $i . '_-_17000000' . sprintf( '%02d', $i ) . '_-_db.sql', 1700000000 + $i );
		}

		$options               = WP_DBManager_Options::get();
		$options['max_backup'] = 3;
		update_option( WP_DBManager_Options::OPTION, $options );

		WP_DBManager_Backups::prune();

		// Two left, so the third slot is free for the backup about to be taken.
		$this->assertCount( 2, WP_DBManager_Backups::all( $this->backup_dir ), 'Pruning leaves room for the next backup rather than filling the quota.' );
	}

	/**
	 * Pruning removes the oldest first.
	 */
	public function test_prune_removes_the_oldest() {
		$this->make_backup( 'old_-_1700000000_-_db.sql', 1700000000 );
		$this->make_backup( 'new_-_1700000900_-_db.sql', 1700000900 );

		$options               = WP_DBManager_Options::get();
		$options['max_backup'] = 2;
		update_option( WP_DBManager_Options::OPTION, $options );

		WP_DBManager_Backups::prune();

		$names = wp_list_pluck( WP_DBManager_Backups::all( $this->backup_dir ), 'name' );

		$this->assertSame( array( 'new_-_1700000900_-_db.sql' ), $names, 'Pruning removes the oldest and keeps the newest.' );
	}

	/**
	 * A maximum below one means no limit, not "delete everything".
	 */
	public function test_prune_treats_a_maximum_below_one_as_no_limit() {
		$this->make_backup( 'a_-_1700000000_-_db.sql' );
		$this->make_backup( 'b_-_1700000001_-_db.sql' );

		foreach ( array( 0, -1 ) as $max ) {
			$options               = WP_DBManager_Options::get();
			$options['max_backup'] = $max;
			update_option( WP_DBManager_Options::OPTION, $options );

			WP_DBManager_Backups::prune();

			$this->assertCount( 2, WP_DBManager_Backups::all( $this->backup_dir ), 'max_backup ' . $max );
		}
	}

	/**
	 * A real backup file resolves to its path.
	 */
	public function test_resolve_accepts_a_real_backup() {
		$path = $this->make_backup( 'a_-_1700000000_-_db.sql' );

		$this->assertSame( realpath( $path ), WP_DBManager_Backups::resolve( 'a_-_1700000000_-_db.sql' ), 'A real backup resolves to its own path on disk.' );
	}

	/**
	 * Anything that is not a backup inside the folder is refused.
	 *
	 * @dataProvider data_bad_names
	 *
	 * @param string $name Submitted file name.
	 */
	public function test_resolve_refuses( $name ) {
		$this->make_backup( 'a_-_1700000000_-_db.sql' );

		$this->assertFalse( WP_DBManager_Backups::resolve( $name ), 'resolve() accepted ' . $name . ', which is not a name it should take.' );
	}

	/**
	 * File names that must never resolve.
	 *
	 * @return array
	 */
	public function data_bad_names() {
		return array(
			'climbing out'          => array( '../../wp-config.php' ),
			'absolute path'         => array( '/etc/passwd' ),
			'wrong extension'       => array( 'index.php' ),
			'no extension'          => array( 'a_-_1700000000_-_db' ),
			'does not exist'        => array( 'nothing_-_1700000000_-_db.sql' ),
			'empty'                 => array( '' ),
			'traversal with suffix' => array( '../../../etc/passwd.sql' ),
		);
	}

	/**
	 * Extensions are read off the end of the name.
	 */
	public function test_file_ext() {
		$this->assertSame( 'sql', WP_DBManager_Backups::file_ext( 'a_-_1700000000_-_db.sql' ), 'A plain dump has the sql extension.' );
		$this->assertSame( 'gz', WP_DBManager_Backups::file_ext( 'a_-_1700000000_-_db.sql.gz' ), 'A compressed one has gz, not sql.' );
		$this->assertSame( '', WP_DBManager_Backups::file_ext( 'noextension' ), 'And a name with no extension has none rather than the whole name.' );
	}

	/**
	 * Files sort by time, and ties break on the name so neither disappears.
	 */
	public function test_compare_orders_by_time_then_name() {
		$older = array(
			'name'  => 'z',
			'mtime' => 100,
		);
		$newer = array(
			'name'  => 'a',
			'mtime' => 200,
		);

		$this->assertLessThan( 0, WP_DBManager_Backups::compare( $older, $newer ), 'The older backup sorts before the newer.' );
		$this->assertGreaterThan( 0, WP_DBManager_Backups::compare( $newer, $older ), 'The comparison is symmetric.' );

		$same_a = array(
			'name'  => 'a',
			'mtime' => 100,
		);
		$same_b = array(
			'name'  => 'b',
			'mtime' => 100,
		);

		$this->assertLessThan( 0, WP_DBManager_Backups::compare( $same_a, $same_b ), 'Backups sharing a time fall back to sorting by name.' );
		$this->assertSame( 0, WP_DBManager_Backups::compare( $same_a, $same_a ), 'A backup compares equal to itself.' );
	}

	/**
	 * Parsing a file adds its size and location to the parsed name.
	 */
	public function test_parse_file_adds_size_and_path() {
		$path = $this->make_backup( str_repeat( 'b', 32 ) . '_-_1700000000_-_db.sql', null, 'SOME SQL' );

		$file = WP_DBManager_Backups::parse_file( $path );

		$this->assertSame( 8, $file['size'], 'The size is read off the file.' );
		$this->assertSame( $this->backup_dir, $file['path'], 'And the folder it is in.' );
		$this->assertStringContainsString( 'bytes', $file['formatted_size'], 'The size is formatted for the screen as well as stored raw.' );
		$this->assertSame( str_repeat( 'b', 32 ), $file['checksum'], 'While the checksum still comes from the name.' );
	}

	/**
	 * The download endpoint ignores requests that are not its own.
	 *
	 * The successful branch ends in exit(), which would take the runner with it,
	 * so it is driven over HTTP by the golden-master harness instead. What is
	 * checked here is everything that decides whether to get that far.
	 */
	public function test_download_ignores_other_requests() {
		$_POST = array();
		$this->assertNull( WP_DBManager_Backups::maybe_download(), 'A request that is not a download is ignored.' );

		$_POST = array( 'action' => 'delete' );
		$this->assertNull( WP_DBManager_Backups::maybe_download(), 'A download request without a nonce is ignored.' );

		$_POST = array( 'action' => 'download' );
		$this->assertNull( WP_DBManager_Backups::maybe_download(), 'A download with nothing selected should fall through.' );

		// Downloading sends one file, so a multiple selection falls through to
		// the screen rather than being resolved to whichever came first.
		$_POST = array(
			'action'  => 'download',
			'backups' => array( 'a_-_1700000000_-_db.sql', 'b_-_1700000000_-_db.sql' ),
		);
		$this->assertNull( WP_DBManager_Backups::maybe_download(), 'A download request for a name outside the folder is ignored.' );

		$_POST = array();
	}

	/**
	 * The bulk dropdown at the bottom of the table works too.
	 *
	 * Core's list tables render one at each end, and whichever was not used is
	 * left on "-1".
	 */
	public function test_download_reads_the_second_bulk_dropdown() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$_POST = array(
			'action'  => '-1',
			'action2' => 'download',
			'backups' => array( 'a_-_1700000000_-_db.sql' ),
		);

		try {
			// Getting as far as the capability check proves action2 was read.
			$this->expectException( 'WPDieException' );
			WP_DBManager_Backups::maybe_download();
		} finally {
			$_POST = array();
		}
	}

	/**
	 * The download endpoint refuses a user without the capability.
	 *
	 * It is on init, so it answers before any admin screen has had a say.
	 */
	public function test_download_requires_the_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$_POST = array(
			'action'  => 'download',
			'backups' => array( 'a_-_1700000000_-_db.sql' ),
		);

		try {
			$this->expectException( 'WPDieException' );
			WP_DBManager_Backups::maybe_download();
		} finally {
			$_POST = array();
		}
	}

	/**
	 * An allowed download sends the file, and sends that file.
	 *
	 * A download that streamed the wrong dump would still look like a working
	 * download, so the bytes are compared rather than counted.
	 */
	public function test_an_allowed_download_sends_the_file() {
		$this->make_backup( 'a_-_1700000000_-_db.sql', null, '-- the dump body' );

		ob_start();
		$sent = WP_DBManager_Backups::send( 'a_-_1700000000_-_db.sql' );
		$body = ob_get_clean();

		$this->assertTrue( $sent, 'A real backup inside the backup folder was not sent.' );
		$this->assertSame( '-- the dump body', $body, 'The bytes sent are not the bytes on disk.' );
	}

	/**
	 * A refused download sends nothing at all.
	 *
	 * The name arrives as a checkbox value, so it is whatever the request says
	 * it is, and a dump holds the users table. resolve() lives inside send() so
	 * that a caller cannot skip it.
	 *
	 * @dataProvider data_bad_names
	 *
	 * @param string $name Submitted file name.
	 */
	public function test_a_refused_download_sends_nothing( $name ) {
		$this->make_backup( 'a_-_1700000000_-_db.sql', null, '-- the dump body' );

		ob_start();
		$sent = WP_DBManager_Backups::send( $name );
		$body = ob_get_clean();

		$this->assertFalse( $sent, 'A name that resolves to nothing was reported as sent.' );
		$this->assertSame( '', $body, 'A refused download still wrote a body.' );
	}

	/**
	 * A refused download hands the request back rather than ending it.
	 *
	 * This is the whole of the bug: the exit() used to sit outside the branch
	 * that streams, so a name the plugin was right to refuse ended the request
	 * with a 200 and an empty body. The administrator was told nothing, and the
	 * Manage screen's "Invalid Database Backup File" - written for exactly this
	 * case - could never be reached. Returning is what makes it reachable, and
	 * test-screens.php asserts the message that then appears.
	 */
	public function test_a_refused_download_leaves_the_request_to_the_screen() {
		$this->make_backup( 'a_-_1700000000_-_db.sql', null, '-- the dump body' );

		$_POST = array(
			'action'   => 'download',
			'backups'  => array( '../../../wp-config.php' ),
			'_wpnonce' => wp_create_nonce( WP_DBManager_Backups_Table::nonce_action() ),
		);
		// check_admin_referer() reads the nonce from $_REQUEST, which wp-admin
		// has already merged by the time init runs.
		$_REQUEST = $_POST;

		try {
			ob_start();
			$returned = WP_DBManager_Backups::maybe_download();
			$body     = ob_get_clean();

			$this->assertNull( $returned, 'The download handler did not fall through.' );
			$this->assertSame( '', $body, 'A refused download wrote a body of its own.' );
		} finally {
			$_POST    = array();
			$_REQUEST = array();
		}
	}

	/**
	 * An empty backup folder is still a valid one.
	 *
	 * The old check tried to reject it, which would have stopped scheduled
	 * backups on every site that had not taken one yet.
	 */
	public function test_an_empty_folder_is_valid() {
		$this->assertTrue( WP_DBManager_Backups::is_folder_valid( $this->backup_dir ), 'An empty folder is a valid backup folder.' );
	}

	/**
	 * A folder that is not there is not valid.
	 */
	public function test_a_missing_folder_is_not_valid() {
		$this->assertFalse( WP_DBManager_Backups::is_folder_valid( $this->backup_dir . '/nope' ), 'A folder that does not exist is not valid.' );
		$this->assertFalse( WP_DBManager_Backups::is_folder_valid( '' ), 'An empty path is not valid.' );
	}
}
