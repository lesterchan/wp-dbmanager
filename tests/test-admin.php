<?php
/**
 * The Database menu and the backup folder notice.
 *
 * @package WP-DBManager
 */

/**
 * Menu registration, asset loading and the admin notice.
 *
 * The notice is the plugin's one piece of unsolicited UI, and it reports on
 * whether a copy of the whole database is downloadable, so the conditions it
 * appears under are worth pinning down.
 */
class WP_DBManager_Admin_Test extends WP_DBManager_TestCase {

	/**
	 * Render the admin notice.
	 *
	 * @return string
	 */
	protected function notice() {
		return $this->render( array( 'WP_DBManager_Admin', 'notices' ) );
	}

	/**
	 * Every page has a slug, and none of them carries a file path.
	 *
	 * The legacy form put the plugin's directory name into every admin URL,
	 * which is why the plugin only worked when installed as "wp-dbmanager".
	 */
	public function test_pages_are_slugs_not_file_paths() {
		$pages = WP_DBManager_Admin::pages();

		$this->assertCount( 8, $pages, 'All eight screens are listed, or the loop below checks a short list.' );

		foreach ( $pages as $key => $slug ) {
			$this->assertStringNotContainsString( '.php', $slug, $key );
			$this->assertStringNotContainsString( '/', $slug, $key );
			$this->assertStringStartsWith( 'wp-dbmanager', $slug, $key );
		}

		$this->assertSame( count( $pages ), count( array_unique( $pages ) ), 'Two pages share a slug.' );
	}

	/**
	 * A page URL points at admin.php with the right slug.
	 */
	public function test_page_url_builds_an_admin_url() {
		$url = WP_DBManager_Admin::page_url( 'backup' );

		$this->assertStringContainsString( 'admin.php', $url, 'A page URL is an admin URL.' );
		$this->assertStringContainsString( 'page=wp-dbmanager-backup', $url, 'Carrying the slug of the screen asked for.' );
	}

	/**
	 * Extra query arguments survive.
	 */
	public function test_page_url_carries_extra_arguments() {
		$this->assertStringContainsString( 'try_fix=1', WP_DBManager_Admin::page_url( 'backup', array( 'try_fix' => 1 ) ), 'Extra arguments are appended to the page URL.' );
	}

	/**
	 * An unknown key falls back to the top level page rather than a broken URL.
	 */
	public function test_page_url_falls_back_for_an_unknown_key() {
		$this->assertStringContainsString( 'page=wp-dbmanager', WP_DBManager_Admin::page_url( 'no-such-page' ), 'An unknown key falls back to the top level screen rather than a broken URL.' );
	}

	/**
	 * The menu registers the top level page and all seven sub pages.
	 */
	public function test_menu_registers_every_screen() {
		global $submenu, $menu;

		$menu    = array();
		$submenu = array();

		wp_set_current_user( $this->create_admin() );
		WP_DBManager_Admin::add_page();

		$pages = WP_DBManager_Admin::pages();

		$this->assertArrayHasKey( $pages['manager'], $submenu, 'The manager screen is registered in the submenu.' );

		$registered = wp_list_pluck( $submenu[ $pages['manager'] ], 2 );

		foreach ( $pages as $key => $slug ) {
			$this->assertContains( $slug, $registered, $key . ' is not in the menu.' );
		}
	}

	/**
	 * Every menu entry demands the same capability.
	 */
	public function test_every_screen_requires_install_plugins() {
		global $submenu, $menu;

		$menu    = array();
		$submenu = array();

		WP_DBManager_Admin::add_page();

		foreach ( $submenu[ WP_DBManager_Admin::pages()['manager'] ] as $entry ) {
			$this->assertSame( 'install_plugins', $entry[1], 'Every screen requires install_plugins, not a weaker capability.' );
		}
	}

