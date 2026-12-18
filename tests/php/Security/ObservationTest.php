<?php
/**
 * Security tests for browser observation tokens, anonymous rendering, and ingest limits.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Tests\Security;

use SEOStudio\Content\LoopbackFetcher;
use SEOStudio\Core\Plugin;
use SEOStudio\Observation\AnonymousRender;
use SEOStudio\Observation\ObserveToken;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Tokens are single-use, post-bound, user-bound, short-lived, and never elevate privileges.
 */
final class ObservationTest extends WP_UnitTestCase {
	private int $adminId = 0;

	private int $secondAdminId = 0;

	private int $subscriberId = 0;

	private int $postId = 0;

	private int $otherPostId = 0;

	public function set_up(): void {
		parent::set_up();
		Plugin::boot();
		Plugin::activate();
		Plugin::init();
		do_action( 'rest_api_init' );

		$this->adminId       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->secondAdminId = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriberId  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->postId        = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Published target',
				'post_content' => '<p>Published body content.</p>',
			)
		);
		$this->otherPostId   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Other target',
				'post_content' => '<p>Other body content.</p>',
			)
		);
		update_post_meta( $this->postId, '_seostudio_focus_keyphrase', 'published target' );
		update_post_meta( $this->otherPostId, '_seostudio_focus_keyphrase', 'other target' );
	}

	public function tear_down(): void {
		unset( $_GET[ ObserveToken::QUERY_ARG ] );
		parent::tear_down();
	}

	public function test_forged_token_gets_403(): void {
		wp_set_current_user( $this->adminId );

		$response = $this->submitObservation( $this->postId, '1.1.9999999999.' . str_repeat( 'a', 32 ) . '.' . str_repeat( 'b', 64 ) );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'seostudio_forbidden', $response->get_data()['code'] );
	}

	public function test_expired_token_gets_403(): void {
		wp_set_current_user( $this->adminId );
		$expired = ObserveToken::issue( $this->postId, $this->adminId, time() - ObserveToken::TTL - 1 );

		$this->assertNull( ObserveToken::verify( $expired ) );
		$response = $this->submitObservation( $this->postId, $expired );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'seostudio_forbidden', $response->get_data()['code'] );
	}

	public function test_reused_token_gets_403(): void {
		wp_set_current_user( $this->adminId );
		$token = $this->mintToken( $this->postId );

		$first = $this->submitObservation( $this->postId, $token );
		$this->assertSame( 200, $first->get_status() );

		$second = $this->submitObservation( $this->postId, $token );
		$this->assertSame( 403, $second->get_status() );
		$this->assertSame( 'seostudio_forbidden', $second->get_data()['code'] );
	}

	public function test_wrong_post_token_gets_403(): void {
		wp_set_current_user( $this->adminId );
		$token = $this->mintToken( $this->postId );

		$response = $this->submitObservation( $this->otherPostId, $token );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'seostudio_forbidden', $response->get_data()['code'] );
	}

	public function test_wrong_user_token_gets_403(): void {
		wp_set_current_user( $this->adminId );
		$token = $this->mintToken( $this->postId );

		wp_set_current_user( $this->secondAdminId );
		$response = $this->submitObservation( $this->postId, $token );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'seostudio_forbidden', $response->get_data()['code'] );
	}

	public function test_a_subscriber_cannot_mint_a_token(): void {
		wp_set_current_user( $this->subscriberId );
		$request  = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $this->postId . '/observe-token' );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'seostudio_forbidden', $response->get_data()['code'] );
	}

	public function test_anonymous_render_never_shows_a_draft_or_private_post(): void {
		wp_set_current_user( $this->adminId );
		$draft_id   = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Secret draft title',
				'post_content' => '<p>Secret draft body.</p>',
			)
		);
		$private_id = self::factory()->post->create(
			array(
				'post_status'  => 'private',
				'post_title'   => 'Secret private title',
				'post_content' => '<p>Secret private body.</p>',
			)
		);

		$auth_filter = fn (): int => $this->adminId;
		add_filter( 'determine_current_user', $auth_filter, 30 );
		try {
			foreach ( array( $draft_id, $private_id ) as $hidden_id ) {
				wp_set_current_user( $this->adminId );
				$token                           = ObserveToken::issue( $hidden_id, $this->adminId );
				$_GET[ ObserveToken::QUERY_ARG ] = $token;
				$determined_user                 = apply_filters( 'determine_current_user', false );

				$this->assertSame( 0, $determined_user );
				$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
				$this->assertFalse( apply_filters( 'show_admin_bar', true ) );
				// Never elevates an anonymous visitor either.
				$this->assertSame( 0, AnonymousRender::determineCurrentUser( 0 ) );

				wp_set_current_user( (int) $determined_user );
				$this->go_to( (string) get_permalink( $hidden_id ) );

				$this->assertTrue( $GLOBALS['wp_query']->is_404() );
				$this->assertFalse( $GLOBALS['wp_query']->have_posts() );
			}

			// A forged token never modifies the determined user.
			$_GET[ ObserveToken::QUERY_ARG ] = 'forged.token';
			$this->assertFalse( AnonymousRender::hasValidToken() );
			$this->assertSame( $this->adminId, apply_filters( 'determine_current_user', false ) );
			$this->assertSame( 0, AnonymousRender::determineCurrentUser( 0 ) );
		} finally {
			remove_filter( 'determine_current_user', $auth_filter, 30 );
		}
	}

	public function test_oversized_body_is_refused(): void {
		wp_set_current_user( $this->adminId );
		$token    = $this->mintToken( $this->postId );
		$too_big  = '<html><body>' . str_repeat( 'a', LoopbackFetcher::MAX_BYTES + 1 ) . '</body></html>';
		$response = $this->submitObservation( $this->postId, $token, $too_big );

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'seostudio_fetch_failed', $data['code'] );
		$this->assertSame( 'response_too_large', $data['data']['reason'] );
	}

	public function test_off_host_final_url_is_refused(): void {
		wp_set_current_user( $this->adminId );
		$token    = $this->mintToken( $this->postId );
		$response = $this->submitObservation(
			$this->postId,
			$token,
			$this->validHtml(),
			200,
			'https://evil.example/hijacked'
		);

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'seostudio_fetch_blocked', $data['code'] );
		$this->assertSame( 'unsafe_target', $data['data']['reason'] );
	}

	private function mintToken( int $postId ): string {
		$request  = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $postId . '/observe-token' );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( ObserveToken::TTL, $data['expires_in'] );
		$this->assertIsString( $data['url'] );
		$this->assertStringContainsString( ObserveToken::QUERY_ARG . '=', $data['url'] );

		return (string) $data['token'];
	}

	private function submitObservation(
		int $postId,
		string $token,
		?string $html = null,
		int $status = 200,
		?string $finalUrl = null
	): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $postId . '/observation' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'token'         => $token,
					'html'          => $html ?? $this->validHtml(),
					'status'        => $status,
					'robots_header' => '',
					'final_url'     => $finalUrl ?? (string) get_permalink( $postId ),
				)
			)
		);

		return rest_do_request( $request );
	}

	private function validHtml(): string {
		return '<!DOCTYPE html><html lang="en"><head><title>Published target guide</title>'
			. '<meta name="description" content="Published target overview.">'
			. '<link rel="stylesheet" href="/style.css"></head>'
			. '<body><main><h1>Published target</h1><p>Published target copy for visitors.</p></main></body></html>';
	}
}
