<?php
/**
 * Updates from GitHub releases.
 *
 * Self-contained: only the marked line in casoware-craftclock.php refers to this class.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Updater {
	private const UPDATE_URI = 'https://github.com/casoware/craftclock';
	private const API_URL    = 'https://api.github.com/repos/casoware/craftclock/releases/latest';
	private const ASSET_NAME = 'casoware-craftclock.zip';
	private const CACHE_KEY  = 'cwcc_github_release';

	/**
	 * Register WordPress update hooks.
	 */
	public static function init(): void {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'filter_update' ), 20, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'filter_plugin_information' ), 20, 3 );
	}

	/**
	 * Supply update data for WordPress's Update URI system.
	 *
	 * @param array|false $update Existing update data.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin basename.
	 * @param string[]    $locales Installed locales.
	 * @return array|false
	 */
	public static function filter_update( $update, array $plugin_data, string $plugin_file, array $locales ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( plugin_basename( CWCC_FILE ) !== $plugin_file ) {
			return $update;
		}

		if ( self::UPDATE_URI !== (string) ( $plugin_data['UpdateURI'] ?? '' ) ) {
			return $update;
		}

		$release = self::get_latest_release();
		if ( null === $release ) {
			return false;
		}

		return array(
			'slug'         => 'casoware-craftclock',
			'version'      => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['package'],
			'requires_php' => '8.3',
		);
	}

	/**
	 * Provide the plugin-information modal for this externally hosted plugin.
	 *
	 * @param false|object|array $result Existing API result.
	 * @param string             $action Plugin API action.
	 * @param object             $args API arguments.
	 * @return false|object|array
	 */
	public static function filter_plugin_information( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action || 'casoware-craftclock' !== (string) ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = self::get_latest_release();
		$version = null !== $release ? $release['version'] : CWCC_VERSION;
		$package = null !== $release ? $release['package'] : '';
		$url     = null !== $release ? $release['html_url'] : self::UPDATE_URI;

		$info = (object) array(
			'name'          => 'Casoware CraftClock',
			'slug'          => 'casoware-craftclock',
			'version'       => $version,
			'author'        => '<a href="https://github.com/casoware">casoware</a>',
			'homepage'      => self::UPDATE_URI,
			'url'           => $url,
			'requires'      => '7.0',
			'requires_php'  => '8.3',
			'download_link' => $package,
			'external'      => true,
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'Made-to-order lead times for WooCommerce', 'casoware-craftclock' ) . '</p>',
				'changelog'   => '<p>' . esc_html__( 'Release notes and downloads are on the GitHub releases page.', 'casoware-craftclock' ) . '</p>',
			),
		);

		if ( null !== $release && '' !== $release['published_at'] ) {
			$info->last_updated = $release['published_at'];
		}

		return $info;
	}

	/**
	 * Fetch and normalize the latest stable GitHub Release.
	 *
	 * GitHub's /releases/latest endpoint ignores drafts and prereleases. Results
	 * are cached so normal WordPress update checks do not consume unnecessary
	 * GitHub API requests.
	 *
	 * @return array|null
	 */
	private static function get_latest_release(): ?array {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['version'], $cached['package'], $cached['html_url'] ) ) {
			return $cached;
		}
		if ( 'unavailable' === $cached ) {
			return null;
		}

		$response = wp_remote_get(
			self::API_URL,
			array(
				'timeout'    => 8,
				'user-agent' => 'Casoware-CraftClock/' . CWCC_VERSION, // The WordPress default includes the site address.
				'headers'    => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) || empty( $data['html_url'] ) || empty( $data['assets'] ) || ! is_array( $data['assets'] ) ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$version = ltrim( sanitize_text_field( (string) $data['tag_name'] ), 'vV' );
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$package = '';
		foreach ( $data['assets'] as $asset ) {
			if (
				is_array( $asset ) &&
				self::ASSET_NAME === (string) ( $asset['name'] ?? '' ) &&
				! empty( $asset['browser_download_url'] )
			) {
				$package = esc_url_raw( (string) $asset['browser_download_url'] );
				break;
			}
		}

		if ( '' === $package ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$release = array(
			'version'      => $version,
			'package'      => $package,
			'html_url'     => esc_url_raw( (string) $data['html_url'] ),
			'published_at' => sanitize_text_field( (string) ( $data['published_at'] ?? '' ) ),
		);

		set_site_transient( self::CACHE_KEY, $release, HOUR_IN_SECONDS );
		return $release;
	}
}
