import { useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { Modal, Button, TextControl, SelectControl, CheckboxControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { store } from '../store';
import { settings, errorMessage } from '../utils';

/** Everything about a link that can change after it was sent. */
export default function EditLinkModal( { postId, link, onClose } ) {
	const { updateLink } = useDispatch( store );
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ label, setLabel ] = useState( link.label );
	const [ expiry, setExpiry ] = useState( 'keep' );
	const [ customExpiry, setCustomExpiry ] = useState( '' );
	const [ password, setPassword ] = useState( '' );
	const [ removePassword, setRemovePassword ] = useState( false );
	const [ maxViews, setMaxViews ] = useState( link.max_views ? String( link.max_views ) : '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const save = ( event ) => {
		event.preventDefault();
		const data = { label, max_views: parseInt( maxViews, 10 ) || 0 };
		if ( 'keep' !== expiry ) {
			data.expiry = expiry;
			data.custom_expiry = customExpiry;
		}
		if ( removePassword ) {
			data.password = '';
		} else if ( password ) {
			data.password = password;
		}
		setBusy( true );
		setError( '' );
		updateLink( postId, link.id, data )
			.then( () => {
				createSuccessNotice( __( 'Link updated. The address stays the same.', 'erdo-draft-links' ), { type: 'snackbar' } );
				onClose();
			} )
			.catch( ( err ) => {
				setError( errorMessage( err, __( 'Could not update the link.', 'erdo-draft-links' ) ) );
				setBusy( false );
			} );
	};

	return (
		<Modal title={ __( 'Edit link', 'erdo-draft-links' ) } onRequestClose={ onClose } className="erdo-dl-modal" size="small">
			<form onSubmit={ save } className="erdo-dl-options">
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Label', 'erdo-draft-links' ) }
					value={ label }
					maxLength={ 100 }
					onChange={ setLabel }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Expires', 'erdo-draft-links' ) }
					value={ expiry }
					options={ [
						{
							value: 'keep',
							label: link.expires_display
								? link.expires_display
								: __( 'No Expiry', 'erdo-draft-links' ),
						},
						...settings.expiries.filter( ( item ) => item.value !== 'never' || link.expires_at ),
					] }
					onChange={ setExpiry }
				/>
				{ 'custom' === expiry && (
					<div className="erdo-dl-field">
						<label htmlFor="erdo-dl-edit-expiry">{ __( 'Expires on', 'erdo-draft-links' ) }</label>
						<input type="datetime-local" id="erdo-dl-edit-expiry" value={ customExpiry } onChange={ ( e ) => setCustomExpiry( e.target.value ) } />
					</div>
				) }
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="password"
					autoComplete="new-password"
					label={ link.has_password ? __( 'New password', 'erdo-draft-links' ) : __( 'Password (optional)', 'erdo-draft-links' ) }
					help={ link.has_password ? __( 'Leave empty to keep the current password.', 'erdo-draft-links' ) : undefined }
					value={ password }
					disabled={ removePassword }
					onChange={ setPassword }
				/>
				{ link.has_password && (
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'Remove the password', 'erdo-draft-links' ) } checked={ removePassword } onChange={ setRemovePassword } />
				) }
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="number"
					min={ 0 }
					label={ __( 'Stop working after this many opens (optional)', 'erdo-draft-links' ) }
					value={ maxViews }
					onChange={ setMaxViews }
				/>
				{ error && <p className="erdo-dl-error">{ error }</p> }
				<div className="erdo-dl-modal__buttons">
					<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy } __next40pxDefaultSize>
						{ __( 'Save', 'erdo-draft-links' ) }
					</Button>
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>
						{ __( 'Cancel', 'erdo-draft-links' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
