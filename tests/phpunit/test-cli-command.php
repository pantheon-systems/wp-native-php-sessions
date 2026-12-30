<?php
/**
 * Tests for the `wp pantheon session` WP-CLI commands, run against the WP-CLI framework from Composer.
 *
 * @package WPNPS
 */

use Pantheon_Sessions\Session;

/**
 * Pantheon_Sessions\CLI_Command tests.
 */
class Test_CLI_Command extends WP_UnitTestCase {

	/**
	 * Captures WP-CLI output instead of printing it.
	 *
	 * @var \WP_CLI\Loggers\Execution
	 */
	private $logger;

	/**
	 * Load the WP-CLI framework once, then the plugin's commands.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		if ( ! defined( 'WP_CLI_ROOT' ) ) {
			define( 'WP_CLI_ROOT', dirname( __DIR__, 2 ) . '/vendor/wp-cli/wp-cli' );
		}
		require_once WP_CLI_ROOT . '/php/utils.php';
		require_once WP_CLI_ROOT . '/php/dispatcher.php';

		// WP_CLI::error() and halt() throw ExitException instead of exiting PHPUnit.
		$capture_exit = new ReflectionProperty( 'WP_CLI', 'capture_exit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$capture_exit->setAccessible( true );
		}
		$capture_exit->setValue( null, true );

		// The runner reads its config (debug, disabled commands) while registering commands.
		$runner = WP_CLI::get_runner();
		$config = new ReflectionProperty( $runner, 'config' );
		if ( PHP_VERSION_ID < 80100 ) {
			$config->setAccessible( true );
		}
		$config->setValue( $runner, WP_CLI::get_configurator()->to_array()[0] );

		// WP_CLI::add_command() registers nothing unless WP-CLI is running.
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		require_once dirname( __DIR__, 2 ) . '/inc/class-cli-command.php';

		// `pantheon session` has no `pantheon` parent, so WP-CLI defers it until before a command runs.
		( new \WP_CLI\Bootstrap\RegisterDeferredCommands() )->add_deferred_commands();
	}

	/**
	 * Fresh output capture and an empty sessions table for each test.
	 */
	public function set_up() {
		global $wpdb;
		parent::set_up();

		// The key commands create, rename and drop tables; let them, instead of the test framework's temporary tables.
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		$this->reset_sessions_table();

		$this->logger = new \WP_CLI\Loggers\Execution();
		WP_CLI::set_logger( $this->logger );
	}

	/**
	 * Leaves the sessions table as the other test classes expect it.
	 */
	public function tear_down() {
		$this->reset_sessions_table();
		parent::tear_down();
	}

