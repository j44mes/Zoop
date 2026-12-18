jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text: string ) => text,
	} ),
	{ virtual: true }
);

import apiFetch from '@wordpress/api-fetch';
import {
	checkPublishedPage,
	observePage,
} from '../../assets/src/shared/observe';

const mockedApiFetch = apiFetch as unknown as jest.Mock;

describe( 'browser observation client', () => {
	const originalFetch = global.fetch;

	beforeEach( () => {
		mockedApiFetch.mockReset();
		global.fetch = jest.fn();
	} );

	afterAll( () => {
		global.fetch = originalFetch;
	} );

	it( 'mints a token, fetches with credentials include and cache no-store, and posts back clean final_url', async () => {
		const token =
			'12.1.9999999999.' + 'a'.repeat( 32 ) + '.' + 'b'.repeat( 64 );
		const targetUrl = `http://localhost:8888/sample/?seostudio_observe=${ token }`;
		const expectedRecord = {
			page_id: 7,
			render_mode: 'live',
			page_model: { render_mode: 'live', observed_via: 'browser' },
			scores: [],
		};

		mockedApiFetch
			.mockResolvedValueOnce( {
				url: targetUrl,
				token,
				expires_in: 120,
			} )
			.mockResolvedValueOnce( expectedRecord );

		( global.fetch as jest.Mock ).mockResolvedValueOnce( {
			type: 'basic',
			status: 200,
			url: targetUrl,
			headers: {
				get: ( name: string ) =>
					name.toLowerCase() === 'x-robots-tag'
						? 'index, follow'
						: null,
			},
			text: async () => '<html><body><main>Hello</main></body></html>',
		} );

		const record = await observePage( 12, { keyphrase: 'rank tracker' } );

		expect( record ).toEqual( expectedRecord );
		expect( global.fetch ).toHaveBeenCalledWith( targetUrl, {
			method: 'GET',
			credentials: 'include',
			cache: 'no-store',
			redirect: 'follow',
			signal: undefined,
		} );
		expect( mockedApiFetch ).toHaveBeenNthCalledWith( 1, {
			path: '/seostudio/v1/posts/12/observe-token',
			method: 'POST',
		} );
		expect( mockedApiFetch ).toHaveBeenNthCalledWith( 2, {
			path: '/seostudio/v1/posts/12/observation',
			method: 'POST',
			data: {
				token,
				html: '<html><body><main>Hello</main></body></html>',
				status: 200,
				robots_header: 'index, follow',
				final_url: 'http://localhost:8888/sample/',
				keyphrase: 'rank tracker',
			},
		} );
	} );

	it( 'follows a same-origin redirect that keeps the token and posts the clean final_url', async () => {
		const token =
			'12.1.9999999999.' + 'a'.repeat( 32 ) + '.' + 'b'.repeat( 64 );
		const expectedRecord = { page_id: 7, render_mode: 'live', scores: [] };
		mockedApiFetch
			.mockResolvedValueOnce( {
				url: `http://localhost:8888/sample?seostudio_observe=${ token }`,
				token,
				expires_in: 120,
			} )
			.mockResolvedValueOnce( expectedRecord );
		( global.fetch as jest.Mock ).mockResolvedValueOnce( {
			type: 'basic',
			status: 200,
			redirected: true,
			url: `http://localhost:8888/sample/?seostudio_observe=${ token }`,
			headers: { get: () => null },
			text: async () => '<html><body><main>Hello</main></body></html>',
		} );

		const record = await observePage( 12 );

		expect( record ).toEqual( expectedRecord );
		expect( mockedApiFetch ).toHaveBeenNthCalledWith( 2, {
			path: '/seostudio/v1/posts/12/observation',
			method: 'POST',
			data: expect.objectContaining( {
				final_url: 'http://localhost:8888/sample/',
				status: 200,
			} ),
		} );
	} );

	it( 'refuses a same-origin redirect that drops the token', async () => {
		const token =
			'12.1.9999999999.' + 'a'.repeat( 32 ) + '.' + 'b'.repeat( 64 );
		mockedApiFetch.mockResolvedValueOnce( {
			url: `http://localhost:8888/sample?seostudio_observe=${ token }`,
			token,
			expires_in: 120,
		} );
		( global.fetch as jest.Mock ).mockResolvedValueOnce( {
			type: 'basic',
			status: 200,
			redirected: true,
			url: 'http://localhost:8888/sample/',
			headers: { get: () => null },
			text: async () =>
				'<html><body><main>Signed in view</main></body></html>',
		} );

		await expect( observePage( 12 ) ).rejects.toMatchObject( {
			code: 'seostudio_fetch_blocked',
			data: { reason: 'unsafe_target' },
		} );
		expect( mockedApiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'refuses a redirect that ends on another origin', async () => {
		const token =
			'12.1.9999999999.' + 'a'.repeat( 32 ) + '.' + 'b'.repeat( 64 );
		mockedApiFetch.mockResolvedValueOnce( {
			url: `http://localhost:8888/sample/?seostudio_observe=${ token }`,
			token,
			expires_in: 120,
		} );
		( global.fetch as jest.Mock ).mockResolvedValueOnce( {
			type: 'basic',
			status: 200,
			redirected: true,
			url: `https://elsewhere.example/sample/?seostudio_observe=${ token }`,
			headers: { get: () => null },
			text: async () =>
				'<html><body><main>Other site</main></body></html>',
		} );

		await expect( observePage( 12 ) ).rejects.toMatchObject( {
			code: 'seostudio_fetch_blocked',
			data: { reason: 'unsafe_target' },
		} );
		expect( mockedApiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'rejects an opaqueredirect response', async () => {
		const token =
			'12.1.9999999999.' + 'a'.repeat( 32 ) + '.' + 'b'.repeat( 64 );
		mockedApiFetch.mockResolvedValueOnce( {
			url: `http://localhost:8888/sample/?seostudio_observe=${ token }`,
			token,
			expires_in: 120,
		} );
		( global.fetch as jest.Mock ).mockResolvedValueOnce( {
			type: 'opaqueredirect',
			status: 0,
			url: `http://localhost:8888/sample/?seostudio_observe=${ token }`,
			headers: { get: () => null },
			text: async () => '',
		} );

		await expect( observePage( 12 ) ).rejects.toMatchObject( {
			code: 'seostudio_fetch_blocked',
		} );
		expect( mockedApiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'falls back to the server mode=live route when browser observation fails', async () => {
		const serverRecord = {
			page_id: 7,
			render_mode: 'live',
			page_model: { render_mode: 'live', observed_via: 'server' },
			scores: [],
		};
		mockedApiFetch
			.mockRejectedValueOnce( new Error( 'Network error' ) )
			.mockResolvedValueOnce( serverRecord );

		const record = await checkPublishedPage( 12, {
			keyphrase: 'rank tracker',
		} );

		expect( record ).toEqual( serverRecord );
		expect( mockedApiFetch ).toHaveBeenNthCalledWith( 2, {
			path: '/seostudio/v1/analyse/post/12',
			method: 'POST',
			data: { mode: 'live', keyphrase: 'rank tracker' },
		} );
	} );

	it( 'does not fall back to the server route when the post is unpublished', async () => {
		const unpublished = {
			code: 'seostudio_not_published',
			message: 'Publish first.',
			data: { reason: 'not_published', status: 400 },
		};
		const token =
			'12.1.9999999999.' + 'a'.repeat( 32 ) + '.' + 'b'.repeat( 64 );
		mockedApiFetch
			.mockResolvedValueOnce( {
				url: `http://localhost:8888/?p=12&seostudio_observe=${ token }`,
				token,
				expires_in: 120,
			} )
			.mockRejectedValueOnce( unpublished );
		( global.fetch as jest.Mock ).mockResolvedValueOnce( {
			type: 'basic',
			status: 404,
			url: `http://localhost:8888/?p=12&seostudio_observe=${ token }`,
			headers: { get: () => null },
			text: async () => '<html><body>Not found</body></html>',
		} );

		await expect(
			checkPublishedPage( 12, { keyphrase: 'rank tracker' } )
		).rejects.toEqual( unpublished );
		expect( mockedApiFetch ).toHaveBeenCalledTimes( 2 );
	} );
} );
