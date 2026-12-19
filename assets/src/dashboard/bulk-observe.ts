import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { fetchPages, type PageList } from '../shared/api';
import { checkPublishedPage } from '../shared/observe';
import { RunProgress } from '../shared/ui/RunProgress';

export const BULK_OBSERVE_CONCURRENCY = 2;

export interface BulkObserveTarget {
	postId: number;
	title: string;
	keyphrase?: string;
	editUrl?: string;
}

export interface BulkObserveFailure {
	postId: number;
	title: string;
	message: string;
	editUrl?: string;
}

export type BulkObserveStatus =
	| 'idle'
	| 'running'
	| 'paused'
	| 'done'
	| 'cancelled';

export interface BulkObserveState {
	status: BulkObserveStatus;
	total: number;
	processed: number;
	succeeded: number;
	failed: number;
	failures: BulkObserveFailure[];
}

export interface BulkObserverOptions {
	concurrency?: number;
	observe?: ( target: BulkObserveTarget ) => Promise< unknown >;
	onUpdate?: ( state: BulkObserveState ) => void;
}

function errorMessageOf( error: unknown ): string {
	if ( error && typeof error === 'object' && 'message' in error ) {
		return String( ( error as { message: unknown } ).message );
	}
	return __( 'The published page could not be checked.', 'seo-studio' );
}

function failureEditUrl( failure: BulkObserveFailure ): string {
	return failure.editUrl || `post.php?post=${ failure.postId }&action=edit`;
}

/**
 * Collect all editable site pages across paginated page-list responses.
 *
 * @param fetcher Optional page-list fetcher for tests.
 */
export async function collectSitePages(
	fetcher: (
		query: Record< string, string >
	) => Promise< PageList > = fetchPages
): Promise< BulkObserveTarget[] > {
	const seen = new Set< number >();
	const targets: BulkObserveTarget[] = [];
	let page = 1;
	let totalPages = 1;

	while ( page <= totalPages ) {
		const response = await fetcher( {
			page: String( page ),
			per_page: '100',
		} );
		totalPages = Math.max( 1, response.pages || 1 );
		for ( const item of response.items || [] ) {
			if ( ! item.object_id || seen.has( item.object_id ) ) {
				continue;
			}
			seen.add( item.object_id );
			targets.push( {
				postId: item.object_id,
				title: item.title || __( 'Untitled', 'seo-studio' ),
				keyphrase: item.keyphrase || undefined,
				editUrl: item.edit_url || undefined,
			} );
		}
		page += 1;
	}

	return targets;
}

/**
 * Runs a whole-site browser observation check, two pages at a time, with pause and resume.
 */
export class BulkObserver {
	private readonly targets: BulkObserveTarget[];
	private readonly concurrency: number;
	private readonly observe: (
		target: BulkObserveTarget
	) => Promise< unknown >;
	private readonly onUpdate?: ( state: BulkObserveState ) => void;
	private status: BulkObserveStatus = 'idle';
	private cursor = 0;
	private processed = 0;
	private succeeded = 0;
	private failed = 0;
	private failures: BulkObserveFailure[] = [];
	private pausePromise: Promise< void > | null = null;
	private releasePause: ( () => void ) | null = null;

	constructor(
		targets: BulkObserveTarget[],
		options: BulkObserverOptions = {}
	) {
		this.targets = [ ...targets ];
		this.concurrency = Math.max(
			1,
			options.concurrency ?? BULK_OBSERVE_CONCURRENCY
		);
		this.observe =
			options.observe ??
			( ( target ) =>
				checkPublishedPage(
					target.postId,
					target.keyphrase ? { keyphrase: target.keyphrase } : {}
				) );
		this.onUpdate = options.onUpdate;
	}

	state(): BulkObserveState {
		return {
			status: this.status,
			total: this.targets.length,
			processed: this.processed,
			succeeded: this.succeeded,
			failed: this.failed,
			failures: [ ...this.failures ],
		};
	}

	pause(): void {
		if ( this.status !== 'running' ) {
			return;
		}
		this.status = 'paused';
		if ( ! this.pausePromise ) {
			this.pausePromise = new Promise< void >( ( resolve ) => {
				this.releasePause = resolve;
			} );
		}
		this.emit();
	}

	resume(): void {
		if ( this.status !== 'paused' ) {
			return;
		}
		this.status = 'running';
		this.unblockPause();
		this.emit();
	}

