import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

jest.mock(
	'@wordpress/components',
	() => ( {
		Button: ( {
			children,
			disabled,
			onClick,
		}: {
			children: ReactNode;
			disabled?: boolean;
			onClick?: () => void;
		} ) => (
			<button type="button" disabled={ disabled } onClick={ onClick }>
				{ children }
			</button>
		),
		Notice: ( { children }: { children: ReactNode } ) => (
			<div role="alert">{ children }</div>
		),
	} ),
	{ virtual: true }
);

import { FetchFailureNotice } from '../../assets/src/shared/ui/FetchFailureNotice';

describe( 'FetchFailureNotice', () => {
	it( 'announces that the guidance link opens in a new tab', () => {
		const html = renderToStaticMarkup(
			<FetchFailureNotice
				message="Couldn't check the published page."
				retainedNotice="Last checked successfully on 19 October 2026. The latest check on 22 October 2026 failed, so Zoop is still showing the earlier result."
				guidanceUrl="https://github.com/j44mes/Zoop/blob/main/docs/letting-zoop-through.md"
				busy={ false }
				onRetry={ () => undefined }
			/>
		);

		expect( html ).toContain( 'How to let Zoop through' );
		expect( html ).toContain( 'target="_blank"' );
		expect( html ).toContain( 'screen-reader-text' );
		expect( html ).toContain( '(opens in a new tab)' );
	} );

	it( 'omits the guidance link when no URL is given', () => {
		const html = renderToStaticMarkup(
			<FetchFailureNotice
				message="Couldn't check the published page."
				busy={ false }
				onRetry={ () => undefined }
			/>
		);

		expect( html ).toContain( 'Try again' );
		expect( html ).not.toContain( 'How to let Zoop through' );
		expect( html ).not.toContain( '(opens in a new tab)' );
	} );
} );
