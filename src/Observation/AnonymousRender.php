<?php
/**
 * Renders one observation request as a logged-out visitor without caching.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Observation;

/**
 * Strips authentication and caching for a single request bearing a valid observe token.
 *
 * This class only removes privileges. It never grants a capability or elevates a user.
 */
final class AnonymousRender {
	/**
	 * Register early hooks during Plugin::boot() before determine_current_user runs.
	 */
	public static function register(): void {
		add_filter( 'determine_current_user', array( self::class, 'determineCurrentUser' ), PHP_INT_MAX );
		add_filter( 'show_admin_bar', array( self::class, 'filterAdminBar' ), PHP_INT_MAX );
		add_action( 'send_headers', array( self::class, 'sendNoCacheHeaders' ), 0 );
	}

	/**
	 * Force the current user to 0 (logged-out visitor) when a valid observe token is present.
	 */
	public static function determineCurrentUser( mixed $userId ): mixed {
		if ( ! self::hasValidToken() ) {
			return $userId;
		}

		self::markNoCache();
		return 0;
	}

	/**
	 * Hide the admin bar during an anonymous observation render.
	 */
	public static function filterAdminBar( bool $show ): bool {
		if ( ! self::hasValidToken() ) {
			return $show;
		}

		return false;
	}

	/**
	 * Prevent page and browser caches from storing the observed response.
	 */
	public static function sendNoCacheHeaders(): void {
		if ( ! self::hasValidToken() ) {
			return;
		}

		self::markNoCache();
		nocache_headers();
	}

	/**
	 * Whether the current request carries a valid, unused observe token.
	 */
	public static function hasValidToken(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Validated by HMAC-SHA256 single-use ObserveToken; only removes privileges.
		if ( ! isset( $_GET[ ObserveToken::QUERY_ARG ] ) || ! is_string( $_GET[ ObserveToken::QUERY_ARG ] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated strictly against hex/digit HMAC format in ObserveToken::verify().
		$token = wp_unslash( $_GET[ ObserveToken::QUERY_ARG ] );
		if ( '' === $token ) {
			return false;
		}

		return null !== ObserveToken::verify( $token );
	}

	private static function markNoCache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}
}