	/**
	 * The capability is install_plugins and reaches every check through one filter.
	 *
	 * Section 2.7 keeps this plugin's custom capability rather than downgrading it
	 * to manage_options: these screens restore, empty and drop tables.
	 */
	public function test_the_capability_is_filterable_and_defaults_to_install_plugins() {
		$this->assertSame( 'install_plugins', WP_DBManager_Admin::CAPABILITY, 'The default capability is install_plugins.' );
		$this->assertSame( 'install_plugins', WP_DBManager_Admin::capability( 'manage' ), 'And that is what the manage screen asks for.' );

		$seen = array();

		add_filter(
			'wp_dbmanager_capability',
			function ( $capability, $context ) use ( &$seen ) {
				$seen[] = $context;

				return 'manage_options';
			},
			10,
			2
		);

		$this->assertSame( 'manage_options', WP_DBManager_Admin::capability( 'download' ), 'A filter can replace the capability for one screen.' );
		$this->assertSame( array( 'download' ), $seen, 'The filter is handed the context it is gating.' );
	}

	/**
	 * DISALLOW_FILE_MODS denies install_plugins to everyone, which hid the whole menu.
	 */
	public function test_the_screens_stay_reachable_when_file_mods_are_disallowed() {
		add_filter( 'file_mod_allowed', '__return_false' );

		$this->assertFalse( current_user_can( 'install_plugins' ), 'Core really does withhold install_plugins, or the rest proves nothing.' );
		$this->assertTrue( WP_DBManager_Admin::current_user_can( 'manager' ), 'The user who runs the site can still reach the screens.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( WP_DBManager_Admin::current_user_can( 'manager' ), 'An editor still cannot.' );
	}

	/**
	 * The menu itself asks the filter rather than the constant.
	 */
	public function test_the_menu_honours_the_capability_filter() {
		global $submenu, $menu;

		$menu    = array();
		$submenu = array();

		add_filter(
			'wp_dbmanager_capability',
			static function () {
				return 'edit_posts';
			}
		);

		WP_DBManager_Admin::add_page();

		foreach ( $submenu[ WP_DBManager_Admin::pages()['manager'] ] as $entry ) {
			$this->assertSame( 'edit_posts', $entry[1], 'The capability filter is honoured by the menu registration.' );
		}
	}

	/**
	 * The script loads on the plugin's screens and nowhere else.
	 */
	public function test_the_script_loads_only_on_our_screens() {
		wp_dequeue_script( 'wp-dbmanager' );
		WP_DBManager_Admin::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'wp-dbmanager', 'enqueued' ), 'The script loaded on the dashboard.' );

