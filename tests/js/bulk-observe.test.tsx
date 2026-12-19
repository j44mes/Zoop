import { renderToStaticMarkup } from 'react-dom/server';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@wordpress/element',
	() => {
		const React = require( 'react' );
		return { createElement: React.createElement };
	},
	{ virtual: true }
);
jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text: string ) => text,
		sprintf: ( format: string, ...args: Array< string | number > ) => {
			let output = format;
			args.forEach( ( value, index ) => {
				output = output.replace( `%${ index + 1 }$d`, String( value ) );
			} );
			return output;
		},
	} ),
	{ virtual: true }
);

import {
	BulkObserver,
	BulkObserveProgress,
	collectSitePages,
	type BulkObserveTarget,
} from '../../assets/src/dashboard/bulk-observe';
import type { PageList, PageListItem } from '../../assets/src/shared/api';

function listItem( overrides: Partial< PageListItem > ): PageListItem {
	return {
		page_id: 1,
		object_id: 10,
		title: 'About us',
		url: 'https://example.test/about-us/',
		edit_url: 'https://example.test/wp-admin/post.php?post=10&action=edit',
		keyphrase: '',
		onpage: { score: null, denominator: null },
		seo_rating: null,
		readability_rating: null,
		top_issue: '',
		last_rendered_at: null,
		last_error: null,
		...overrides,
	};
}

describe( 'BulkObserver', () => {
	it( 'checks two pages at a time and supports pause and resume', async () => {
		const targets: BulkObserveTarget[] = [
			{ postId: 1, title: 'One' },
			{ postId: 2, title: 'Two' },
			{ postId: 3, title: 'Three' },
			{ postId: 4, title: 'Four' },
		];

		let inFlight = 0;
		let maxInFlight = 0;
		const resolvers: Array< () => void > = [];

		const runner = new BulkObserver( targets, {
			observe: () => {
				inFlight += 1;
				maxInFlight = Math.max( maxInFlight, inFlight );
				return new Promise< void >( ( resolve ) => {
					resolvers.push( () => {
						inFlight -= 1;
						resolve();
					} );
				} );
			},
		} );

		const finished = runner.start();
		await Promise.resolve();

		expect( maxInFlight ).toBe( 2 );
		expect( resolvers ).toHaveLength( 2 );

		runner.pause();
		expect( runner.state().status ).toBe( 'paused' );

		// Complete the first two in-flight items while paused; no new items start yet.
		resolvers.shift()?.();
		resolvers.shift()?.();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( runner.state().processed ).toBe( 2 );
		expect( resolvers ).toHaveLength( 0 );

		runner.resume();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( resolvers ).toHaveLength( 2 );

		resolvers.shift()?.();
		resolvers.shift()?.();

		const finalState = await finished;
		expect( maxInFlight ).toBe( 2 );
		expect( finalState.status ).toBe( 'done' );
		expect( finalState.processed ).toBe( 4 );
		expect( finalState.succeeded ).toBe( 4 );
		expect( finalState.failed ).toBe( 0 );
	} );

	it( 'collects edit_url from the page list and keeps it on recorded failures', async () => {
		const targets = await collectSitePages(
			async (): Promise< PageList > => ( {
				items: [
					listItem( {
						page_id: 1,
						object_id: 10,
						title: 'About us',
						edit_url:
							'https://example.test/wp-admin/post.php?post=10&action=edit',
					} ),
					listItem( {
						page_id: 2,
						object_id: 11,
						title: 'Contact',
						edit_url: '',
					} ),
				],
				total: 2,
				pages: 1,
			} )
		);

		const runner = new BulkObserver( targets, {
			observe: async ( target ) => {
				if ( target.postId === 10 ) {
					throw {
						code: 'seostudio_not_published',
						message: 'Publish first.',
					};
				}
			},
		} );

		const finalState = await runner.start();
		expect( finalState.succeeded ).toBe( 1 );
		expect( finalState.failed ).toBe( 1 );
		expect( finalState.failures ).toEqual( [
			{
				postId: 10,
				title: 'About us',
				message: 'Publish first.',
				editUrl:
					'https://example.test/wp-admin/post.php?post=10&action=edit',
			},
		] );
	} );

	it( 'renders progress with RunProgress and omits the failure list when none failed', () => {
		const html = renderToStaticMarkup(
			<BulkObserveProgress
				state={ {
					status: 'running',
					total: 4,
					processed: 2,
					succeeded: 2,
					failed: 0,
					failures: [],
				} }
			/>
		);

		expect( html ).toContain( 'seostudio-progress' );
		expect( html ).toContain( 'Checking published pages: 2 of 4.' );
		expect( html ).toContain( 'width:50%' );
		expect( html ).not.toContain( 'seostudio-bulk-failures' );
	} );

	it( 'counts successes in the done wording and lists failed pages with editor links', () => {
		const html = renderToStaticMarkup(
			<BulkObserveProgress
				state={ {
					status: 'done',
					total: 26,
					processed: 26,
					succeeded: 23,
					failed: 3,
					failures: [
						{
							postId: 10,
							title: 'About us',
							message: 'Publish first.',
							editUrl:
								'https://example.test/wp-admin/post.php?post=10&action=edit',
						},
						{
							postId: 42,
							title: 'Pricing',
							message:
								"Couldn't check the published page. The host refused the request (HTTP 403).",
						},
					],
				} }
			/>
		);

		expect( html ).toContain(
			'Checked 23 of 26 pages. 3 could not be checked.'
		);
		expect( html ).toContain(
			'<a href="https://example.test/wp-admin/post.php?post=10&amp;action=edit">About us</a>: Publish first.'
		);
		expect( html ).toContain(
			'<a href="post.php?post=42&amp;action=edit">Pricing</a>: Couldn&#x27;t check the published page. The host refused the request (HTTP 403).'
		);
	} );
} );