	cancel(): void {
		if (
			this.status === 'done' ||
			this.status === 'cancelled' ||
			this.status === 'idle'
		) {
			return;
		}
		this.status = 'cancelled';
		this.unblockPause();
		this.emit();
	}

	async start(): Promise< BulkObserveState > {
		if ( this.targets.length === 0 ) {
			this.status = 'done';
			this.emit();
			return this.state();
		}

		this.status = 'running';
		this.emit();

		const workerCount = Math.min( this.concurrency, this.targets.length );
		const workers: Array< Promise< void > > = [];
		for ( let index = 0; index < workerCount; index += 1 ) {
			workers.push( this.runWorker() );
		}

		await Promise.all( workers );

		if ( ! this.isCancelled() ) {
			this.status = 'done';
			this.emit();
		}

		return this.state();
	}

	private isCancelled(): boolean {
		return this.status === 'cancelled';
	}

	private async runWorker(): Promise< void > {
		while ( true ) {
			if ( this.status === 'paused' && this.pausePromise ) {
				await this.pausePromise;
			}
			if ( this.status === 'cancelled' ) {
				return;
			}
			if ( this.cursor >= this.targets.length ) {
				return;
			}

			const target = this.targets[ this.cursor ];
			this.cursor += 1;

			try {
				await this.observe( target );
				this.succeeded += 1;
			} catch ( caught ) {
				this.failed += 1;
				this.failures.push( {
					postId: target.postId,
					title: target.title,
					message: errorMessageOf( caught ),
					editUrl: target.editUrl,
				} );
			} finally {
				this.processed += 1;
				this.emit();
			}
		}
	}

	private unblockPause(): void {
		const release = this.releasePause;
		this.pausePromise = null;
		this.releasePause = null;
		if ( release ) {
			release();
		}
	}

	private emit(): void {
		if ( this.onUpdate ) {
			this.onUpdate( this.state() );
		}
	}
}

/**
 * Plain-English progress line for RunProgress during a whole-site browser check.
 *
 * @param state Current bulk-observation state.
 */
export function bulkObserveMessage( state: BulkObserveState ): string {
	if ( state.status === 'paused' ) {
		return sprintf(
			/* translators: 1: checked count, 2: total count. */
			__( 'Paused: %1$d of %2$d checked.', 'seo-studio' ),
			state.processed,
			state.total
		);
	}
	if ( state.status === 'cancelled' ) {
		return sprintf(
			/* translators: 1: checked count, 2: total count. */
			__( 'Stopped after %1$d of %2$d pages.', 'seo-studio' ),
			state.processed,
			state.total
		);
	}
	if ( state.status === 'done' ) {
		if ( state.failed > 0 ) {
			return sprintf(
				/* translators: 1: succeeded count, 2: total count, 3: failed count. */
				__(
					'Checked %1$d of %2$d pages. %3$d could not be checked.',
					'seo-studio'
				),
				state.succeeded,
				state.total,
				state.failed
			);
		}
		return sprintf(
			/* translators: 1: succeeded count, 2: total count. */
			__( 'Checked %1$d of %2$d pages.', 'seo-studio' ),
			state.succeeded,
			state.total
		);
	}
	return sprintf(
		/* translators: 1: checked count, 2: total count. */
		__( 'Checking published pages: %1$d of %2$d.', 'seo-studio' ),
		state.processed,
		state.total
	);
}

/**
 * Render whole-site browser observation progress with the shared RunProgress component.
 *
 * @param props       Component props holding the current BulkObserveState.
 * @param props.state Current bulk-observation state.
 */
export function BulkObserveProgress( { state }: { state: BulkObserveState } ) {
	const progress = createElement( RunProgress, {
		processed: state.processed,
		total: state.total,
		message: bulkObserveMessage( state ),
	} );

	if ( state.failed <= 0 || state.failures.length === 0 ) {
		return progress;
	}

	const items = state.failures.map( ( failure ) =>
		createElement(
			'li',
			{ key: failure.postId },
			createElement(
				'a',
				{ href: failureEditUrl( failure ) },
				failure.title
			),
			`: ${ failure.message }`
		)
	);

	return createElement(
		'div',
		{ className: 'seostudio-bulk-observe' },
		progress,
		createElement(
			'ul',
			{ className: 'seostudio-bulk-failures' },
			...items
		)
	);
}