		WP_DBManager_Admin::enqueue( 'database_page_wp-dbmanager-manage' );
		$this->assertTrue( wp_script_is( 'wp-dbmanager', 'enqueued' ), 'The script is enqueued on this plugin screen.' );
	}

	/**
	 * The detected paths are localised only for the screen that uses them.
	 *
	 * Detection shells out to `which`, so it must not run on the other seven.
	 */
	public function test_the_detected_paths_are_localised_only_on_the_options_screen() {
		wp_dequeue_script( 'wp-dbmanager' );
		wp_deregister_script( 'wp-dbmanager' );
		WP_DBManager_Admin::enqueue( 'database_page_wp-dbmanager-repair' );
		$this->assertEmpty( wp_scripts()->get_data( 'wp-dbmanager', 'data' ), 'The detected paths are localised on the options screen only.' );

		wp_dequeue_script( 'wp-dbmanager' );
		wp_deregister_script( 'wp-dbmanager' );
		WP_DBManager_Admin::enqueue( 'database_page_wp-dbmanager-options' );
		$this->assertStringContainsString( 'wpDBManagerL10n', (string) wp_scripts()->get_data( 'wp-dbmanager', 'data' ), 'The detected paths are localised on the options screen, under the name the script reads.' );
	}

	/**
	 * Messages are escaped at the point of output.
	 */
	public function test_messages_are_escaped() {
		$html = $this->render(
			function () {
				WP_DBManager_Admin::render_messages(
					array(
						array(
							'type' => 'error',
							'text' => '<script>alert(1)</script>',
						),
					)
				);
			}
		);

		$this->assertStringNotContainsString( '<script>', $html, 'A message cannot carry markup onto the screen.' );
		$this->assertStringContainsString( '&lt;script&gt;', $html, 'It is escaped and shown as text instead.' );
	}

	/**
	 * Each message type gets its core notice class, and an unknown one is not fatal.
	 */
	public function test_message_types_map_onto_core_notice_classes() {
		$html = $this->render(
			function () {
				WP_DBManager_Admin::render_messages(
					array(
						array(
							'type' => 'success',
							'text' => 'good',
						),
						array(
							'type' => 'info',
							'text' => 'note',
						),
						array(
							'type' => 'error',
							'text' => 'bad',
						),
						array(
							'type' => 'nonsense',
							'text' => 'odd',
						),
					)
				);
			}
		);

		$this->assertStringContainsString( 'notice notice-success inline', $html, 'A success message uses the core success notice.' );
		$this->assertStringContainsString( 'notice notice-info inline', $html, 'An info message the info notice.' );
		$this->assertStringContainsString( 'notice notice-error inline', $html, 'And an error message the error notice.' );

		// The unknown type falls back to error rather than emitting notice-nonsense.
		$this->assertStringNotContainsString( 'notice-nonsense', $html, 'An unknown type does not invent a class of its own.' );
		$this->assertSame( 2, substr_count( $html, 'notice notice-error inline' ), 'It renders as an error, so both error messages are accounted for.' );

		// Section 4.4: core classes only, and no inline styling anywhere.
		$this->assertStringNotContainsString( 'style=', $html, 'None of them carry inline styles.' );
		$this->assertScreenIsClean( $html );
	}

	/**
	 * A type nobody defined still renders, as an error.
	 */
	public function test_an_unknown_status_type_renders_as_an_error() {
		$html = $this->render(
			function () {
				WP_DBManager_Admin::render_status( 'catastrophe', 'something happened' );
			}
		);

		$this->assertStringContainsString( 'notice notice-error inline', $html, 'An unknown status type renders as an error.' );
		$this->assertStringContainsString( 'something happened', $html, 'And still says what happened.' );
	}

	/**
	 * The status text is escaped at the point of output.
	 */
	public function test_status_text_is_escaped() {
		$html = $this->render(
			function () {
				WP_DBManager_Admin::render_status( 'success', '<script>alert(1)</script>' );
			}
		);

		$this->assertStringNotContainsString( '<script>', $html, 'Status text cannot carry markup onto the screen.' );
		$this->assertStringContainsString( '&lt;script&gt;', $html, 'It is escaped and shown as text instead.' );
	}

	/**
	 * The sorting arguments both list tables share come back sanitized.
	 */
	public function test_sort_arg_reads_the_query_string_and_falls_back() {
		$_GET = array();
		$this->assertSame( 'date', WP_DBManager_Admin::sort_arg( 'orderby', 'date' ), 'With nothing in the query string the fallback column is used.' );
		$this->assertSame( 'asc', WP_DBManager_Admin::sort_arg( 'order', 'asc' ), 'And the fallback direction.' );

		$_GET = array(
			'orderby' => 'size',
			'order'   => 'DESC',
		);

		$this->assertSame( 'size', WP_DBManager_Admin::sort_arg( 'orderby', 'date' ), 'A column in the query string wins over the fallback.' );
		// sanitize_key() lowercases, which is what lets the callers compare
		// against 'desc' without lowercasing again.
		$this->assertSame( 'desc', WP_DBManager_Admin::sort_arg( 'order', 'asc' ), 'And so does a direction.' );

		// An empty argument is not a column name; the fallback stands.
		$_GET = array( 'orderby' => '' );
		$this->assertSame( 'date', WP_DBManager_Admin::sort_arg( 'orderby', 'date' ), 'A value off the allow list falls back rather than reaching the query.' );

		$_GET = array();
	}

	/**
	 * Nothing is rendered when there is nothing to say.
	 */
	public function test_no_messages_renders_nothing() {
		$this->assertSame(
			'',
			$this->render(
				function () {
					WP_DBManager_Admin::render_messages( array() );
				}
			),
			'With no messages there is nothing to render, not an empty notice.'
		);
	}

	/**
	 * A healthy folder produces no notice at all.
	 */
	public function test_a_healthy_folder_is_quiet() {
		self::write_file( $this->backup_dir . '/index.php', '<?php // Silence is golden.' );
		set_transient( WP_DBManager_Folder::TRANSIENT, 'protected', HOUR_IN_SECONDS );

		$this->assertSame( '', $this->notice(), 'A folder that is already protected raises no notice.' );
	}

	/**
	 * A missing index.php is reported.
	 */
	public function test_a_missing_index_is_reported() {
		set_transient( WP_DBManager_Folder::TRANSIENT, 'protected', HOUR_IN_SECONDS );

		$html = $this->notice();

		$this->assertStringContainsString( 'index.php', $html, 'A missing index file is named in the notice.' );
		$this->assertScreenIsClean( $html );
	}

	/**
	 * A reachable folder is reported in the strongest terms available.
	 */
	public function test_a_public_folder_is_reported() {
		self::write_file( $this->backup_dir . '/index.php', '<?php // Silence is golden.' );
		set_transient( WP_DBManager_Folder::TRANSIENT, 'public', HOUR_IN_SECONDS );

		$html = $this->notice();

		$this->assertStringContainsString( 'visible to the public', $html, 'A public folder is reported.' );
		$this->assertStringContainsString( 'download your entire database', $html, 'In terms of what it would cost, not of what is missing.' );
	}

	/**
	 * The notice can be turned off.
	 */
	public function test_the_notice_can_be_hidden() {
		set_transient( WP_DBManager_Folder::TRANSIENT, 'public', HOUR_IN_SECONDS );

		$options                       = WP_DBManager_Options::get();
		$options['hide_admin_notices'] = 1;
		update_option( WP_DBManager_Options::OPTION, $options );

		$this->assertSame( '', $this->notice(), 'Once hidden, the notice stays hidden.' );
	}

	/**
	 * Users who cannot act on the notice do not see it.
	 *
	 * It names the backup folder and links to a screen they cannot reach.
	 */
	public function test_the_notice_is_hidden_from_users_who_cannot_act() {
		set_transient( WP_DBManager_Folder::TRANSIENT, 'public', HOUR_IN_SECONDS );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->notice(), 'A user who cannot fix it is not shown it.' );
	}

	/**
	 * The fix link is nonced and points at the backup screen.
	 */
	public function test_the_fix_link_is_nonced() {
		set_transient( WP_DBManager_Folder::TRANSIENT, 'public', HOUR_IN_SECONDS );

		$html = $this->notice();

		$this->assertStringContainsString( 'try_fix=1', $html, 'The fix link asks for the fix.' );
		$this->assertStringContainsString( '_wpnonce=', $html, 'And carries a nonce, so it cannot be triggered from elsewhere.' );
		$this->assertStringContainsString( 'page=wp-dbmanager-backup', $html, 'Pointing at the screen that performs it.' );
	}

	/**
	 * The notice never makes an HTTP request of its own.
	 *
	 * It reads the cached verdict only: an unrelated admin page must not wait on
	 * two round trips to the site.
	 */
	public function test_the_notice_does_not_probe() {
		WP_DBManager_Folder::flush();

		$requests = 0;

		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new WP_Error( 'no-http-in-tests' );
			}
		);

		$this->notice();

		$this->assertSame( 0, $requests, 'The notice reaches its conclusion without making an HTTP request.' );
	}

	/**
	 * A user with the capability passes the guard.
	 */
	public function test_check_capability_allows_an_administrator() {
		WP_DBManager_Admin::check_capability();

		$this->assertTrue( current_user_can( 'install_plugins' ), 'The fixture user really is an administrator, or the allow below proves nothing.' );
	}

	/**
	 * A user without it is stopped.
	 */
	public function test_check_capability_stops_everyone_else() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->expectException( 'WPDieException' );

		WP_DBManager_Admin::check_capability();
	}
}
