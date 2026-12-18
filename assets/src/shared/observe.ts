import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { analysePost, type PageRecord } from './api';

export interface ObserveTokenResponse {
	url: string;
	token?: string;
	expires_in: number;
}

export interface ObserveOptions {
	keyphrase?: string;
	keyphrases?: string[];
	signal?: AbortSignal;
}

interface ApiErrorShape {
	code?: unknown;
	message?: unknown;
	data?: {
		reason?: unknown;
		status?: unknown;
	};
}

function errorCode( error: unknown ): string {
	if ( ! error || typeof error !== 'object' || ! ( 'code' in error ) ) {
		return '';
	}
	return String( ( error as ApiErrorShape ).code ?? '' );
}

function errorReason( error: unknown ): string {
	if ( ! error || typeof error !== 'object' || ! ( 'data' in error ) ) {
		return '';
	}
	const data = ( error as ApiErrorShape ).data;
	if ( ! data || typeof data !== 'object' || ! ( 'reason' in data ) ) {
		return '';
	}
	return String( data.reason ?? '' );
}

/**
 * Errors that must be shown directly without falling back to the server fetch route.
 *
 * @param error Thrown observation error.
 */
export function isNonFallbackError( error: unknown ): boolean {
	const code = errorCode( error );
	return (
		code === 'seostudio_not_published' ||
		code === 'seostudio_validation' ||
		code === 'seostudio_forbidden' ||
		code === 'seostudio_not_found'
	);
}

/**
 * Observe a published page from the editor's browser without a server-to-self request.
 *
 * @param postId  WordPress post ID.
 * @param options Optional keyphrase overrides and abort signal.
 */
export async function observePage(
	postId: number,
	options: ObserveOptions = {}
): Promise< PageRecord > {
	const issued = await apiFetch< ObserveTokenResponse >( {
		path: `/seostudio/v1/posts/${ postId }/observe-token`,
		method: 'POST',
	} );

	if ( ! issued?.url ) {
		throw {
			code: 'seostudio_fetch_blocked',
			message: __(
				"Couldn't check the published page. The page URL could not be resolved.",
				'seo-studio'
			),
			data: { reason: 'invalid_response', status: 400 },
		};
	}

	const baseOrigin =
		typeof window !== 'undefined' && window.location?.href
			? window.location.href
			: 'http://localhost';
	const targetUrl = new URL( issued.url, baseOrigin );
	const token =
		issued.token || targetUrl.searchParams.get( 'seostudio_observe' ) || '';

	if ( ! token ) {
		throw {
			code: 'seostudio_fetch_blocked',
			message: __(
				"Couldn't check the published page. The observation token was missing.",
				'seo-studio'
			),
			data: { reason: 'invalid_response', status: 400 },
		};
	}

	const response = await fetch( targetUrl.toString(), {
		method: 'GET',
		credentials: 'include',
		cache: 'no-store',
		// Follow same-origin redirects (a missing trailing slash, a renamed
		// slug) and check where they end. A redirect to another origin, such as
		// http to https or www to the bare host, cannot be read here and is
		// refused below or by the browser; checkPublishedPage then falls back.
		redirect: 'follow',
		signal: options.signal,
	} );

	if (
		response.type === 'opaqueredirect' ||
		( response.status >= 300 && response.status < 400 )
	) {
		throw {
			code: 'seostudio_fetch_blocked',
			message: __(
				"Couldn't check the published page. The page redirected before Zoop could read it.",
				'seo-studio'
			),
			data: { reason: 'unsafe_target', status: 400 },
		};
	}

	const rawFinal = response.url || targetUrl.toString();
	const parsedFinal = new URL( rawFinal, baseOrigin );
	if ( parsedFinal.origin !== targetUrl.origin ) {
		throw {
			code: 'seostudio_fetch_blocked',
			message: __(
				"Couldn't check the published page. Zoop refused the address because it is not a safe target on this site.",
				'seo-studio'
			),
			data: { reason: 'unsafe_target', status: 400 },
		};
	}

	// A redirect that drops the observation token would render the page for
	// the signed-in editor instead of a visitor, so that result is refused.
	if (
		response.redirected &&
		parsedFinal.searchParams.get( 'seostudio_observe' ) !== token
	) {
		throw {
			code: 'seostudio_fetch_blocked',
			message: __(
				"Couldn't check the published page. The page redirected and lost Zoop's one-time check pass, so it could not be read as a visitor sees it.",
				'seo-studio'
			),
			data: { reason: 'unsafe_target', status: 400 },
		};
	}

	parsedFinal.searchParams.delete( 'seostudio_observe' );
	const finalUrl = parsedFinal.toString();
	const html = await response.text();
	const robotsHeader = response.headers?.get?.( 'x-robots-tag' ) || '';

	const payload: Record< string, unknown > = {
		token,
		html,
		status: response.status,
		robots_header: robotsHeader,
		final_url: finalUrl,
	};
	if ( options.keyphrase ) {
		payload.keyphrase = options.keyphrase;
	}
	if ( options.keyphrases && options.keyphrases.length > 0 ) {
		payload.keyphrases = options.keyphrases;
	}

	return apiFetch< PageRecord >( {
		path: `/seostudio/v1/posts/${ postId }/observation`,
		method: 'POST',
		data: payload,
	} );
}

/**
 * Run browser observation first; on failure fall back to the server mode=live route.
 *
 * @param postId  WordPress post ID.
 * @param options Optional keyphrase overrides and abort signal.
 */
export async function checkPublishedPage(
	postId: number,
	options: ObserveOptions = {}
): Promise< PageRecord > {
	try {
		return await observePage( postId, options );
	} catch ( browserError ) {
		if ( isNonFallbackError( browserError ) ) {
			throw browserError;
		}
		try {
			return await analysePost( postId, {
				mode: 'live',
				...( options.keyphrase
					? { keyphrase: options.keyphrase }
					: {} ),
			} );
		} catch ( serverError ) {
			const serverReason = errorReason( serverError );
			const browserReason = errorReason( browserError );
			if (
				serverReason === 'unsafe_target' &&
				browserReason &&
				browserReason !== 'unsafe_target'
			) {
				throw browserError;
			}
			throw serverError;
		}
	}
}
