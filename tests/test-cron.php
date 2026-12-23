<?php
/**
 * The three scheduled jobs.
 *
 * @package WP-DBManager
 */

/**
 * Scheduling used to happen inside the settings form's POST handler, so a
 * change made any other way left the events pointing at the old interval.
 * It hangs off the option now, which is what most of this file checks.
 */
class WP_DBManager_Cron_Test extends WP_DBManager_TestCase {

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		WP_DBManager_Cron::init();
	}

	/**
	 * Write settings the way anything other than the form would.
	 *
	 * @param array $changes Settings to change.
	 * @return void
	 */
	protected function save( array $changes ) {
		update_option( WP_DBManager_Options::OPTION, array_merge( WP_DBManager_Options::get(), $changes ) );
	}

	/**
	 * Each schedule is the count multiplied by the period.
	 */
	public function test_schedules_are_the_configured_intervals() {
		$this->save(
			array(
				'backup'          => 2,
				'backup_period'   => 86400,
				'optimize'        => 5,
				'optimize_period' => 3600,
				'repair'          => 4,
				'repair_period'   => 604800,
			)
		);

		$schedules = WP_DBManager_Cron::schedules( array() );

		$this->assertSame( 2 * 86400, $schedules['wp_dbmanager_backup']['interval'], 'The backup schedule is the configured interval.' );
		$this->assertSame( 5 * 3600, $schedules['wp_dbmanager_optimize']['interval'], 'And the optimize schedule.' );
		$this->assertSame( 4 * 604800, $schedules['wp_dbmanager_repair']['interval'], 'And the repair schedule.' );
	}

	/**
	 * A disabled job still gets a registered schedule.
	 *
	 * WordPress warns about an event attached to an interval it does not know,
	 * so the plugin registers an effectively-never one rather than nothing.
	 */
	public function test_a_disabled_job_still_has_a_schedule() {
		$this->save( array( 'backup_period' => 0 ) );

		$schedules = WP_DBManager_Cron::schedules( array() );

		$this->assertArrayHasKey( 'wp_dbmanager_backup', $schedules, 'A disabled job still declares its schedule, so re-enabling it needs no new interval.' );
		$this->assertSame( YEAR_IN_SECONDS, $schedules['wp_dbmanager_backup']['interval'], 'A disabled job still has a schedule, pushed a year out rather than removed.' );
	}

	/**
	 * Existing schedules from other plugins are left alone.
	 */
	public function test_schedules_preserves_what_it_was_given() {
		$schedules = WP_DBManager_Cron::schedules( array( 'someone_else' => array( 'interval' => 60 ) ) );

		$this->assertArrayHasKey( 'someone_else', $schedules, 'Another plugin schedule passed in survives.' );
	}

	/**
	 * Saving settings schedules the enabled jobs.
	 */
	public function test_saving_schedules_the_enabled_jobs() {
		$this->save(
			array(
				'backup_period'   => 86400,
				'optimize_period' => 3600,
				'repair_period'   => 604800,
			)
		);

		$this->assertNotFalse( wp_next_scheduled( 'wp_dbmanager_cron_backup' ), 'Saving schedules the backup job.' );
		$this->assertNotFalse( wp_next_scheduled( 'wp_dbmanager_cron_optimize' ), 'Saving schedules the optimize job.' );
		$this->assertNotFalse( wp_next_scheduled( 'wp_dbmanager_cron_repair' ), 'Saving schedules the repair job.' );
	}

	/**
	 * Disabling a job unschedules it.
	 */
	public function test_disabling_a_job_unschedules_it() {
		$this->save( array( 'backup_period' => 86400 ) );
		$this->assertNotFalse( wp_next_scheduled( 'wp_dbmanager_cron_backup' ), 'The job is scheduled to begin with, or the unschedule below proves nothing.' );

		$this->save( array( 'backup_period' => 0 ) );
		$this->assertFalse( wp_next_scheduled( 'wp_dbmanager_cron_backup' ), 'Disabling the job unschedules it.' );
	}

	/**
	 * A programmatic write reschedules just as a form submission does.
	 *
	 * This is the whole reason the rescheduling moved onto the option: before
	 * 3.0.0 a WP-CLI change to the interval left the event on the old one.
	 */
	public function test_a_programmatic_write_reschedules() {
		$this->save( array( 'optimize_period' => 3600 ) );
		$first = wp_next_scheduled( 'wp_dbmanager_cron_optimize' );

		$this->assertNotFalse( $first, 'The job was scheduled to begin with, or the reschedule below proves nothing.' );

		$this->save( array( 'optimize_period' => 0 ) );

		$this->assertFalse( wp_next_scheduled( 'wp_dbmanager_cron_optimize' ), 'A programmatic write unschedules the job it disabled.' );
	}

	/**
	 * A change to anything but a job's own schedule leaves its next run alone.
	 */
	public function test_an_unrelated_change_preserves_the_next_runs() {
		$this->save(
			array(
				'max_backup'      => 10,
				'backup_period'   => DAY_IN_SECONDS,
				'optimize_period' => DAY_IN_SECONDS,
				'repair_period'   => DAY_IN_SECONDS,
			)
		);

		$next = time() + 10 * HOUR_IN_SECONDS;

		foreach ( WP_DBManager_Cron::jobs() as $job => $hook ) {
			wp_clear_scheduled_hook( $hook );
			wp_schedule_event( $next, 'wp_dbmanager_' . $job, $hook );
		}

		$this->save( array( 'max_backup' => 20 ) );

		foreach ( WP_DBManager_Cron::jobs() as $job => $hook ) {
			$this->assertSame( $next, wp_next_scheduled( $hook ), "Changing the retention does not move the next $job." );
		}

		$this->save( array( 'backup_period' => HOUR_IN_SECONDS ) );

		$this->assertSame( HOUR_IN_SECONDS, wp_get_scheduled_event( 'wp_dbmanager_cron_backup' )->interval, 'A job whose own interval changed is rescheduled onto it.' );
		$this->assertSame( $next, wp_next_scheduled( 'wp_dbmanager_cron_optimize' ), 'Changing the backup interval does not move the next optimize.' );
		$this->assertSame( $next, wp_next_scheduled( 'wp_dbmanager_cron_repair' ), 'Nor the next repair.' );
	}

	/**
	 * Rescheduling does not stack duplicate events.
	 */
	public function test_rescheduling_does_not_duplicate_events() {
		$this->save( array( 'backup_period' => 86400 ) );
		$this->save( array( 'backup_period' => 3600 ) );
		$this->save( array( 'backup_period' => 86400 ) );

		$crons = _get_cron_array();
		$count = 0;

		foreach ( $crons as $events ) {
			if ( isset( $events['wp_dbmanager_cron_backup'] ) ) {
				$count += count( $events['wp_dbmanager_cron_backup'] );
			}
		}

		$this->assertSame( 1, $count, 'Rescheduling leaves one event, not two.' );
	}

	/**
	 * Clearing removes every event the plugin owns.
	 */
	public function test_clear_removes_every_event() {
		$this->save(
			array(
				'backup_period'   => 86400,
				'optimize_period' => 3600,
				'repair_period'   => 604800,
			)
		);

		WP_DBManager_Cron::clear();

		foreach ( WP_DBManager_Cron::jobs() as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), $hook );
		}
	}

	/**
	 * The pre-4.0.0 events are cleared and rebuilt under the prefixed hooks.
	 *
	 * An event cannot be renamed in place, so a site upgrading from 3.0.0 would
	 * otherwise be left with three orphans firing hooks nothing listens to and
	 * no scheduled backups at all.
	 */
	public function test_migrating_moves_the_events_onto_the_prefixed_hooks() {
		$this->save( array( 'backup_period' => 86400 ) );

		WP_DBManager_Cron::clear();
		wp_schedule_event( time(), 'hourly', 'dbmanager_cron_backup' );

		WP_DBManager_Cron::migrate();

		$this->assertFalse( wp_next_scheduled( 'dbmanager_cron_backup' ), 'The unprefixed event must be cleared.' );
		$this->assertNotFalse( wp_next_scheduled( 'wp_dbmanager_cron_backup' ), 'The prefixed event must take its place.' );
	}

	/**
	 * Migrating twice does not stack a second event.
	 */
	public function test_migrating_twice_leaves_one_event() {
		$this->save( array( 'backup_period' => 86400 ) );

		WP_DBManager_Cron::migrate();
		WP_DBManager_Cron::migrate();

		$crons = _get_cron_array();
		$count = 0;

		foreach ( $crons as $events ) {
			if ( isset( $events['wp_dbmanager_cron_backup'] ) ) {
				$count += count( $events['wp_dbmanager_cron_backup'] );
			}
		}

		$this->assertSame( 1, $count, 'Migrating twice leaves one event, not two.' );
	}

	/**
	 * A disabled backup job does nothing when it fires.
	 */
	public function test_a_disabled_backup_job_takes_no_backup() {
		$this->save( array( 'backup_period' => 0 ) );

		WP_DBManager_Cron::backup();

		$this->assertSame( array(), WP_DBManager_Backups::all( $this->backup_dir ), 'A disabled backup job takes no backup.' );
	}

	/**
	 * A backup job with nowhere to write does not try.
	 */
	public function test_a_backup_job_without_a_folder_does_nothing() {
		$this->save(
			array(
				'backup_period' => 86400,
				'path'          => '/no/such/place',
			)
		);

		WP_DBManager_Cron::backup();

		$this->assertSame( array(), WP_DBManager_Backups::all( $this->backup_dir ), 'A backup job with no folder to write to does nothing.' );
	}

	/**
	 * The scheduled backup writes a real dump.
	 *
	 * @group requires-mysqldump
	 */
	public function test_the_scheduled_backup_writes_a_dump() {
		if ( ! is_executable( $this->mysqldump_path() ) ) {
			$this->markTestSkipped( 'mysqldump is not available in this environment.' );
		}

		$this->save( array( 'backup_period' => 86400 ) );

		WP_DBManager_Cron::backup();

		$this->assertCount( 1, WP_DBManager_Backups::all( $this->backup_dir ), 'The scheduled backup wrote a dump.' );
	}

	/**
	 * A disabled optimize job leaves the tables alone.
	 */
	public function test_a_disabled_optimize_job_does_nothing() {
		$this->save( array( 'optimize_period' => 0 ) );

		$ran = 0;
		add_filter(
			'query',
			function ( $query ) use ( &$ran ) {
				if ( 0 === stripos( $query, 'OPTIMIZE TABLE' ) ) {
					++$ran;
				}
				return $query;
			}
		);

		WP_DBManager_Cron::optimize();

		$this->assertSame( 0, $ran, 'A disabled optimize job runs no query.' );
	}

	/**
	 * An enabled optimize job runs against every table.
	 */
	public function test_an_enabled_optimize_job_runs() {
		$this->save( array( 'optimize_period' => 3600 ) );

		$seen = '';
		add_filter(
			'query',
			function ( $query ) use ( &$seen ) {
				if ( 0 === stripos( $query, 'OPTIMIZE TABLE' ) ) {
					$seen = $query;
				}
				return $query;
			}
		);

		WP_DBManager_Cron::optimize();

		$this->assertStringContainsString( 'OPTIMIZE TABLE', $seen, 'An enabled one optimizes.' );
		$this->assertStringContainsString( $GLOBALS['wpdb']->posts, $seen, 'And reaches the real tables.' );
	}

	/**
	 * A disabled repair job leaves the tables alone.
	 */
	public function test_a_disabled_repair_job_does_nothing() {
		$this->save( array( 'repair_period' => 0 ) );

		$ran = 0;
		add_filter(
			'query',
			function ( $query ) use ( &$ran ) {
				if ( 0 === stripos( $query, 'REPAIR TABLE' ) ) {
					++$ran;
				}
				return $query;
			}
		);

		WP_DBManager_Cron::repair();

		$this->assertSame( 0, $ran, 'A disabled repair job runs no query.' );
	}

	/**
	 * An enabled repair job runs against every table.
	 */
	public function test_an_enabled_repair_job_runs() {
		$this->save( array( 'repair_period' => 604800 ) );

		$seen = '';
		add_filter(
			'query',
			function ( $query ) use ( &$seen ) {
				if ( 0 === stripos( $query, 'REPAIR TABLE' ) ) {
					$seen = $query;
				}
				return $query;
			}
		);

		WP_DBManager_Cron::repair();

		$this->assertStringContainsString( 'REPAIR TABLE', $seen, 'An enabled one repairs.' );
	}

	/**
	 * A successful scheduled backup e-mails when an address is configured.
	 *
	 * @group requires-mysqldump
	 */
	public function test_a_successful_scheduled_backup_mails() {
		if ( ! is_executable( $this->mysqldump_path() ) ) {
			$this->markTestSkipped( 'mysqldump is not available in this environment.' );
		}

		$mails = 0;
		add_filter(
			'pre_wp_mail',
			function () use ( &$mails ) {
				++$mails;
				return true;
			}
		);

		$this->save(
			array(
				'backup_period' => 86400,
				'backup_email'  => 'someone@example.com',
			)
		);

		WP_DBManager_Cron::backup();

		$this->assertSame( 1, $mails, 'A successful scheduled backup mails once.' );
	}

	/**
	 * The scheduled backup's mail carries the dump only when the setting says so.
	 *
	 * Runs the real dump through the real wp_mail() and reads what PHPMailer
	 * built, so a setting that is saved but never reaches the mailer fails here.
	 *
	 * @group requires-mysqldump
	 * @dataProvider data_attach_settings
	 *
	 * @param int  $attach Stored "Attach Backup File" value.
	 * @param int  $gzip   Stored "GZIP Database Backup File" value.
	 * @param bool $expect Whether the dump should be attached.
	 */
	public function test_the_scheduled_mail_follows_the_attach_setting( $attach, $gzip, $expect ) {
		if ( ! is_executable( $this->mysqldump_path() ) ) {
			$this->markTestSkipped( 'mysqldump is not available in this environment.' );
		}

		// The e2e mail catcher short-circuits wp_mail() before PHPMailer is built.
		remove_all_filters( 'pre_wp_mail' );
		reset_phpmailer_instance();

		$this->save(
			array(
				'backup_period'       => 86400,
				'backup_email'        => 'someone@example.com',
				'backup_email_attach' => $attach,
				'backup_gzip'         => $gzip,
			)
		);

		WP_DBManager_Cron::backup();

		$backups = WP_DBManager_Backups::all( $this->backup_dir );
		$this->assertCount( 1, $backups, 'The scheduled backup wrote a dump.' );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertNotFalse( $mailer->get_sent(), 'The scheduled backup was mailed.' );

		$attached = array_map( 'basename', array_column( $mailer->getAttachments(), 0 ) );

		if ( $expect ) {
			$this->assertSame( array( $backups[0]['name'] ), $attached, 'The dump written is the dump attached.' );
		} else {
			$this->assertSame( array(), $attached, 'Declining the attachment leaves the dump out of the mail.' );
		}
	}

	/**
	 * Attach on and off, with and without gzip.
	 *
	 * @return array
	 */
	public static function data_attach_settings() {
		return array(
			'attach, plain' => array( 1, 0, true ),
			'attach, gzip'  => array( 1, 1, true ),
			'no attach'     => array( 0, 0, false ),
		);
	}

	/**
	 * With no address configured, a successful backup is silent.
	 *
	 * @group requires-mysqldump
	 */
	public function test_a_successful_backup_without_an_address_is_silent() {
		if ( ! is_executable( $this->mysqldump_path() ) ) {
			$this->markTestSkipped( 'mysqldump is not available in this environment.' );
		}

		$mails = 0;
		add_filter(
			'pre_wp_mail',
			function () use ( &$mails ) {
				++$mails;
				return true;
			}
		);

		$this->save(
			array(
				'backup_period' => 86400,
				'backup_email'  => '',
			)
		);

		WP_DBManager_Cron::backup();

		$this->assertCount( 1, WP_DBManager_Backups::all( $this->backup_dir ), 'The backup still ran; only the mail was skipped.' );
		$this->assertSame( 0, $mails, 'With no address configured there is nobody to mail.' );
	}

	/**
	 * A failed scheduled backup sends no e-mail.
	 *
	 * The pre-3.0.0 job renamed and mailed whatever was on disk, so a dump that
	 * never ran arrived as a zero byte attachment that looked like a backup.
	 */
	public function test_a_failed_scheduled_backup_sends_no_mail() {
		$mails = 0;

		add_filter(
			'pre_wp_mail',
			function () use ( &$mails ) {
				++$mails;
				return true;
			}
		);

		$this->save(
			array(
				'backup_period' => 86400,
				'backup_email'  => 'someone@example.com',
				'mysqldumppath' => '/nonexistent/mysqldump',
			)
		);

		WP_DBManager_Cron::backup();

		$this->assertSame( 0, $mails, 'And a failed backup mails nothing, rather than mailing an empty file.' );
	}
}
