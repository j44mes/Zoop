<?php
/**
 * WP-CLI commands.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Cli;

use SEOStudio\Content\Renderer;
use SEOStudio\Core\Upgrader;
use SEOStudio\Jobs\AuditBatch;
use SEOStudio\Storage\AuditRunsRepository;
use SEOStudio\Scoring\OnPage\AssessmentResult;
use SEOStudio\Scoring\OnPage\Scorer;
use SEOStudio\Storage\KeyphrasesIndex;
use SEOStudio\Storage\PagesRepository;
use SEOStudio\Storage\ScoresRepository;

/**
 * `wp seostudio analyse`, `detect`, and `openapi`.
 */
final class Commands {
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command( 'seostudio analyse', array( self::class, 'analyse' ) );
		\WP_CLI::add_command( 'seostudio audit', array( self::class, 'audit' ) );
		\WP_CLI::add_command( 'seostudio detect', array( self::class, 'detect' ) );
		\WP_CLI::add_command( 'seostudio openapi', array( self::class, 'openapi' ) );
	}

	/**
	 * Score one post and print the breakdown.
	 *
	 * @param string[] $args
	 */
	public static function analyse( array $args ): void {
		$post_id   = isset( $args[0] ) ? (int) $args[0] : 0;
		$keyphrase = isset( $args[1] ) ? (string) $args[1] : (string) get_post_meta( $post_id, '_seostudio_focus_keyphrase', true );
		if ( $post_id <= 0 || '' === $keyphrase ) {
			\WP_CLI::error( 'Usage: wp seostudio analyse <post_id> <keyphrase>' );
		}

		Upgrader::maybeUpgrade();
		$pages    = new PagesRepository();
		$rendered = ( new Renderer() )->renderPost( $post_id );
		$page_id  = $pages->storeModel( $post_id, $rendered, $rendered->inputHash() );
		$model    = $pages->loadModel( $post_id ) ?? $rendered;
		$score    = ( new Scorer() )->score( $model, $keyphrase );
		( new ScoresRepository() )->insert( $page_id, $keyphrase, $score, SEOSTUDIO_VERSION, $model->inputHash() );
		( new KeyphrasesIndex() )->replacePrimary( $post_id, $keyphrase );
		\WP_CLI::line( sprintf( 'On-page score: %d/%d', $score->earned, $score->denominator ) );
		\WP_CLI::line( sprintf( 'Page id: %d', $page_id ) );
		foreach ( $score->categories as $name => $category ) {
			\WP_CLI::line( sprintf( '%s: %d/%d', $name, $category['earned'], $category['max'] ) );
		}
		foreach ( $score->assessments as $result ) {
			if ( ! $result instanceof AssessmentResult ) {
				continue;
			}
			\WP_CLI::line( sprintf( '- %s: %d/%d %s', $result->id, $result->earned, $result->max, $result->status ) );
		}
		\WP_CLI::success( 'Analysis complete.' );
	}

	public static function audit(): void {
		Upgrader::maybeUpgrade();
		$run_id = ( new AuditBatch() )->start();
		$row    = ( new AuditRunsRepository() )->find( $run_id );
		$status = is_array( $row ) ? (string) $row['status'] : 'queued';
		\WP_CLI::success( sprintf( 'Audit %d is %s.', $run_id, $status ) );
	}

	public static function detect(): void {
		$plugins = array(
			'yoast'     => defined( 'WPSEO_VERSION' ) ? (string) WPSEO_VERSION : '',
			'rank_math' => defined( 'RANK_MATH_VERSION' ) ? (string) RANK_MATH_VERSION : '',
			'seopress'  => defined( 'SEOPRESS_VERSION' ) ? (string) SEOPRESS_VERSION : '',
			'aioseo'    => defined( 'AIOSEO_VERSION' ) ? (string) AIOSEO_VERSION : '',
			'tsf'       => defined( 'THE_SEO_FRAMEWORK_VERSION' ) ? (string) THE_SEO_FRAMEWORK_VERSION : '',
		);

		foreach ( $plugins as $slug => $version ) {
			\WP_CLI::line( $slug . ': ' . ( '' === $version ? 'inactive' : $version ) );
		}
	}

	/**
	 * Routes the OpenAPI document and `wp seostudio openapi` both describe.
	 *
	 * @return string[]
	 */
	public static function routeCatalogue(): array {
		return array(
			'GET /seostudio/v1/pages',
			'GET /seostudio/v1/pages/{page_id}',
			'POST /seostudio/v1/pages/{page_id}/analyse',
			'POST /seostudio/v1/pages/{page_id}/content-scores',
			'POST /seostudio/v1/analyse/{object_type}/{object_id}',
			'GET /seostudio/v1/posts/{post_id}/appearance',
			'PUT /seostudio/v1/posts/{post_id}/appearance',
			'POST /seostudio/v1/posts/{post_id}/appearance/apply',
			'POST /seostudio/v1/posts/{post_id}/appearance/restore',
			'GET /seostudio/v1/posts/{post_id}/seo',
			'PUT /seostudio/v1/posts/{post_id}/seo',
			'POST /seostudio/v1/posts/{post_id}/model',
			'POST /seostudio/v1/posts/{post_id}/observe-token',
			'POST /seostudio/v1/posts/{post_id}/observation',
			'GET /seostudio/v1/posts/{post_id}/topic',
			'PUT /seostudio/v1/posts/{post_id}/topic',
			'GET /seostudio/v1/keyphrases/usage',
			'GET /seostudio/v1/architecture',
			'POST /seostudio/v1/architecture/aliases',
			'GET /seostudio/v1/overlap',
			'GET /seostudio/v1/search-console',
			'POST /seostudio/v1/search-console',
			'GET /seostudio/v1/recommendations',
			'GET /seostudio/v1/capabilities',
			'POST /seostudio/v1/notices/ruleset-retirement/dismiss',
			'POST /seostudio/v1/notices/legacy-scores/dismiss',
			'POST /seostudio/v1/audits',
			'GET /seostudio/v1/audits/{run_id}',
			'DELETE /seostudio/v1/audits/{run_id}',
			'GET /seostudio/v1/settings',
			'PUT /seostudio/v1/settings',
			'GET /seostudio/v1/detect',
			'POST /seostudio/v1/migrations/preview',
			'POST /seostudio/v1/migrations',
			'GET /seostudio/v1/export',
			'POST /seostudio/v1/import',
		);
	}

	public static function openapi(): void {
		\WP_CLI::line( (string) wp_json_encode( self::routeCatalogue(), JSON_PRETTY_PRINT ) );
	}
}
