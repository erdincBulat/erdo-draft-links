import { useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { Modal, Button, TextControl, TextareaControl, CheckboxControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { store } from '../store';
import { errorMessage } from '../utils';

/** Emails a share link to the reviewer. */
export default function InviteModal( { postId, link, onClose } ) {
	const { inviteReviewer } = useDispatch( store );
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ email, setEmail ] = useState( link.invited_email || '' );
	const [ message, setMessage ] = useState( '' );
	const [ remind, setRemind ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const send = ( event ) => {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		inviteReviewer( postId, link.id, { email, message, remind } )
			.then( () => {
				/* translators: %s: email address */
				createSuccessNotice( sprintf( __( 'Link sent to %s.', 'erdo-draft-links' ), email ), { type: 'snackbar' } );
				onClose();
			} )
			.catch( ( err ) => {
				setError( errorMessage( err, __( 'The email could not be sent.', 'erdo-draft-links' ) ) );
				setBusy( false );
			} );
	};

	return (
		<Modal title={ __( 'Email this link', 'erdo-draft-links' ) } onRequestClose={ onClose } className="erdo-dl-modal" size="small">
			<form onSubmit={ send } className="erdo-dl-options">
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="email"
					required
					label={ __( 'Reviewer’s email', 'erdo-draft-links' ) }
					value={ email }
					onChange={ setEmail }
				/>
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Message (optional)', 'erdo-draft-links' ) }
					help={ __( 'The link and a short explanation are added below it. Replies go to your own email address.', 'erdo-draft-links' ) }
					value={ message }
					rows={ 4 }
					onChange={ setMessage }
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Remind them once if they don’t answer', 'erdo-draft-links' ) }
					help={
						link.expires_at
							? __( 'A day before the link expires.', 'erdo-draft-links' )
							: __( 'After three days.', 'erdo-draft-links' )
					}
					checked={ remind }
					onChange={ setRemind }
				/>
				{ error && <p className="erdo-dl-error">{ error }</p> }
				<div className="erdo-dl-modal__buttons">
					<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! email } __next40pxDefaultSize>
						{ __( 'Send', 'erdo-draft-links' ) }
					</Button>
					<Button variant="tertiary" onClick={ onClose } __next40pxDefaultSize>
						{ __( 'Cancel', 'erdo-draft-links' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
