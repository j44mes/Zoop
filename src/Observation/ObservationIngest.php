<?php
/**
 * Validates and extracts browser-submitted HTML into a live PageModel.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Observation;

use SEOStudio\Content\Extractor;
use SEOStudio\Content\FetchBlockedException;
use SEOStudio\Content\FetchFailure;
use SEOStudio\Content\LoopbackFetcher;
use SEOStudio\Content\PageModel;
use SEOStudio\Content\ProtectionPage;
use SEOStudio\Content\Renderer;
use SEOStudio\Content\Urls;

/**
 * Submitted HTML is untrusted. It is validated, parsed only, and never echoed.
 */
final class ObservationIngest {
	public function __construct(
		private readonly Extractor $extractor = new Extractor(),
		private readonly Renderer $renderer = new Renderer()
	) {}

	/**
	 * Validate a browser-observed page response and extract a live PageModel.
	 *
	 * @throws FetchBlockedException When the response is oversized, unpublished, off-host, non-200, a challenge page, or unreadable.
	 */
	public function ingest(
		int $postId,
		string $html,
		int $status,
		string $robotsHeader,
		string $finalUrl
	): PageModel {
		if ( strlen( $html ) > LoopbackFetcher::MAX_BYTES ) {
			throw $this->blocked( 'response_too_large', $status > 0 ? $status : 200 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception message, never echoed.
		}

		$post = function_exists( 'get_post' ) ? get_post( $postId ) : null;
		if ( $post instanceof \WP_Post && 'publish' !== $post->post_status ) {
			throw new FetchBlockedException( __( 'Publish first.', 'seo-studio' ), 'not_published', 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception message, never echoed.
		}

		$home = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$this->assertSameOrigin( $finalUrl, $home, $status );

		if ( 200 !== $status ) {
			if ( ProtectionPage::isChallenge( $html ) ) {
				throw $this->blocked( 'protection_page', $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Status is an integer, not HTML.
			}
			throw $this->blocked( 'http_status', $status > 0 ? $status : null ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Status is an integer, not HTML.
		}

		if ( ProtectionPage::isChallenge( $html ) ) {
			throw $this->blocked( 'protection_page', 200 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception message, never echoed.
		}

		if ( ProtectionPage::isUnreadable( $html, 'text/html' ) ) {
			throw $this->blocked( 'invalid_response', 200 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception message, never echoed.
		}

		$clean_url    = $this->stripObserveParam( trim( $finalUrl ) );
		$clean_robots = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $robotsHeader ) : trim( (string) preg_replace( '/[\r\n]+/', ' ', $robotsHeader ) );

		$context = array(
			'url'              => $clean_url,
			'render_mode'      => 'live',
			'observed_via'     => 'browser',
			'http_robots'      => $clean_robots,
			'is_https'         => str_starts_with( strtolower( $clean_url ), 'https://' ),
			'page_type'        => $post instanceof \WP_Post ? $post->post_type : '',
			'content_selector' => $post instanceof \WP_Post ? $this->renderer->selectorFor( $post ) : '',
		);

		return $this->extractor->extract( $html, $context );
	}

	/**
	 * Reject any final URL whose scheme, host, or port does not match home_url().
	 *
	 * @throws FetchBlockedException When the final URL is invalid or on another host.
	 */
	private function assertSameOrigin( string $finalUrl, string $homeUrl, int $status ): void {
		$target = $this->origin( $finalUrl );
		$home   = $this->origin( $homeUrl );
		if ( null === $target || null === $home ) {
			throw $this->blocked( 'unsafe_target', $status > 0 ? $status : null ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception message, never echoed.
		}

		if (
			$target['scheme'] !== $home['scheme']
			|| $target['host'] !== $home['host']
			|| $target['port'] !== $home['port']
		) {
			throw $this->blocked( 'unsafe_target', $status > 0 ? $status : null ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception message, never echoed.
		}
	}

	/**
	 * Extract scheme, normalised host, and port from an absolute HTTP(S) URL.
	 *
	 * @return array{scheme: string, host: string, port: int}|null
	 */
	private function origin( string $url ): ?array {
		$parts = Urls::parts( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$host = strtolower( rtrim( (string) $parts['host'], '.' ) );
		if ( '' === $host || str_contains( $host, '%' ) ) {
			return null;
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
		);
	}

	/**
	 * Remove the single-use observation token parameter so it is never stored in PageModel.
	 */
	private function stripObserveParam( string $url ): string {
		if ( function_exists( 'remove_query_arg' ) ) {
			return (string) remove_query_arg( ObserveToken::QUERY_ARG, $url );
		}

		$parts = Urls::parts( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['query'] ) ) {
			return $url;
		}

		parse_str( (string) $parts['query'], $params );
		unset( $params[ ObserveToken::QUERY_ARG ] );
		$base = explode( '?', $url, 2 )[0];
		if ( array() === $params ) {
			return $base;
		}

		return $base . '?' . http_build_query( $params );
	}

	private function blocked( string $reason, ?int $status ): FetchBlockedException {
		$exception = new FetchBlockedException( '', $reason, $status );

		return new FetchBlockedException( FetchFailure::attempt( $exception ), $reason, $status );
	}
}
