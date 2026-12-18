import type { Page } from '@playwright/test';
import { assertSignedIn, expect, test } from './fixtures';

async function openEditor( page: Page, url: string ): Promise< void > {
	await page.goto( url, { waitUntil: 'domcontentloaded' } );
	await assertSignedIn( page );
	await page.waitForFunction(
		() => !! ( window as unknown as { wp?: { data?: unknown } } ).wp?.data
	);
	await page.evaluate( () => {
		const preferences = (
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							set: (
								scope: string,
								key: string,
								value: unknown
							) => void;
						};
					};
				};
			}
		 ).wp.data.dispatch( 'core/preferences' );
		preferences.set( 'core/edit-post', 'welcomeGuide', false );
	} );
	const guide = page.getByRole( 'dialog' ).first();
	if ( await guide.isVisible() ) {
		await page.keyboard.press( 'Escape' );
		await expect( guide ).toBeHidden();
	}
}

async function openSeoSidebar( page: Page ): Promise< void > {
	await page.waitForFunction(
		() =>
			Boolean(
				(
					window as unknown as {
						wp?: {
							plugins?: {
								getPlugin?: ( name: string ) => unknown;
							};
						};
					}
				 ).wp?.plugins?.getPlugin?.( 'seostudio' )
			),
		undefined,
		{ timeout: 20000 }
	);
	await page.evaluate( () => {
		const dispatch = (
			window as unknown as {
				wp: {
					data: {
						dispatch: ( store: string ) => {
							enableComplementaryArea?: (
								scope: string,
								identifier: string
							) => void;
						};
					};
				};
			}
		 ).wp.data.dispatch( 'core/interface' );
		dispatch.enableComplementaryArea?.( 'core', 'seostudio/seostudio' );
	} );
	await expect(
		page.getByLabel( 'Focus keyphrase', { exact: true } )
	).toBeVisible( { timeout: 20000 } );
}

test( 'browser observation returns a final score on localhost where the server path is blocked', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/post-new.php', {
		waitUntil: 'domcontentloaded',
	} );
	await assertSignedIn( page );
	await page.waitForFunction(
		() =>
			!! (
				window as unknown as {
					wp?: {
						apiFetch?: ( options: unknown ) => Promise< unknown >;
					};
				}
			 ).wp?.apiFetch
	);

	// Create a published post with a saved focus keyphrase, and confirm the server-side
	// mode=live route is blocked on localhost by SSRF policy.
	const setup = await page.evaluate( async () => {
		const apiFetch = (
			window as unknown as {
				wp: {
					apiFetch: ( options: {
						path: string;
						method: string;
						data?: Record< string, unknown >;
					} ) => Promise< Record< string, unknown > >;
				};
			}
		 ).wp.apiFetch;

		const created = ( await apiFetch( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: {
				title: 'Rank tracker browser observation guide',
				content:
					'<!-- wp:heading {"level":2} --><h2>Why use a rank tracker</h2><!-- /wp:heading -->' +
					'<!-- wp:paragraph --><p>' +
					'A rank tracker helps you check how published pages look to search visitors. '.repeat(
						12
					) +
					'</p><!-- /wp:paragraph -->',
				status: 'publish',
			},
		} ) ) as { id: number };

		await apiFetch( {
			path: `/seostudio/v1/posts/${ created.id }/seo`,
			method: 'PUT',
			data: { focus_keyphrase: 'rank tracker' },
		} );

		let serverBlockedCode = '';
		try {
			await apiFetch( {
				path: `/seostudio/v1/analyse/post/${ created.id }`,
				method: 'POST',
				data: { mode: 'live', keyphrase: 'rank tracker' },
			} );
		} catch ( error ) {
			serverBlockedCode =
				error && typeof error === 'object' && 'code' in error
					? String( ( error as { code: unknown } ).code )
					: 'error';
		}

		return { postId: created.id, serverBlockedCode };
	} );

	expect( setup.serverBlockedCode ).toBe( 'seostudio_fetch_blocked' );

	await openEditor(
		page,
		`/wp-admin/post.php?post=${ setup.postId }&action=edit`
	);
	await openSeoSidebar( page );
	await expect(
		page.getByLabel( 'Focus keyphrase', { exact: true } )
	).toHaveValue( 'rank tracker' );
	await expect( page.getByTestId( 'preview-badge' ) ).toBeVisible();

	const observationDone = page.waitForResponse(
		( response ) =>
			decodeURIComponent( response.url() ).includes(
				`seostudio/v1/posts/${ setup.postId }/observation`
			) && response.request().method() === 'POST',
		{ timeout: 20000 }
	);

	await page
		.getByRole( 'button', { name: 'Check published page' } )
		.first()
		.click();

	const response = await observationDone;
	expect( response.status() ).toBe( 200 );
	const body = ( await response.json() ) as {
		render_mode?: string;
		page_model?: { observed_via?: string; render_mode?: string };
		presentation?: { definitive?: boolean; headline?: string };
	};
	expect( body.render_mode ).toBe( 'live' );
	expect( body.page_model?.observed_via ).toBe( 'browser' );
	expect( body.presentation?.definitive ).toBe( true );

	await expect( page.getByTestId( 'onpage-score' ) ).toHaveAttribute(
		'aria-label',
		/\d+ of \d+/
	);
	await expect( page.getByTestId( 'score-presentation' ) ).not.toContainText(
		'Needs a published-page check to score.'
	);
	await expect( page.locator( '.seostudio-status' ) ).toHaveText(
		'Checked the published page'
	);
} );

test( 'checking an unpublished draft tells the editor to publish first', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/post-new.php', {
		waitUntil: 'domcontentloaded',
	} );
	await assertSignedIn( page );
	await page.waitForFunction(
		() =>
			!! (
				window as unknown as {
					wp?: {
						apiFetch?: ( options: unknown ) => Promise< unknown >;
					};
				}
			 ).wp?.apiFetch
	);

	const draftId = await page.evaluate( async () => {
		const apiFetch = (
			window as unknown as {
				wp: {
					apiFetch: ( options: {
						path: string;
						method: string;
						data?: Record< string, unknown >;
					} ) => Promise< { id: number } >;
				};
			}
		 ).wp.apiFetch;

		const created = await apiFetch( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: {
				title: 'Unpublished draft note',
				content: '<p>Draft body text.</p>',
				status: 'draft',
			},
		} );

		await apiFetch( {
			path: `/seostudio/v1/posts/${ created.id }/seo`,
			method: 'PUT',
			data: { focus_keyphrase: 'draft note' },
		} );

		return created.id;
	} );

	await openEditor(
		page,
		`/wp-admin/post.php?post=${ draftId }&action=edit`
	);
	await openSeoSidebar( page );
	await expect(
		page.getByLabel( 'Focus keyphrase', { exact: true } )
	).toHaveValue( 'draft note' );
	await expect( page.getByTestId( 'preview-badge' ) ).toBeVisible();

	await page
		.getByRole( 'button', { name: 'Check published page' } )
		.first()
		.click();

	await expect(
		page.locator( '.seostudio-panel' ).getByText( 'Publish first.' )
	).toBeVisible();
} );