	/**
	 * Empty sessions table with its `id` primary key, and no backup or temporary copies.
	 */
	private function reset_sessions_table() {
		global $wpdb;
		$table = $wpdb->pantheon_sessions;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( [ 'bak_pantheon_sessions', 'temp_pantheon_sessions', 'sessions_temp_clone' ] as $copy ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$copy}" );
		}
		if ( ! in_array( 'id', $this->get_columns( $table ), true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN id BIGINT AUTO_INCREMENT PRIMARY KEY FIRST" );
		}
		$wpdb->query( "DELETE FROM {$table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Runs a command through WP-CLI's dispatcher, which validates arguments as `wp` does.
	 *
	 * @param string $command    Command line after `wp pantheon session`, e.g. 'delete'.
	 * @param array  $args       Positional arguments.
	 * @param array  $assoc_args Associative arguments.
	 * @return string Everything the command printed.
	 */
	private function run_command( $command, $args = [], $assoc_args = [] ) {
		$subcommand = $this->find_command( 'pantheon', 'session', $command );
		$this->assertNotFalse( $subcommand, "`wp pantheon session {$command}` is not registered." );

		ob_start();
		try {
			$subcommand->invoke( $args, $assoc_args, $assoc_args );
		} finally {
			$output = ob_get_clean();
		}
		return $output . $this->logger->stdout;
	}

	/**
	 * Looks up a registered command, e.g. find_command( 'pantheon', 'session' ).
	 *
	 * @param string ...$path Command name, then subcommand names.
	 * @return \WP_CLI\Dispatcher\Subcommand|\WP_CLI\Dispatcher\CompositeCommand|false
	 */
	private function find_command( ...$path ) {
		$command = WP_CLI::get_root_command();
		foreach ( $path as $name ) {
			$args    = [ $name ];
			$command = $command->find_subcommand( $args );
			if ( ! $command ) {
				return false;
			}
		}
		return $command;
	}

	/**
	 * Expects a command to stop with WP_CLI::error() and the given message.
	 *
	 * @param string   $message Expected error text.
	 * @param callable $run     Runs the command.
	 */
	private function assert_cli_error( $message, $run ) {
		try {
			$run();
			$this->fail( 'Expected WP_CLI::error().' );
		} catch ( \WP_CLI\ExitException $e ) {
			$this->assertSame( 1, $e->getCode() );
			$this->assertStringContainsString( $message, $this->logger->stderr );
		}
	}

	/**
	 * Creates a stored session.
	 *
	 * @param string $sid  Session ID.
	 * @param string $data Session data.
	 */
	private function create_session( $sid, $data = 'foo|s:3:"bar";' ) {
		Session::create_for_sid( $sid )->set_data( $data );
	}

	/**
	 * Column names of a table, in order.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function get_columns( $table ) {
		global $wpdb;
		return wp_list_pluck( $wpdb->get_results( "SHOW COLUMNS FROM {$table}" ), 'Field' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * `wp pantheon session` and its five subcommands are registered from the docblocks.
	 */
	public function test_commands_are_registered() {
		$session = $this->find_command( 'pantheon', 'session' );
		$this->assertNotFalse( $session, '`wp pantheon session` is not registered.' );

		$subcommands = array_keys( $session->get_subcommands() );
		sort( $subcommands );
		$this->assertSame( [ 'add-index', 'delete', 'list', 'primary-key-finalize', 'primary-key-revert' ], $subcommands );
	}

	/**
	 * `wp pantheon session list --format=json` prints the stored sessions with the default fields.
	 */
	public function test_list_json() {
		$this->create_session( 'SESScli1' );

		$sessions = json_decode( $this->run_command( 'list', [], [ 'format' => 'json' ] ), true );

		$this->assertCount( 1, $sessions );
		$this->assertSame( [ 'session_id', 'user_id', 'datetime', 'ip_address', 'data' ], array_keys( $sessions[0] ) );
		$this->assertSame( 'SESScli1', $sessions[0]['session_id'] );
		$this->assertSame( 'foo|s:3:"bar";', $sessions[0]['data'] );
	}

	/**
	 * `wp pantheon session list --format=count` counts the sessions.
	 */
	public function test_list_count() {
		$this->create_session( 'SESScli1' );
		$this->create_session( 'SESScli2' );

		$this->assertSame( '2', trim( $this->run_command( 'list', [], [ 'format' => 'count' ] ) ) );
	}

	/**
	 * `wp pantheon session list` prints a table by default.
	 */
	public function test_list_table() {
		$this->create_session( 'SESScli1' );

		$output = $this->run_command( 'list' );

		// Outside a terminal, WP-CLI prints tables as tab-separated rows.
		$this->assertMatchesRegularExpression( '/^session_id\tuser_id\tdatetime\tip_address\tdata$/m', $output );
		$this->assertMatchesRegularExpression( '/^SESScli1\t/m', $output );
	}

	/**
	 * `wp pantheon session delete <id>` deletes only that session.
	 */
	public function test_delete_one() {
		$this->create_session( 'SESScli1' );
		$this->create_session( 'SESScli2' );

		$this->run_command( 'delete', [ 'SESScli1' ] );

		$this->assertStringContainsString( 'Session destroyed: SESScli1', $this->logger->stdout );
		$this->assertFalse( Session::get_by_sid( 'SESScli1' ) );
		$this->assertNotFalse( Session::get_by_sid( 'SESScli2' ) );
	}

	/**
	 * `wp pantheon session delete` warns about an unknown session ID.
	 */
	public function test_delete_unknown() {
		$this->run_command( 'delete', [ 'SESSmissing' ] );

		$this->assertStringContainsString( "Warning: Session doesn't exist: SESSmissing", $this->logger->stderr );
	}

	/**
	 * `wp pantheon session delete --all` deletes every session.
	 */
	public function test_delete_all() {
		global $wpdb;
		$this->create_session( 'SESScli1' );
		$this->create_session( 'SESScli2' );

		$this->run_command( 'delete', [], [ 'all' => true ] );

		$this->assertStringContainsString( 'Session destroyed: SESScli1', $this->logger->stdout );
		$this->assertStringContainsString( 'Session destroyed: SESScli2', $this->logger->stdout );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->pantheon_sessions}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * `wp pantheon session delete --all` warns when there is nothing to delete.
	 */
	public function test_delete_all_empty() {
		$this->run_command( 'delete', [], [ 'all' => true ] );

		$this->assertStringContainsString( 'Warning: No sessions to delete.', $this->logger->stderr );
	}

	/**
	 * `add-index` adds the primary key and keeps the sessions; `primary-key-finalize` drops the backup.
	 */
	public function test_add_index_then_finalize() {
		global $wpdb;
		$table  = $wpdb->pantheon_sessions;
		$backup = $wpdb->prefix . 'bak_pantheon_sessions';

		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->create_session( 'SESScli1' );

		$this->run_command( 'add-index' );

		$this->assertSame( 'id', $this->get_columns( $table )[0] );
		$this->assertNotFalse( Session::get_by_sid( 'SESScli1' ) );
		$this->assertStringContainsString( 'Operation complete', $this->logger->stdout );
		$this->assertSame( $backup, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $backup ) ) );

		$this->run_command( 'primary-key-finalize' );

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $backup ) ) );
	}

	/**
	 * `add-index --start_point=1` skips the first site of a network.
	 */
	public function test_add_index_start_point_skips_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'The start point only applies to multisite.' );
		}

		global $wpdb;
		$blog_id = self::factory()->blog->create();
		$wpdb->query( "ALTER TABLE {$wpdb->pantheon_sessions} DROP COLUMN id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		try {
			$this->run_command( 'add-index', [], [ 'start_point' => '1' ] );
		} finally {
			wp_delete_site( $blog_id );
		}

		$this->assertStringContainsString( "Processing site {$blog_id}.", $this->logger->stdout );
		$this->assertNotContains( 'id', $this->get_columns( $wpdb->pantheon_sessions ) );
	}

	/**
	 * `add-index` on a table that already has the primary key stops on a single site.
	 */
	public function test_add_index_when_key_exists() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On multisite the command logs and carries on to the next site.' );
		}

		$this->assert_cli_error(
			'ID column already exists',
			function () {
				$this->run_command( 'add-index' );
			}
		);
	}

	/**
	 * `primary-key-revert` restores the table from before `add-index`.
	 */
	public function test_add_index_then_revert() {
		global $wpdb;
		$table = $wpdb->pantheon_sessions;

		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->create_session( 'SESScli1' );
		$this->run_command( 'add-index' );
		$this->assertSame( 'id', $this->get_columns( $table )[0] );

		$this->run_command( 'primary-key-revert' );

		$this->assertNotContains( 'id', $this->get_columns( $table ) );
		$this->assertNotFalse( Session::get_by_sid( 'SESScli1' ) );
		$this->assertStringContainsString( 'Rolled back to previous state successfully', $this->logger->stdout );
	}

	/**
	 * `primary-key-finalize` and `primary-key-revert` stop on a single site when there is no backup table.
	 */
	public function test_finalize_and_revert_without_backup() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On multisite the commands log and carry on to the next site.' );
		}

		$this->assert_cli_error(
			'Old table does not exist to be removed.',
			function () {
				$this->run_command( 'primary-key-finalize' );
			}
		);
		$this->assert_cli_error(
			'There is no old table to roll back to.',
			function () {
				$this->run_command( 'primary-key-revert' );
			}
		);
	}
}
