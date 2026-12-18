<?php
/**
 * REST routes for browser-initiated published-page observation.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Rest;

use SEOStudio\Content\FetchBlockedException;
use SEOStudio\Content\FetchFailure;
use SEOStudio\Content\PageModel;
use SEOStudio\Core\Capabilities;
use SEOStudio\Observation\ObservationIngest;
use SEOStudio\Observation\ObserveToken;
use SEOStudio\Scoring\OnPage\Scorer;
use SEOStudio\Storage\PagesRepository;
use SEOStudio\Storage\ScoresRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Issues single-use observation tokens and ingests browser-fetched HTML.
 */
final class ObservationController {
	public function __construct(
		private readonly ObservationIngest $ingest = new ObservationIngest(),
		private readonly PagesRepository $pages = new PagesRepository(),
		private readonly ScoresRepository $scores = new ScoresRepository(),
		private readonly Scorer $scorer = new Scorer(),
		private readonly PageRecord $records = new PageRecord()
	) {}

	public function register(): void {
		register_rest_route(
			'seostudio/v1',
			'/posts/(?P<post_id>\d+)/observe-token',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'issueToken' ),
					'permission_callback' => array( $this, 'canEdit' ),
				),
			)
		);

		register_rest_route(
			'seostudio/v1',
			'/posts/(?P<post_id>\d+)/observation',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'recordObservation' ),
					'permission_callback' => array( $this, 'canEdit' ),
					'args'                => $this->observationArgs(),
				),
			)
		);
	}

	public function canEdit( WP_REST_Request $request ): bool {
		return Capabilities::canEditPost( (int) $request['post_id'] );
	}

	/**
	 * Issue a short-lived, single-use observation token and return the target URL.
	 */
	public function issueToken( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = get_post( (int) $request['post_id'] );
		if ( ! $post instanceof \WP_Post ) {
			return Responses::error( 'seostudio_not_found', __( 'That post does not exist.', 'seo-studio' ), 404 );
		}

		$user_id = get_current_user_id();
		$token   = ObserveToken::issue( $post->ID, $user_id );
		$link    = get_permalink( $post );
		$url     = is_string( $link ) && '' !== $link
			? add_query_arg( ObserveToken::QUERY_ARG, $token, $link )
			: '';

		return Responses::json(
			array(
				'url'        => $url,
				'token'      => $token,
				'expires_in' => ObserveToken::TTL,
			)
		);
	}

	/**
	 * Validate the single-use token and submitted HTML, then store and score the live model.
	 */
	public function recordObservation( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = get_post( (int) $request['post_id'] );
		if ( ! $post instanceof \WP_Post ) {
			return Responses::error( 'seostudio_not_found', __( 'That post does not exist.', 'seo-studio' ), 404 );
		}

		$token = (string) ( $request->get_param( 'token' ) ?? '' );
		if ( ! ObserveToken::consume( $token, $post->ID, get_current_user_id() ) ) {
			return Responses::error(
				'seostudio_forbidden',
				__( 'The observation token is invalid, expired, or has already been used.', 'seo-studio' ),
				403
			);
		}

		$keyphrases = $this->keyphrases( $post->ID, $request );
		if ( $keyphrases instanceof WP_Error ) {
			return $keyphrases;
		}

		$html          = (string) ( $request->get_param( 'html' ) ?? '' );
		$status        = (int) ( $request->get_param( 'status' ) ?? 0 );
		$robots_header = (string) ( $request->get_param( 'robots_header' ) ?? '' );
		$final_url     = (string) ( $request->get_param( 'final_url' ) ?? '' );

		try {
			$model = $this->ingest->ingest( $post->ID, $html, $status, $robots_header, $final_url );
		} catch ( FetchBlockedException $exception ) {
			if ( 'not_published' === $exception->reason ) {
				return Responses::error( 'seostudio_not_published', __( 'Publish first.', 'seo-studio' ), 400, '', 'not_published', 404 );
			}

			$message = $this->pages->recordFetchFailure( $post->ID, $exception );
			$row     = $this->pages->findByObject( 'post', $post->ID );
			$copy    = FetchFailure::presentation( is_array( $row ) ? $row : array() );
			$code    = 'response_too_large' === $exception->reason ? 'seostudio_fetch_failed' : 'seostudio_fetch_blocked';
			return Responses::error( $code, $message, 400, '', $exception->reason, $exception->status, $copy['fetch_guidance_url'], $copy['retained_notice'] );
		}

		$model   = $this->pages->mergeMeasurements( $post->ID, $model );
		$page_id = $this->pages->storeModel( $post->ID, $model, $model->inputHash() );
		$this->pages->markFetched( $page_id );
		$stored = $this->pages->loadModel( $post->ID );
		if ( $stored instanceof PageModel ) {
			$model = $stored;
		}

		foreach ( $keyphrases as $keyphrase ) {
			$this->scores->insert( $page_id, $keyphrase, $this->scorer->score( $model, $keyphrase ), SEOSTUDIO_VERSION, $model->inputHash() );
		}

		$record = $this->records->full( $page_id );
		return Responses::json( is_array( $record ) ? $record : array() );
	}

	/**
	 * Body arguments for the observation ingest route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function observationArgs(): array {
		return array(
			'token'         => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'html'          => array(
				'type' => 'string',
			),
			'status'        => array(
				'type' => 'integer',
			),
			'robots_header' => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'final_url'     => array(
				'type'    => 'string',
				'default' => '',
			),
			'keyphrase'     => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => static function ( mixed $value ): bool {
					return ! is_string( $value ) || mb_strlen( $value ) <= 255;
				},
			),
			'keyphrases'    => array(
				'type'  => 'array',
				'items' => array(
					'type' => 'string',
				),
			),
		);
	}

	/**
	 * Optional keyphrases from the request, falling back to the saved focus keyphrase.
	 *
	 * @return string[]|WP_Error
	 */
	private function keyphrases( int $postId, WP_REST_Request $request ): array|WP_Error {
		$many = $request->get_param( 'keyphrases' );
		if ( is_array( $many ) && array() !== $many ) {
			$list = array();
			foreach ( $many as $keyphrase ) {
				if ( ! is_string( $keyphrase ) || '' === trim( $keyphrase ) || mb_strlen( $keyphrase ) > 255 ) {
					return Responses::error( 'seostudio_validation', __( 'A keyphrase is not valid.', 'seo-studio' ), 400, 'keyphrases' );
				}
				$list[] = $keyphrase;
			}
			return $list;
		}

		$single = $request->get_param( 'keyphrase' );
		if ( is_string( $single ) && '' !== trim( $single ) ) {
			return array( $single );
		}

		$stored = get_post_meta( $postId, '_seostudio_focus_keyphrase', true );
		if ( is_string( $stored ) && '' !== trim( $stored ) ) {
			return array( $stored );
		}

		return array();
	}
}
