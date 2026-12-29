<?php
/**
 * Self-hosted WordPress plugin updates.
 *
 * Add updates to a plugin:
 * 1. Copy this updates/ folder into the plugin.
 * 2. In the plugin’s main file: require_once plugin_dir_path( __FILE__ ) . 'updates/index.php';
 *    Also add an Update URI header so WordPress.org never offers a same-named plugin as an update.
 * 3. Set info_url and download_url in info.json, pointing to where you host your info.json and zip.
 *
 * Create a release:
 * 1. Bump version in the plugin’s main file header as usual.
 * 2. Run wp create-release-{plugin-folder} (plugin must be active), or zip the plugin folder and set version in info.json.
 * 3. Commit and push info.json and the zip to where you host your info.json and zip.
 */

defined( 'ABSPATH' ) || exit;

/*
 * The class is anonymous so each plugin always runs its own copy of this file,
 * even when several plugins on the same site include different versions of it.
 */
( new class( dirname( __DIR__ ) ) {

	/**
	 * How long to remember a remote response, whether it succeeded or failed.
	 */
	private const CACHE_TTL = MINUTE_IN_SECONDS;

	/**
	 * Absolute plugin directory, without a trailing slash.
	 *
	 * @var string
	 */
	private $plugin_dir;

	/**
	 * Plugin directory name (e.g. my-plugin).
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Absolute path to the main plugin file, or an empty string if not found.
	 *
	 * @var string
	 */
	private $plugin_file;

	/**
	 * Plugin basename (e.g. my-plugin/my-plugin.php).
	 *
	 * @var string
	 */
	private $plugin_basename;

	/**
	 * Public URL to info.json.
	 *
	 * @var string
	 */
	private $info_url;

	/**
	 * Transient key for caching the remote info.json.
	 *
	 * @var string
	 */
	private $cache_key;

	/**
	 * @param string $plugin_dir Absolute plugin directory.
	 */
	public function __construct( $plugin_dir ) {
		$info = $this->read_local_info();

		$this->plugin_dir      = $plugin_dir;
		$this->slug            = basename( $plugin_dir );
		$this->plugin_file     = $this->find_main_file();
		$this->plugin_basename = plugin_basename( $this->plugin_file );
		$this->info_url        = $info['info_url'] ?? '';
		$this->cache_key       = $this->slug . '_custom_upd';
	}

	/**
	 * Hook into WordPress and WP-CLI.
	 */
	public function register(): void {
		if ( ! $this->plugin_file || ! $this->info_url || ! $this->plugin_headers()['Version'] ) {
			return;
		}

		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 20, 3 );
		add_filter( 'site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );
		add_action( 'upgrader_process_complete', array( $this, 'purge_cache' ), 10, 2 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command(
				'create-release-' . $this->slug,
				function () {
					$this->release();
				},
				array(
					'shortdesc' => 'Update info.json and rebuild the plugin release zip.',
				)
			);
		}
	}

	/**
	 * Read this plugin's own info.json.
	 *
	 * @return array<string, mixed>|null Null if missing or invalid.
	 */
	private function read_local_info() {
		$path = __DIR__ . '/info.json';
		$info = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;

		return is_array( $info ) ? $info : null;
	}

	/**
	 * Find the main plugin file in the plugin directory.
	 */
	private function find_main_file(): string {
		foreach ( glob( $this->plugin_dir . '/*.php' ) ?: array() as $file ) {
			if ( get_file_data( $file, array( 'Name' => 'Plugin Name' ) )['Name'] ) {
				return $file;
			}
		}

		return '';
	}

	/**
	 * Read metadata from the installed plugin header.
	 *
	 * @return array<string, string>
	 */
	private function plugin_headers() {
		return get_file_data(
			$this->plugin_file,
			array(
				'Name'        => 'Plugin Name',
				'Description' => 'Description',
				'Version'     => 'Version',
				'Author'      => 'Author',
				'AuthorURI'   => 'Author URI',
				'RequiresWP'  => 'Requires at least',
				'RequiresPHP' => 'Requires PHP',
				'TestedUpTo'  => 'Tested up to',
			)
		);
	}

	/**
	 * Fetch and decode the remote info.json (cached).
	 *
	 * @return object|false
	 */
	private function request() {
		$body = get_transient( $this->cache_key );

		if ( ! is_string( $body ) ) {
			$response = wp_remote_get(
				$this->info_url,
				array(
					'timeout' => 5,
					'headers' => array(
						'Accept' => 'application/json',
					),
				)
			);

			// Failures are cached as an empty string so an outage can't stall every admin page.
			$body = 200 === wp_remote_retrieve_response_code( $response )
				? wp_remote_retrieve_body( $response )
				: '';

			set_transient( $this->cache_key, $body, self::CACHE_TTL );
		}

		$decoded = json_decode( $body );

		return is_object( $decoded ) ? $decoded : false;
	}

	/**
	 * Prefer a remote info.json value, otherwise use a local fallback.
	 *
	 * @param object $remote   Remote manifest.
	 * @param string $key      Field name.
	 * @param string $fallback Fallback value.
	 */
	private function meta_value( $remote, $key, $fallback = '' ) {
		return isset( $remote->$key ) && '' !== $remote->$key ? $remote->$key : $fallback;
	}

	/**
	 * Populate the plugin details modal (“View details”).
	 *
	 * @param false|object|array $result plugins_api result.
	 * @param string             $action API action.
	 * @param object             $args   Request args.
	 * @return false|object|array
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if (
			'plugin_information' !== $action
			|| ! is_object( $args )
			|| empty( $args->slug )
			|| ! in_array( $args->slug, array( $this->slug, $this->plugin_basename ), true )
		) {
			return $result;
		}

		$remote = $this->request();
		if ( ! $remote ) {
			return $result;
		}

		$headers = $this->plugin_headers();
		$author  = $headers['Author'];
		if ( $author && $headers['AuthorURI'] ) {
			$author = '<a href="' . esc_url( $headers['AuthorURI'] ) . '">' . esc_html( $author ) . '</a>';
		}

		$res                 = new stdClass();
		$res->name           = $this->meta_value( $remote, 'name', $headers['Name'] );
		$res->slug           = $this->meta_value( $remote, 'slug', $this->slug );
		$res->version        = $this->meta_value( $remote, 'version', $headers['Version'] );
		$res->tested         = $this->meta_value( $remote, 'tested', $headers['TestedUpTo'] );
		$res->requires       = $this->meta_value( $remote, 'requires', $headers['RequiresWP'] );
		$res->author         = $this->meta_value( $remote, 'author', $author );
		$res->author_profile = $this->meta_value( $remote, 'author_profile' );
		$res->download_link  = $this->meta_value( $remote, 'download_url' );
		$res->trunk          = $this->meta_value( $remote, 'download_url' );
		$res->requires_php   = $this->meta_value( $remote, 'requires_php', $headers['RequiresPHP'] );
		$res->last_updated   = $this->meta_value( $remote, 'last_updated' );

		$res->sections = array();
		foreach ( array( 'description', 'installation', 'changelog', 'screenshots' ) as $section ) {
			if ( ! empty( $remote->sections->$section ) ) {
				$res->sections[ $section ] = $remote->sections->$section;
			}
		}

		if ( empty( $res->sections['description'] ) && $headers['Description'] ) {
			$res->sections['description'] = $headers['Description'];
		}

		if ( ! empty( $remote->banners ) && is_object( $remote->banners ) ) {
			$res->banners = array(
				'low'  => $remote->banners->low ?? '',
				'high' => $remote->banners->high ?? '',
			);
		}

		return $res;
	}

	/**
	 * Push an update into the plugins update transient when a newer version exists.
	 *
	 * @param object $transient site_transient_update_plugins value.
	 * @return object
	 */
	public function filter_update_plugins( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		$remote = $this->request();
		if ( ! $remote || empty( $remote->version ) || empty( $remote->download_url ) ) {
			return $transient;
		}

		$headers      = $this->plugin_headers();
		$requires     = $this->meta_value( $remote, 'requires', $headers['RequiresWP'] );
		$requires_php = $this->meta_value( $remote, 'requires_php', $headers['RequiresPHP'] );

		if (
			version_compare( $headers['Version'], $remote->version, '<' )
			&& ( ! $requires || version_compare( get_bloginfo( 'version' ), $requires, '>=' ) )
			&& ( ! $requires_php || version_compare( PHP_VERSION, $requires_php, '>=' ) )
		) {
			$res              = new stdClass();
			$res->slug        = $this->slug;
			$res->plugin      = $this->plugin_basename;
			$res->new_version = $remote->version;
			$res->tested      = $this->meta_value( $remote, 'tested', $headers['TestedUpTo'] );
			$res->package     = $remote->download_url;

			$transient->response[ $this->plugin_basename ] = $res;
		}

		return $transient;
	}

	/**
	 * Clear the cached manifest after a plugin update.
	 *
	 * @param \WP_Upgrader $upgrader Upgrader instance.
	 * @param array        $options  Upgrade options.
	 */
	public function purge_cache( $upgrader, $options ): void {
		if ( 'update' === ( $options['action'] ?? '' ) && 'plugin' === ( $options['type'] ?? '' ) ) {
			delete_transient( $this->cache_key );
		}
	}

	/**
	 * Whether a path should be omitted from the release zip.
	 *
	 * @param string $relative_path Path relative to the plugin directory.
	 * @param string $zip_name      Zip filename, e.g. my-plugin.zip.
	 */
	private function should_exclude( $relative_path, $zip_name ): bool {
		$parts    = explode( '/', $relative_path );
		$basename = end( $parts );

		foreach ( $parts as $part ) {
			// Skip all dotfiles and dot-folders (.git, .env, .github, .DS_Store, etc.).
			if ( str_starts_with( $part, '.' ) || in_array( $part, array( 'node_modules', '__MACOSX', 'Thumbs.db' ), true ) ) {
				return true;
			}
		}

		return in_array( $basename, array( $zip_name, $zip_name . '.tmp' ), true )
			|| in_array( strtolower( pathinfo( $basename, PATHINFO_EXTENSION ) ), array( 'log', 'sql' ), true );
	}

	/**
	 * Update info.json from the plugin header and rebuild the release zip.
	 */
	private function release(): void {
		if ( ! class_exists( 'ZipArchive' ) ) {
			WP_CLI::error( 'PHP ZipArchive is required to build the release zip.' );
		}

		$info = $this->read_local_info();
		if ( null === $info ) {
			WP_CLI::error( 'updates/info.json is missing or is not valid JSON.' );
		}

		$version         = $this->plugin_headers()['Version'];
		$info['version'] = $version;

		$encoded = wp_json_encode( $info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $encoded || false === file_put_contents( __DIR__ . '/info.json', $encoded . "\n" ) ) {
			WP_CLI::error( 'Could not write updates/info.json.' );
		}

		$zip_name = $this->slug . '.zip';
		$zip_path = __DIR__ . '/' . $zip_name;
		$tmp_zip  = $zip_path . '.tmp';

		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			WP_CLI::error( 'Could not create a temporary zip file.' );
		}

		$zip->addEmptyDir( $this->slug );

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->plugin_dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $file_info ) {
			$realpath = realpath( $file_info->getPathname() );

			// Skip broken links and links pointing outside the plugin.
			if ( ! $realpath || 0 !== strpos( $realpath, $this->plugin_dir . DIRECTORY_SEPARATOR ) ) {
				continue;
			}

			$relative = str_replace( '\\', '/', substr( $realpath, strlen( $this->plugin_dir ) + 1 ) );
			if ( $this->should_exclude( $relative, $zip_name ) ) {
				continue;
			}

			if ( $file_info->isDir() ) {
				$zip->addEmptyDir( $this->slug . '/' . $relative );
			} elseif ( $file_info->isFile() ) {
				$zip->addFile( $realpath, $this->slug . '/' . $relative );
			}
		}

		if ( ! $zip->close() || ! rename( $tmp_zip, $zip_path ) ) {
			WP_CLI::error( 'Could not write the release zip.' );
		}

		WP_CLI::success( sprintf( 'Updated %s/updates/info.json to %s and built %s.', $this->slug, $version, $zip_name ) );
	}
} )->register();
