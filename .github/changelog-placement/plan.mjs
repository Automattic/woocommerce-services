// Vendored from woocommerce/escargot-dev-environment tools/changelog-sweep/plan.mjs at fb7916f80fdf4426c70126282d4c9f61e9390e54.
// Do not edit here; change the source and copy it again (see .github/workflows/changelog-placement.yml).
/**
 * Decides what to write on a PR - commit status, comment, label - from the
 * check's outcome and what is already on the PR.
 *
 * No I/O here on purpose, like detect.mjs: the clear-on-fix and re-notify paths
 * are the parts most likely to rot unnoticed, so they are pure and tested.
 *
 * An outcome is one of:
 *   { kind: 'ok' }                      no entry lands in a released section
 *   { kind: 'amend' }                   only rewords or removes released entries
 *   { kind: 'override' }                misplaced, but the author declared it
 *   { kind: 'misplaced', findings }     findings: [ { file, version, reason?, latest?, entries } ]
 *   { kind: 'error', message }          the PR could not be checked
 *
 * A finding's reason is the one detect.mjs classifyTargeted gives; no reason
 * means 'released'.
 */

export const MARKER = '<!-- escargot:changelog-sweep -->';
// Deliberately not a superstring of MARKER, so the two never match each other.
export const RESOLVED_MARKER = '<!-- escargot:changelog-sweep:resolved -->';
export const LABEL = 'changelog-misplaced';
export const LABEL_COLOR = 'd93f0b';
export const LABEL_DESCRIPTION = 'Changelog entry lands in an already-released section';
export const STATUS_CONTEXT = 'changelog/placement';
// The workflow posts with the repo's GITHUB_TOKEN, so its comments belong to
// this account. sweep.mjs uses the token's own login instead when it has one.
export const DEFAULT_BOT_LOGIN = 'github-actions[bot]';

// GitHub rejects a commit status description longer than 140 characters.
const clip = ( s ) => ( s.length > 140 ? `${ s.slice( 0, 139 ) }…` : s );

export function statusFor( outcome ) {
	switch ( outcome.kind ) {
		case 'misplaced': {
			const f = outcome.findings[ 0 ];
			const why = {
				removed: `Entry is under ${ f.version }, a section the base branch renamed or removed. Move it to the unreleased section.`,
				older: `Entry is under a new ${ f.version } section, but ${ f.latest } has shipped. Move it to a section above ${ f.latest }.`,
			};
			return {
				state: 'failure',
				description: clip( why[ f.reason ] || `Entry lands in released ${ f.version }. Move it to a new unreleased section.` ),
			};
		}
		case 'override':
			return { state: 'success', description: 'Amendment to a released section declared (changelog-amend).' };
		case 'amend':
			return { state: 'success', description: 'Only rewords or removes entries in a released section.' };
		case 'ok':
			return { state: 'success', description: 'No changelog entries in released sections.' };
		default:
			return { state: 'error', description: clip( `Could not check: ${ outcome.message || 'unknown error' }` ) };
	}
}

// The markers count only as the first lines of a body. Changelog entries are
// PR text and land further down, so an entry that contains a marker cannot
// make a comment look like ours, or look resolved.
const headLines = ( body ) => String( body || '' ).split( /\r?\n/, 2 ).map( ( l ) => l.trim() );
export const isResolved = ( comment ) => {
	const [ first, second ] = headLines( comment?.body );
	return first === MARKER && second === RESOLVED_MARKER;
};

/**
 * Our comment = posted by the check's own account AND starting with the marker.
 * Anyone can post a comment that contains the marker; on the public repos that
 * is anyone with a GitHub account.
 */
export const isOurs = ( comment, botLogin = DEFAULT_BOT_LOGIN ) =>
	comment?.user?.login === botLogin && headLines( comment.body )[ 0 ] === MARKER;

