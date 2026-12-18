<?php
/**
 * Single-use signed token for browser observation.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Observation;

/**
 * Issues and verifies short-lived HMAC-SHA256 tokens tied to one post and user.
 */
final class ObserveToken {
	public const TTL       = 120;
	public const QUERY_ARG = 'seostudio_observe';

	private const TRANSIENT_PREFIX = 'seostudio_observe_';

	/**
	 * Issue a single-use token valid for 120 seconds for one post and user.
	 *
	 * @throws \InvalidArgumentException When the post or user ID is not positive.
	 */
	public static function issue( int $postId, int $userId, ?int $now = null ): string {
		if ( $postId <= 0 || $userId <= 0 ) {
			throw new \InvalidArgumentException( 'Observation tokens require positive post and user IDs.' );
		}

		$issued_at = $now ?? time();
		$expires   = $issued_at + self::TTL;
		$nonce     = bin2hex( random_bytes( 16 ) );
		$payload   = self::payload( $postId, $userId, $expires, $nonce );
		$signature = self::sign( $payload );

		set_transient(
			self::transientKey( $nonce ),
			array(
				'post_id' => $postId,
				'user_id' => $userId,
				'expires' => $expires,
			),
			self::TTL
		);

		return $payload . '.' . $signature;
	}

	/**
	 * Verify signature, expiry, and unused transient state without consuming the token.
	 *
	 * @return array{post_id: int, user_id: int, expires: int, nonce: string}|null
	 */
	public static function verify( string $token, ?int $now = null ): ?array {
		$parts = explode( '.', trim( $token ) );
		if ( 5 !== count( $parts ) ) {
			return null;
		}

		list( $raw_post, $raw_user, $raw_expires, $nonce, $signature ) = $parts;
		if ( ! ctype_digit( $raw_post ) || ! ctype_digit( $raw_user ) || ! ctype_digit( $raw_expires ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $nonce ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $signature ) ) {
			return null;
		}

		$post_id = (int) $raw_post;
		$user_id = (int) $raw_user;
		$expires = (int) $raw_expires;
		if ( $post_id <= 0 || $user_id <= 0 ) {
			return null;
		}

		$expected = self::sign( self::payload( $post_id, $user_id, $expires, $nonce ) );
		if ( ! hash_equals( $expected, $signature ) ) {
			return null;
		}

		$current = $now ?? time();
		if ( $current > $expires ) {
			return null;
		}

		$stored = get_transient( self::transientKey( $nonce ) );
		if ( ! is_array( $stored ) ) {
			return null;
		}

		if (
			(int) ( $stored['post_id'] ?? 0 ) !== $post_id
			|| (int) ( $stored['user_id'] ?? 0 ) !== $user_id
			|| (int) ( $stored['expires'] ?? 0 ) !== $expires
		) {
			return null;
		}

		return array(
			'post_id' => $post_id,
			'user_id' => $user_id,
			'expires' => $expires,
			'nonce'   => $nonce,
		);
	}

	/**
	 * Verify a token for a specific post and user, then delete its transient so it cannot be reused.
	 */
	public static function consume( string $token, int $postId, int $userId, ?int $now = null ): bool {
		$claims = self::verify( $token, $now );
		if ( null === $claims ) {
			return false;
		}

		if ( $claims['post_id'] !== $postId || $claims['user_id'] !== $userId ) {
			return false;
		}

		return delete_transient( self::transientKey( $claims['nonce'] ) );
	}

	private static function payload( int $postId, int $userId, int $expires, string $nonce ): string {
		return $postId . '.' . $userId . '.' . $expires . '.' . $nonce;
	}

	private static function sign( string $payload ): string {
		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	private static function transientKey( string $nonce ): string {
		return self::TRANSIENT_PREFIX . $nonce;
	}
}
