<?php
/**
 * Page model serialisation tests.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOStudio\Content\PageModel;

/**
 * JSON encoding must keep every field. The database round trip is an integration test.
 */
final class PageModelRoundTripTest extends TestCase {
	public function testArrayRoundTripIsDeeplyEqual(): void {
		$model = PageModel::fromArray( $this->payload() );
		$again = PageModel::fromArray( json_decode( (string) json_encode( $model->toArray() ), true ) );
		$this->assertSame( $model->toArray(), $again->toArray() );
	}

	public function testAContentModelKeepsEarlierCodeMeasurements(): void {
		$live    = PageModel::fromArray( $this->payload() );
		$content = PageModel::fromArray(
			array_merge(
				$this->payload(),
				array(
					'body_text'          => 'Fresh content.',
					'has_external_css'   => null,
					'html_bytes'         => null,
					'visible_text_bytes' => null,
					'render_mode'        => 'content',
				)
			)
		);

		$kept = $content->retainCodeMeasurements( $live );
		$this->assertSame( 'Fresh content.', $kept->bodyText );
		$this->assertTrue( $kept->hasExternalCss );
		$this->assertSame( 1200, $kept->htmlBytes );
		$this->assertSame( 40, $kept->visibleTextBytes );
		$this->assertSame( 'content', $kept->renderMode );
		$this->assertSame( $live, $live->retainCodeMeasurements( $content ) );
		$this->assertSame( $content->toArray(), $content->retainCodeMeasurements( null )->toArray() );
	}

	public function testObservedViaRoundTripsAndNormalisesValues(): void {
		foreach ( array( 'server', 'browser', '' ) as $via ) {
			$model = PageModel::fromArray( array_merge( $this->payload(), array( 'observed_via' => $via ) ) );
			$this->assertSame( $via, $model->observedVia );
			$this->assertSame( $via, $model->toArray()['observed_via'] );
			$again = PageModel::fromArray( json_decode( (string) json_encode( $model->toArray() ), true ) );
			$this->assertSame( $via, $again->observedVia );
			$this->assertSame( $model->toArray(), $again->toArray() );
		}

		$unknown = PageModel::fromArray( array_merge( $this->payload(), array( 'observed_via' => 'proxy' ) ) );
		$this->assertSame( '', $unknown->observedVia );

		$server  = PageModel::fromArray( array_merge( $this->payload(), array( 'observed_via' => 'server' ) ) );
		$browser = PageModel::fromArray( array_merge( $this->payload(), array( 'observed_via' => 'browser' ) ) );
		$this->assertSame( $server->inputHash(), $browser->inputHash() );

		$constructed = new PageModel( url: 'https://example.test/page', observedVia: 'browser' );
		$this->assertSame( 'browser', $constructed->observedVia );
		$this->assertSame( 'browser', $constructed->toArray()['observed_via'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		return array(
			'url'                   => 'https://example.test/rank-tracker',
			'slug'                  => 'rank-tracker',
			'title_tag'             => 'Rank tracker',
			'meta_description'      => 'Track rankings.',
			'canonical'             => 'https://example.test/rank-tracker',
			'robots'                => 'index, follow',
			'h1'                    => array( 'Rank tracker' ),
			'headings'              => array(
				array(
					'level' => 2,
					'text'  => 'Method',
					'order' => 1,
				),
			),
			'body_text'             => 'A full paragraph about rankings.',
			'word_count'            => 5,
			'paragraphs'            => array( 'A full paragraph about rankings.' ),
			'sentences'             => array( 'A full paragraph about rankings.' ),
			'links'                 => array(
				array(
					'href'     => 'https://example.test/other',
					'anchor'   => 'Other',
					'internal' => true,
					'nofollow' => false,
				),
			),
			'images'                => array(
				array(
					'src'     => 'https://example.test/chart.png',
					'alt'     => 'Chart',
					'in_body' => true,
				),
			),
			'has_external_css'      => true,
			'html_bytes'            => 1200,
			'visible_text_bytes'    => 40,
			'is_https'              => true,
			'lang'                  => 'en',
			'render_mode'           => 'live',
			'content_selector_used' => 'main',
			'rendered_at'           => '2026-10-17T00:00:00+00:00',
			'page_type'             => 'post',
			'observed_via'          => 'browser',
		);
	}
}
