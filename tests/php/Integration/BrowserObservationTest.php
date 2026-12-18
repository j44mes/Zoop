<?php
/**
 * Integration tests for browser observation ingest and FetchLive protection stop.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Tests\Integration;

use SEOStudio\Content\FetchPolicy;
use SEOStudio\Content\LoopbackFetcher;
use SEOStudio\Core\Plugin;
use SEOStudio\Jobs\FetchLive;
use SEOStudio\Observation\ObserveToken;
use SEOStudio\Storage\PagesRepository;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Verifies fixture ingest produces a live browser model and a final score,
 * unpublished posts ask the editor to publish first, and nightly FetchLive stops
 * after three consecutive protection_page failures.
 */
final class BrowserObservationTest extends WP_UnitTestCase {
	private int $adminId = 0;

	public function set_up(): void {
		parent::set_up();
		Plugin::boot();
		Plugin::activate();
		Plugin::init();
		do_action( 'rest_api_init' );

		$this->adminId = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->adminId );
		delete_option( FetchLive::NOTICE_OPTION );
	}

	public function test_fixture_ingest_produces_a_live_model_and_a_final_score(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Rank tracker guide',
				'post_content' => '<p>Rank tracker content.</p>',
			)
		);
		update_post_meta( $post_id, '_seostudio_focus_keyphrase', 'rank tracker' );

		$token_request  = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $post_id . '/observe-token' );
		$token_response = rest_do_request( $token_request );
		$this->assertSame( 200, $token_response->get_status() );
		$issued = $token_response->get_data();
		$this->assertSame( 120, $issued['expires_in'] );
		$this->assertStringContainsString( ObserveToken::QUERY_ARG . '=', (string) $issued['url'] );

		$fixture_html = '<!DOCTYPE html><html lang="en"><head>'
			. '<title>Rank tracker guide for WordPress teams</title>'
			. '<meta name="description" content="Learn how a rank tracker helps teams monitor search performance across important pages.">'
			. '<link rel="stylesheet" href="' . home_url( '/wp-content/themes/test/style.css' ) . '">'
			. '</head><body><main>'
			. '<h1>Rank tracker guide</h1>'
			. '<h2>Why use a rank tracker</h2>'
			. '<p>' . str_repeat( 'A reliable rank tracker helps measure keyword visibility and page quality across published content. ', 20 ) . '</p>'
			. '<img src="/chart.png" alt="Rank tracker chart">'
			. '</main></body></html>';

		$ingest_request = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $post_id . '/observation' );
		$ingest_request->set_header( 'Content-Type', 'application/json' );
		$ingest_request->set_body(
			(string) wp_json_encode(
				array(
					'token'         => $issued['token'],
					'html'          => $fixture_html,
					'status'        => 200,
					'robots_header' => 'index, follow',
					'final_url'     => (string) $issued['url'],
				)
			)
		);

		$response = rest_do_request( $ingest_request );
		$this->assertSame( 200, $response->get_status() );
		$record = $response->get_data();

		$this->assertSame( 'live', $record['render_mode'] );
		$this->assertSame( 'live', $record['page_model']['render_mode'] );
		$this->assertSame( 'browser', $record['page_model']['observed_via'] );
		$this->assertSame( 'observed_html', $record['page_model']['metadata_status'] );
		$this->assertSame( 'index, follow', $record['page_model']['robots_http'] );
		$this->assertStringNotContainsString( ObserveToken::QUERY_ARG, (string) $record['url'] );
		$this->assertStringNotContainsString( ObserveToken::QUERY_ARG, (string) $record['page_model']['url'] );
		$this->assertTrue( $record['presentation']['definitive'] );
		$this->assertNotEmpty( $record['last_fetched_at'] );
		$this->assertNotEmpty( $record['scores'] );

		$onpage = null;
		foreach ( $record['scores'] as $score ) {
			if ( 'onpage' === $score['engine'] ) {
				$onpage = $score;
				break;
			}
		}
		$this->assertIsArray( $onpage );
		$this->assertGreaterThan( 0, $onpage['score'] );
		$this->assertGreaterThanOrEqual( 95, $onpage['denominator'] );
		$this->assertTrue( $onpage['current'] );

		$stored_model = ( new PagesRepository() )->loadModel( $post_id );
		$this->assertNotNull( $stored_model );
		$this->assertSame( 'browser', $stored_model->observedVia );
		$this->assertSame( 'live', $stored_model->renderMode );
	}

	public function test_unpublished_post_observation_tells_editor_to_publish_first(): void {
		$draft_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Draft page',
				'post_content' => '<p>Draft body.</p>',
			)
		);
		$token    = ObserveToken::issue( $draft_id, $this->adminId );

		$request = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $draft_id . '/observation' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'token'         => $token,
					'html'          => '<html><body>Not found</body></html>',
					'status'        => 404,
					'robots_header' => '',
					'final_url'     => (string) get_permalink( $draft_id ),
				)
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'seostudio_not_published', $data['code'] );
		$this->assertSame( 'Publish first.', $data['message'] );
	}

	public function test_challenge_page_observation_is_rejected_without_echoing_html(): void {
		$post_id   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$token     = ObserveToken::issue( $post_id, $this->adminId );
		$challenge = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/siteground-protection.html' );

		$request = new WP_REST_Request( 'POST', '/seostudio/v1/posts/' . $post_id . '/observation' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'token'         => $token,
					'html'          => $challenge,
					'status'        => 202,
					'robots_header' => '',
					'final_url'     => (string) get_permalink( $post_id ),
				)
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'seostudio_fetch_blocked', $data['code'] );
		$this->assertSame( 'protection_page', $data['data']['reason'] );
		$this->assertStringNotContainsString( 'sgcaptcha', (string) $data['message'] );
	}

	public function test_fetch_live_stops_after_three_consecutive_protection_page_failures(): void {
		$home = static fn (): string => 'https://example.test';
		add_filter( 'pre_option_home', $home );
		add_filter( 'pre_option_siteurl', $home );

		$ids = array();
		for ( $i = 0; $i < 5; ++$i ) {
			$ids[] = self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Protected post ' . $i,
				)
			);
		}

		$attempts  = 0;
		$challenge = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/siteground-protection.html' );
		$fetcher   = new LoopbackFetcher(
			policy: new FetchPolicy( static fn (): array => array( '93.184.216.34' ) ),
			transport: static function () use ( &$attempts, $challenge ): array {
				++$attempts;
				return array(
					'code'         => 202,
					'location'     => '',
					'body'         => $challenge,
					'content_type' => 'text/html',
				);
			}
		);

		try {
			( new FetchLive( $fetcher ) )->handle( $ids, true );

			$this->assertSame( 3, $attempts );
			$this->assertSame( FetchLive::BROWSER_CHECK_MESSAGE, FetchLive::notice() );
			$pages = new PagesRepository();
			$this->assertNotNull( $pages->findByObject( 'post', $ids[0] ) );
			$this->assertNotNull( $pages->findByObject( 'post', $ids[2] ) );
			$this->assertNull( $pages->findByObject( 'post', $ids[3] ) );
			$this->assertNull( $pages->findByObject( 'post', $ids[4] ) );
		} finally {
			remove_filter( 'pre_option_home', $home );
			remove_filter( 'pre_option_siteurl', $home );
		}
	}
}
