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
	type BulkObserveTarget,
} from '../../assets/src/dashboard/bulk-observe';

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

	it( 'renders progress with RunProgress', () => {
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
	} );
} );
