/**
 * JavaScript parts of the "Client review" field and "Copy share link" action
 * in the Site Editor and other data views (WordPress 7.2+).
 */
const { __ } = window.wp?.i18n ?? { __: ( text ) => text };

const api = ( path, data ) =>
	window.wp.apiFetch( { path: `/erdo-draft-links/v1/link/${ path }`, ...( data ? { method: 'POST', data } : {} ) } );

async function copyShareLink( [ item ], { registry } ) {
	const notices = registry.dispatch( 'core/notices' );
	try {
		const { links } = await api( item.id );
		const usable = links.find( ( link ) => link.url && ! link.source && ( null === link.max_views || link.view_count < link.max_views ) );
		const link = usable ?? ( await api( `${ item.id }/generate`, {} ) );
		const copied = await window.navigator.clipboard.writeText( link.url ).then(
			() => true,
			() => false
		);
		notices.createSuccessNotice(
			copied ? __( 'Share link copied.', 'erdo-draft-links' ) : `${ __( 'Share link created.', 'erdo-draft-links' ) } ${ link.url }`,
			{ type: 'snackbar', explicitDismiss: ! copied }
		);
	} catch ( error ) {
		notices.createErrorNotice( error?.error || error?.message || __( 'Could not create the link. Please try again.', 'erdo-draft-links' ), { type: 'snackbar' } );
	}
}

export default {
	erdo_draft_review: {
		getValue: ( { item } ) => item.erdo_draft_review ?? '',
	},
	'erdo-copy-share-link': {
		isEligible: ( item ) => ! [ 'trash', 'auto-draft' ].includes( item.status ) && !! window.wp?.apiFetch,
		callback: copyShareLink,
	},
};