// Entries and versions are PR text. They go into the comment as code, never as
// markdown: no @mentions, no links, no HTML, no markers. A fence longer than any
// backtick run in the text cannot be closed by it.
const fenceFor = ( text, min ) => '`'.repeat( Math.max( min, ...[ ...String( text ).matchAll( /`+/g ) ].map( ( m ) => m[ 0 ].length + 1 ) ) );
export function inlineCode( text ) {
	const s = String( text ).replace( /[\r\n]+/g, ' ' );
	const f = fenceFor( s, 1 );
	// A space on each side lets the text start or end with a backtick.
	return /^`|`$/.test( s ) ? `${ f } ${ s } ${ f }` : `${ f }${ s }${ f }`;
}
// GitHub rejects a comment body over 65536 characters, which would fail the run.
const MAX_ENTRIES = 30;
const MAX_ENTRY_CHARS = 500;
const clipEntry = ( s ) => ( s.length > MAX_ENTRY_CHARS ? `${ s.slice( 0, MAX_ENTRY_CHARS - 1 ) }…` : s );

const findingLine = ( f ) => {
	const file = `**${ inlineCode( f.file ) }**`;
	if ( f.reason === 'removed' ) return `${ file } — entries under ${ inlineCode( f.version ) }, a section the base branch has since renamed or removed:`;
	if ( f.reason === 'older' ) return `${ file } — entries under a new ${ inlineCode( f.version ) } section, but the base branch has already shipped ${ inlineCode( f.latest ) }:`;
	return `${ file } — entries landing in the shipped ${ inlineCode( f.version ) }:`;
};

export function flaggedBody( findings ) {
	const onlyReleased = findings.every( ( f ) => ! f.reason || f.reason === 'released' );
	const lines = [
		MARKER,
		...( onlyReleased
			? [
				'### Changelog entry is in a released section',
				'',
				'A release has since dated the section this PR adds to, so merging would edit a **published** changelog. Nothing else flags this - the PR itself still reads as unreleased, and GitHub reports it mergeable.',
			]
			: [
				'### Changelog entry is in the wrong section',
				'',
				'The base branch has moved on since this PR was written, so these entries no longer land in its unreleased section. Nothing else flags this - the PR itself still reads as unreleased.',
			] ),
		'',
	];
	for ( const f of findings ) {
		// A marker inside an entry is broken up with a zero-width space as well, so
		// the comment never contains a second marker, wherever it would be read.
		const shown = f.entries.slice( 0, MAX_ENTRIES ).map( ( e ) => clipEntry( e.trim().replace( /[\r\n]+/g, ' ' ).replaceAll( '<!--', '<!\u200b--' ) ) );
		const fence = fenceFor( shown.join( '\n' ), 3 );
		lines.push( findingLine( f ) );
		lines.push( '', `${ fence }text`, ...shown, fence );
		if ( f.entries.length > shown.length ) lines.push( `…and ${ f.entries.length - shown.length } more.` );
		lines.push( '' );
	}
	lines.push(
		'**To fix:** merge the base branch, then move these entries into a new unreleased section at the top (next patch version, placeholder date). Leave `Version:`, `*_VERSION`, `package.json` and `Stable tag:` alone — woorelease sets those at release time.',
		'',
		'**Deliberately amending a released section?** Add the `changelog-amend` label, or put `[changelog-amend]` in the PR title or body, and this check will stand down.',
		'',
		'<sub>Posted by the Escargot changelog placement check. This comment updates itself when the PR is fixed. Advisory only — it does not block merge.</sub>'
	);
	return lines.join( '\n' );
}

const RESOLVED_REASON = {
	ok: 'no entry from this PR lands in a released section any more',
	amend: 'this PR now only rewords or removes entries in a released section',
	override: 'a deliberate amendment is declared (`changelog-amend`)',
};

export function resolvedBody( previousBody, outcome, headSha ) {
	const original = previousBody.replace( MARKER, '' ).trim();
	return [
		MARKER,
		RESOLVED_MARKER,
		'### Changelog entry is no longer in a released section',
		'',
		`Resolved at \`${ String( headSha ).slice( 0, 7 ) }\`: ${ RESOLVED_REASON[ outcome.kind ] }.`,
		'',
		'<details><summary>Original report</summary>',
		'',
		original,
		'',
		'</details>',
	].join( '\n' );
}

/**
 * @param {object}   args
 * @param {object}   args.outcome  see the header
 * @param {string[]} args.labels   label names currently on the PR
 * @param {Array}    args.comments the PR's comments, oldest first ({ id, body, user: { login } })
 * @param {string}   args.headSha  the PR head the verdict is for
 * @param {string}   [args.botLogin] the account the check posts as
 * @returns {{ status: {state, description}, comment: null|{op:'create'|'update', id?, body}, label: null|'add'|'remove' }}
 */
export function planPr( { outcome, labels = [], comments = [], headSha, botLogin = DEFAULT_BOT_LOGIN } ) {
	const status = statusFor( outcome );

	// A PR that could not be checked keeps whatever it had: clearing a flag on
	// an API error would read as "fixed".
	if ( outcome.kind === 'error' ) {
		return { status, comment: null, label: null };
	}

	const flagged = outcome.kind === 'misplaced';
	const hasLabel = labels.includes( LABEL );
	// sweep.mjs deletes duplicate reports before it plans (duplicateReports()),
	// so the newest report of ours is the only open one.
	const latest = [ ...comments ].reverse().find( ( c ) => isOurs( c, botLogin ) ) || null;

	let comment = null;
	if ( flagged ) {
		const body = flaggedBody( outcome.findings );
		// A fresh comment, not an edit, when the PR breaks again after a fix:
		// editing a comment notifies nobody.
		if ( ! latest || isResolved( latest ) ) comment = { op: 'create', body };
		else if ( latest.body !== body ) comment = { op: 'update', id: latest.id, body };
	} else if ( latest && ! isResolved( latest ) ) {
		comment = { op: 'update', id: latest.id, body: resolvedBody( latest.body, outcome, headSha ) };
	}

	let label = null;
	if ( flagged && ! hasLabel ) label = 'add';
	else if ( ! flagged && hasLabel ) label = 'remove';

	return { status, comment, label };
}

/**
 * A PR run and the push sweep are in different concurrency groups, so both can
 * find no open report on a PR and post one. sweep.mjs calls this before it
 * plans and again after it posts: the run whose post landed last sees every
 * report, and a run cancelled between its post and its cleanup is cleaned up by
 * the next one. Returns the ids to delete: every open report after the latest
 * resolved one, except the oldest.
 *
 * @param {Array}  comments   the PR's comments, oldest first
 * @param {string} [botLogin] the account the check posts as
 * @returns {number[]}
 */
export function duplicateReports( comments, botLogin = DEFAULT_BOT_LOGIN ) {
	const ours = comments.filter( ( c ) => isOurs( c, botLogin ) );
	const lastResolved = ours.findLastIndex( isResolved );
	return ours.slice( lastResolved + 2 ).map( ( c ) => c.id );
}
