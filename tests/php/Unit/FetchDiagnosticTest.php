<?php
/**
 * Published-page fetch refusals keep a status and a stable reason.
 *
 * @package SEOStudio
 */

declare(strict_types=1);

namespace SEOStudio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOStudio\Content\Extractor;
use SEOStudio\Content\FetchBlockedException;
use SEOStudio\Content\FetchFailure;
use SEOStudio\Content\FetchPolicy;
use SEOStudio\Content\LoopbackFetcher;
use SEOStudio\Content\ProtectionPage;
use SEOStudio\Scoring\OnPage\Scorer;

/**
 * Challenge pages are refused before extraction. Ordinary pages are not.
 */
final class FetchDiagnosticTest extends TestCase {
	public function testHttp202WithAProtectionMarkerIsNamed(): void {
		$exception = $this->refused( 202, (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/siteground-protection.html' ) );

		$this->assertSame( 'protection_page', $exception->reason );
		$this->assertSame( 202, $exception->status );
		$this->assertSame(
			"Couldn't check the published page. Your host returned a protection page (HTTP 202). Password protection or a bot check may be blocking Zoop.",
			$exception->getMessage()
		);
	}

	public function testHttp202WithoutAMarkerKeepsTheStatus(): void {
		$exception = $this->refused( 202, '<html><body><p>Accepted for processing.</p></body></html>' );

		$this->assertSame( 'http_status', $exception->reason );
		$this->assertSame( 202, $exception->status );
		$this->assertSame(
			"Couldn't check the published page. Your host returned HTTP 202, so Zoop couldn't confirm what's on the page.",
			$exception->getMessage()
		);
		$this->assertStringNotContainsString( 'protection page', $exception->getMessage() );
	}

	public function testHttp403IsNotCalledACaptcha(): void {
		$exception = $this->refused( 403, '<html><body><p>Forbidden</p></body></html>' );

		$this->assertSame( 'http_status', $exception->reason );
		$this->assertSame( 403, $exception->status );
		$this->assertSame(
			"Couldn't check the published page. The host refused the request (HTTP 403).",
			$exception->getMessage()
		);
	}

	public function testHttp200ChallengeIsBlockedBeforeExtraction(): void {
		$flag      = new \stdClass();
		$flag->extracted = false;
		$extractor = new class( $flag ) extends Extractor {
			public function __construct( private \stdClass $flag ) {}

			public function extract( string $html, array $context = array() ): \SEOStudio\Content\PageModel {
				$this->flag->extracted = true;
				return parent::extract( $html, $context );
			}
		};
		$exception = $this->refused( 200, (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/siteground-protection.html' ), $extractor );

		$this->assertFalse( $flag->extracted );
		$this->assertSame( 'protection_page', $exception->reason );
		$this->assertSame( 200, $exception->status );
		$this->assertStringContainsString( 'HTTP 200', $exception->getMessage() );
	}

	public function testOrdinaryHtmlIsRead(): void {
		$model = $this->fetched( 200, '<html><head><title>About</title></head><body><main><p>Visible page.</p></main></body></html>' );

		$this->assertStringContainsString( 'Visible page.', $model->bodyText );
		$this->assertSame( 'server', $model->observedVia );
	}

	public function testMissingMainDoesNotBlockThePage(): void {
		$model = $this->fetched( 200, '<html><head><title>About</title></head><body><p>Visible page.</p></body></html>' );

		$this->assertStringContainsString( 'Visible page.', $model->bodyText );
	}

	public function testAPageThatMentionsCaptchaIsNotAChallenge(): void {
		$html = '<html><head><title>Contact</title></head><body><main><p>This form uses a CAPTCHA so spam cannot be submitted.</p></main></body></html>';

		$this->assertFalse( ProtectionPage::isChallenge( $html ) );
		$model = $this->fetched( 200, $html );
		$this->assertStringContainsString( 'CAPTCHA', $model->bodyText );
	}

	public function testAnEmpty200IsNotVerified(): void {
		$exception = $this->refused( 200, '   ' );

		$this->assertSame( 'invalid_response', $exception->reason );
		$this->assertSame( 200, $exception->status );
	}

	public function testANonHtmlContentTypeIsNotVerified(): void {
		$exception = $this->refused( 200, 'not a page', null, 'image/png' );

		$this->assertSame( 'invalid_response', $exception->reason );
	}

	public function testAMissingContentTypeStillReadsHtml(): void {
		$model = $this->fetched( 200, '<html><head><title>About</title></head><body><main><p>Visible page.</p></main></body></html>', '' );

		$this->assertStringContainsString( 'Visible page.', $model->bodyText );
	}

	public function testTransportFailureHasNoStatus(): void {
		$policy    = new FetchPolicy( static fn (): array => array( '93.184.216.34' ) );
		$transport = static fn (): mixed => null;
		try {
			( new LoopbackFetcher( $policy, new Extractor(), $transport ) )->fetch(
				'https://example.test/start',
				array( 'home_url' => 'https://example.test/' )
			);
			$this->fail( 'A transport failure was accepted.' );
		} catch ( FetchBlockedException $exception ) {
			$this->assertSame( 'transport_error', $exception->reason );
			$this->assertNull( $exception->status );
			$this->assertSame(
				"Couldn't reach the published page. Check the site is online and try again.",
				$exception->getMessage()
			);
			$this->assertStringNotContainsString( 'HTTP', $exception->getMessage() );
		}
	}

	public function testSiteDateUsesTheSiteFormatAndSkipsBlankValues(): void {
		$this->assertSame( '', FetchFailure::siteDate( '' ) );
		$this->assertSame( '', FetchFailure::siteDate( '0000-00-00 00:00:00' ) );
		$this->assertSame( '', FetchFailure::siteDate( 'not a date' ) );
		$this->assertSame( 'October 21, 2026', FetchFailure::siteDate( '2026-10-21 12:00:00' ) );

		$GLOBALS['seostudio_date_format'] = 'j F Y';
		try {
			$this->assertSame( '21 October 2026', FetchFailure::siteDate( '2026-10-21 12:00:00' ) );
		} finally {
			unset( $GLOBALS['seostudio_date_format'] );
		}

		$GLOBALS['seostudio_wp_date'] = false;
		try {
			$this->assertSame( '', FetchFailure::siteDate( '2026-10-21 12:00:00' ) );
		} finally {
			unset( $GLOBALS['seostudio_wp_date'] );
		}
	}

	public function testPresentationOmitsReasonCodes(): void {
		$this->assertSame(
			array(
				'retained_notice'    => '',
				'fetch_guidance_url' => '',
			),
			FetchFailure::presentation( array() )
		);

		$GLOBALS['seostudio_date_format'] = 'j F Y';
		try {
			$protection = FetchFailure::presentation(
				array(
					'last_error'           => 'Blocked.',
					'fetch_failure_reason' => 'protection_page',
					'last_fetched_at'      => '2026-10-21 12:00:00',
					'fetch_attempted_at'   => '2026-10-22 15:00:00',
				)
			);
			$fallback = FetchFailure::presentation(
				array(
					'last_error'           => 'Blocked.',
					'fetch_failure_reason' => 'http_status',
					'verified_at'          => '2026-10-21 12:00:00',
					'fetch_attempted_at'   => '2026-10-22 15:00:00',
				)
			);
		} finally {
			unset( $GLOBALS['seostudio_date_format'] );
		}

		$this->assertSame(
			'Last checked successfully on 21 October 2026. The latest check on 22 October 2026 failed, so Zoop is still showing the earlier result.',
			$protection['retained_notice']
		);
		$this->assertSame( FetchFailure::GUIDANCE_URL, $protection['fetch_guidance_url'] );
		$this->assertStringNotContainsString( 'protection_page', $protection['retained_notice'] );
		$this->assertSame( $protection['retained_notice'], $fallback['retained_notice'] );
		$this->assertSame( '', $fallback['fetch_guidance_url'] );
	}

	public function testNormalCloudflarePageWithChallengePlatformScriptIsScored(): void {
		$html = '<!DOCTYPE html><html><head><title>Rank tracker guide for teams</title>'
			. '<script src="/cdn-cgi/challenge-platform/h/b/orchestrate/chl_page/v1"></script></head>'
			. '<body><main><h1>Rank tracker guide</h1>'
			. '<p>Use a rank tracker to follow search positions across your key landing pages.</p></main></body></html>';

		$this->assertFalse( ProtectionPage::isChallenge( $html ) );
		$model = $this->fetched( 200, $html );
		$score = ( new Scorer() )->score( $model, 'rank tracker' );
		$this->assertStringContainsString( 'Use a rank tracker', $model->bodyText );
		$this->assertGreaterThan( 0, $score->earned );
	}

	public function testNormalCloudflarePageWithoutMainAndWithRealCopyIsNotBlocked(): void {
		$copy = str_repeat( 'Helpful published content for visitors reading this article. ', 8 );
		$html = '<!DOCTYPE html><html><head><title>Service overview</title>'
			. '<script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"></script></head>'
			. '<body><div class="content"><h1>Service overview</h1><p>' . $copy . '</p></div></body></html>';

		$this->assertFalse( ProtectionPage::isChallenge( $html ) );
		$model = $this->fetched( 200, $html );
		$this->assertStringContainsString( 'Helpful published content', $model->bodyText );
	}

	public function testRealCloudflareInterstitialsAndSiteGroundMarkersAreDetected(): void {
		$just_a_moment = '<!DOCTYPE html><html><head><title>Just a moment...</title></head>'
			. '<body><div id="challenge-running">Checking your browser.</div>'
			. '<script src="/cdn-cgi/challenge-platform/h/b/orchestrate/chl_page/v1"></script></body></html>';
		$this->assertTrue( ProtectionPage::isChallenge( $just_a_moment ) );
		$blocked = $this->refused( 403, $just_a_moment );
		$this->assertSame( 'protection_page', $blocked->reason );
		$this->assertSame( 403, $blocked->status );

		$title_interstitial = '<!DOCTYPE html><html><head><title>Attention Required!</title></head>'
			. '<body><main><div class="cf-challenge">Sorry, you have been blocked.</div></main></body></html>';
		$this->assertTrue( ProtectionPage::isChallenge( $title_interstitial ) );

		$thin_interstitial = '<!DOCTYPE html><html><head><title>Verify you are human</title></head>'
			. '<body><div class="cf-challenge">Enable JavaScript and cookies to continue.</div>'
			. '<script src="/cdn-cgi/challenge-platform/h/b/orchestrate/chl_page/v1"></script></body></html>';
		$this->assertTrue( ProtectionPage::isChallenge( $thin_interstitial ) );
		$this->assertSame( 'protection_page', $this->refused( 200, $thin_interstitial )->reason );

		$this->assertTrue( ProtectionPage::isChallenge( '<html><body><div id="cf-browser-verification">Checking</div></body></html>' ) );
		$this->assertTrue( ProtectionPage::isChallenge( '<html><head><title>Attention Required! | Cloudflare</title></head><body>Blocked</body></html>' ) );
		$this->assertTrue( ProtectionPage::isChallenge( '<html><head><title>Just a moment...</title></head><body>Performance &amp; security by Cloudflare</body></html>' ) );
		$this->assertTrue( ProtectionPage::isChallenge( '<html><body><script src="/.well-known/sgcaptcha/"></script></body></html>' ) );
		$this->assertTrue( ProtectionPage::isChallenge( '<html><body><div class="sg-captcha">Verify</div></body></html>' ) );
		$this->assertTrue( ProtectionPage::isChallenge( '<html><body>sgcaptcha</body></html>' ) );
	}

	public function testPresentationFallsBackToLastRenderedAtForLiveModeOnly(): void {
		$GLOBALS['seostudio_date_format'] = 'j F Y';
		try {
			$manual_live = FetchFailure::presentation(
				array(
					'last_error'           => 'Blocked.',
					'fetch_failure_reason' => 'protection_page',
					'render_mode'          => 'live',
					'last_fetched_at'      => '',
					'verified_at'          => '',
					'last_rendered_at'     => '2026-10-19 10:00:00',
					'fetch_attempted_at'   => '2026-10-22 15:00:00',
				)
			);
			$content_only = FetchFailure::presentation(
				array(
					'last_error'           => 'Blocked.',
					'fetch_failure_reason' => 'protection_page',
					'render_mode'          => 'content',
					'last_fetched_at'      => '',
					'verified_at'          => '',
					'last_rendered_at'     => '2026-10-19 10:00:00',
					'fetch_attempted_at'   => '2026-10-22 15:00:00',
				)
			);
		} finally {
			unset( $GLOBALS['seostudio_date_format'] );
		}

		$this->assertSame(
			'Last checked successfully on 19 October 2026. The latest check on 22 October 2026 failed, so Zoop is still showing the earlier result.',
			$manual_live['retained_notice']
		);
		$this->assertSame( '', $content_only['retained_notice'] );
	}

	public function testRetainedNoticeUsesTheApprovedSentence(): void {
		$this->assertSame(
			'Last checked successfully on 21 October 2026. The latest check on 22 October 2026 failed, so Zoop is still showing the earlier result.',
			FetchFailure::retainedNotice( '21 October 2026', '22 October 2026' )
		);
		$this->assertSame( '', FetchFailure::retainedNotice( '', '22 October 2026' ) );
		$this->assertSame( '', FetchFailure::retainedNotice( '21 October 2026', '' ) );
	}

	private function refused( int $code, string $body, ?Extractor $extractor = null, string $type = 'text/html' ): FetchBlockedException {
		try {
			$this->fetched( $code, $body, $type, $extractor );
		} catch ( FetchBlockedException $exception ) {
			return $exception;
		}
		$this->fail( 'The response was accepted.' );
	}

	private function fetched( int $code, string $body, string $type = 'text/html', ?Extractor $extractor = null ): \SEOStudio\Content\PageModel {
		$policy    = new FetchPolicy( static fn (): array => array( '93.184.216.34' ) );
		$transport = static fn (): array => array(
			'code'         => $code,
			'location'     => '',
			'body'         => $body,
			'content_type' => $type,
		);

		return ( new LoopbackFetcher( $policy, $extractor ?? new Extractor(), $transport ) )->fetch(
			'https://example.test/start',
			array( 'home_url' => 'https://example.test/' )
		);
	}
}
