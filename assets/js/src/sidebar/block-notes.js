/**
 * Connects feedback with the blocks it is about: jump to the block, or copy
 * the comment into WordPress' own block notes (6.9+) for the team.
 */
import { select, dispatch } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as coreStore } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';
import { escapeHTML } from '@wordpress/escape-html';
import { create } from '@wordpress/rich-text';
import { flatten, textAttributes } from './suggestions';

/** The review bar cuts the text of a note after this many characters. */
const QUOTE_LIMIT = 300;

const squash = ( text ) => String( text || '' ).replace( /\s+/g, ' ' ).trim();

/**
 * The one block whose text is the text a comment is about.
 *
 * @return {?string} Client id, or null if there is none or it isn't clear which.
 */
export function findBlock( quote ) {
	const wanted = squash( quote );
	if ( ! wanted ) {
		return null;
	}
	const isCut = String( quote ).length >= QUOTE_LIMIT;
	const found = flatten( select( blockEditorStore ).getBlocks() ).filter( ( block ) =>
		textAttributes( block.name ).some( ( key ) => {
			const value = block.attributes[ key ];
			if ( ! value ) {
				return false;
			}
			const text = squash( create( { html: String( value ) } ).text );
			return text === wanted || ( isCut && text.startsWith( wanted ) );
		} )
	);
	return 1 === found.length ? found[ 0 ].clientId : null;
}

export function goToBlock( clientId ) {
	dispatch( blockEditorStore ).selectBlock( clientId );
	dispatch( blockEditorStore ).flashBlock?.( clientId );
}

/** Whether this WordPress version and post type have block notes (for useSelect). */
export function supportsNotes( fromStore ) {
	const type = fromStore( coreStore ).getPostType( fromStore( editorStore ).getCurrentPostType() );
	const supports = ( type && type.supports ) || {};
	const editor = Array.isArray( supports.editor ) ? supports.editor[ 0 ] : supports.editor;
	return !! ( supports[ 'editor.notes' ] || ( editor && editor.notes ) );
}

/**
 * Saves the comment as a note and ties it to the block the way core does:
 * by the note's id in the block's metadata.
 */
export async function addBlockNote( clientId, item ) {
	// A reviewer wrote this and notes may hold HTML, so nothing in it may be markup.
	const text = [ item.author_name + ':', item.message, item.suggestion && '→ ' + item.suggestion ].filter( Boolean ).join( '\n' );
	const note = await dispatch( coreStore ).saveEntityRecord(
		'root',
		'comment',
		{
			post: select( editorStore ).getCurrentPostId(),
			content: escapeHTML( text ),
			status: 'hold',
			type: 'note',
			parent: 0,
		},
		{ throwOnError: true }
	);

	const metadata = select( blockEditorStore ).getBlockAttributes( clientId )?.metadata || {};
	const existing = [].concat( metadata.noteId || [] );
	dispatch( blockEditorStore ).updateBlockAttributes( clientId, {
		// A block could hold only one note before WordPress kept a list.
		metadata: { ...metadata, noteId: existing.length ? [ ...existing, note.id ] : note.id },
	} );
	goToBlock( clientId );
}
