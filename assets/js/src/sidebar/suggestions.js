/**
 * Puts an accepted text suggestion into the post being edited.
 */
import { select, dispatch } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';
import { getBlockType } from '@wordpress/blocks';
import { create, insert, toHTMLString } from '@wordpress/rich-text';

const normalize = ( text ) =>
	String( text || '' )
		.replace( /\u00a0/g, ' ' )
		.replace( /[ \t]+/g, ' ' )
		.trim();

/** The part that differs, so formatting around it is kept. */
function diff( from, to ) {
	let start = 0;
	while ( start < from.length && start < to.length && from[ start ] === to[ start ] ) {
		start++;
	}
	let end = 0;
	while (
		end < from.length - start &&
		end < to.length - start &&
		from[ from.length - 1 - end ] === to[ to.length - 1 - end ]
	) {
		end++;
	}
	return { start, end: from.length - end, text: to.slice( start, to.length - end ) };
}

export function textAttributes( name ) {
	const type = getBlockType( name );
	return Object.entries( ( type && type.attributes ) || {} )
		.filter( ( [ , def ] ) => 'rich-text' === def.type || [ 'rich-text', 'html' ].includes( def.source ) )
		.map( ( [ key ] ) => key );
}

export function flatten( blocks ) {
	return blocks.reduce( ( all, block ) => all.concat( block, flatten( block.innerBlocks || [] ) ), [] );
}

/**
 * @return {boolean} Whether the text was found in exactly one place and changed.
 */
export function applySuggestion( { quote, suggestion } ) {
	const wanted = normalize( quote );
	const matches = [];

	if ( normalize( select( editorStore ).getEditedPostAttribute( 'title' ) ) === wanted ) {
		matches.push( () => dispatch( editorStore ).editPost( { title: suggestion } ) );
	}

	flatten( select( blockEditorStore ).getBlocks() ).forEach( ( block ) => {
		textAttributes( block.name ).forEach( ( key ) => {
			const value = block.attributes[ key ];
			if ( ! value ) {
				return;
			}
			const rich = create( { html: String( value ) } );
			if ( normalize( rich.text ) !== wanted ) {
				return;
			}
			matches.push( () => {
				// Offsets have to match the block's own text, spaces included.
				const change = rich.text === quote ? diff( rich.text, suggestion ) : { start: 0, end: rich.text.length, text: suggestion };
				dispatch( blockEditorStore ).updateBlockAttributes( block.clientId, {
					[ key ]: toHTMLString( { value: insert( rich, change.text, change.start, change.end ) } ),
				} );
				dispatch( blockEditorStore ).selectBlock( block.clientId );
			} );
		} );
	} );

	if ( 1 !== matches.length ) {
		return false;
	}
	matches[ 0 ]();
	return true;
}
