import { useState, useEffect, createInterpolateElement } from '@wordpress/element';
import { useSelect, useDispatch } from '@wordpress/data';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';
import { Button, TextareaControl, Spinner, PanelBody, CheckboxControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store } from '../store';
import { usePostContext, copyText, relative, errorMessage, commentIcon, useAiStatus, aiRequest, sparkIcon } from '../utils';
import { applySuggestion } from '../suggestions';
import { findBlock, goToBlock, supportsNotes, addBlockNote } from '../block-notes';
import ReviewBadge from './ReviewBadge';

const SIDEBAR = 'erdo-draft-links-feedback';

const TYPE_LABELS = {
	comment: __( 'Comment', 'erdo-draft-links' ),
	annotation: __( 'Note on page', 'erdo-draft-links' ),
	approval: __( 'Approved', 'erdo-draft-links' ),
	changes_requested: __( 'Changes requested', 'erdo-draft-links' ),
	suggestion: __( 'Text suggestion', 'erdo-draft-links' ),
	internal: __( 'Team note', 'erdo-draft-links' ),
};

function FeedbackItem( { postId, item, ai } ) {
	const { replyToFeedback, setFeedbackStatus, setSuggestionOutcome } = useDispatch( store );
	const { createSuccessNotice, createErrorNotice, createWarningNotice } = useDispatch( noticesStore );
	const [ internal, setInternal ] = useState( false );
	const link = useSelect( ( select ) => select( store ).getLinks( postId ).find( ( l ) => l.id === item.link_id ), [ postId, item.link_id ] );
	const [ reply, setReply ] = useState( '' );
	const [ replying, setReplying ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ aiBusy, setAiBusy ] = useState( '' );
	const [ translation, setTranslation ] = useState( '' );
	const [ noted, setNoted ] = useState( false );
	const hasNotes = useSelect( supportsNotes, [] );

	const runAi = ( helper, onText ) => {
		setAiBusy( helper );
		aiRequest( postId, helper, { item_id: item.id } )
			.then( ( data ) => onText( data.text || '' ) )
			.catch( ( err ) => createErrorNotice( errorMessage( err, __( 'The AI request failed.', 'erdo-draft-links' ) ), { type: 'snackbar' } ) )
			.finally( () => setAiBusy( '' ) );
	};

	// Decisions are records, not tasks — they don't get resolved.
	const resolved = 'completed' === item.status;
	// An open suggestion is accepted or declined instead.
	const resolvable = 'approval' !== item.type && ( 'suggestion' !== item.type || resolved );

	const sendReply = async () => {
		if ( ! reply.trim() ) {
			return;
		}
		setBusy( true );
		try {
			await replyToFeedback( postId, item.id, reply, internal );
			setReply( '' );
			setReplying( false );
		} catch ( err ) {
			createErrorNotice( errorMessage( err, __( 'Could not send the reply.', 'erdo-draft-links' ) ), { type: 'snackbar' } );
		} finally {
			setBusy( false );
		}
	};

	const decide = ( outcome ) => {
		if ( 'accepted' === outcome ) {
			if ( applySuggestion( item ) ) {
				createSuccessNotice( __( 'Text changed. Save the post to keep it.', 'erdo-draft-links' ), { type: 'snackbar' } );
			} else {
				// Page builder content, or the text was edited meanwhile.
				createWarningNotice( __( 'Could not find this exact text in the editor. Change it by hand, then mark the suggestion as accepted.', 'erdo-draft-links' ), {
					id: 'erdo-dl-suggestion',
					isDismissible: true,
					actions: [
						{ label: __( 'Copy the new text', 'erdo-draft-links' ), onClick: () => copyText( item.suggestion ) },
						{ label: __( 'Mark as accepted', 'erdo-draft-links' ), onClick: () => saveOutcome( 'accepted' ) },
					],
				} );
				return;
			}
		}
		saveOutcome( outcome );
	};

	const saveOutcome = ( outcome ) => {
		setBusy( true );
		setSuggestionOutcome( postId, item.id, outcome )
			.catch( ( err ) => createErrorNotice( errorMessage( err, __( 'Could not update the status.', 'erdo-draft-links' ) ), { type: 'snackbar' } ) )
			.finally( () => setBusy( false ) );
	};

	// The block this is about, or a hint when the text isn't in the editor.
	const locateBlock = () => {
		const clientId = findBlock( item.quote );
		if ( ! clientId ) {
			createWarningNotice( __( 'Could not tell which block this is about. Use “Show on page” instead.', 'erdo-draft-links' ), { type: 'snackbar' } );
		}
		return clientId;
	};

	const showBlock = () => {
		const clientId = locateBlock();
		if ( clientId ) {
			goToBlock( clientId );
		}
	};

	const addNote = () => {
		const clientId = locateBlock();
		if ( ! clientId ) {
			return;
		}
		setBusy( true );
		addBlockNote( clientId, item )
			.then( () => {
				setNoted( true );
				createSuccessNotice( __( 'Added to the block’s notes. Save the post to keep it there.', 'erdo-draft-links' ), { type: 'snackbar' } );
			} )
			.catch( ( err ) => createErrorNotice( errorMessage( err, __( 'Could not add the note.', 'erdo-draft-links' ) ), { type: 'snackbar' } ) )
			.finally( () => setBusy( false ) );
	};

	const toggleResolved = () => {
		if ( item.outcome ) {
			saveOutcome( '' );
			return;
		}
		setBusy( true );
		setFeedbackStatus( postId, item.id, resolved ? 'in_progress' : 'completed' )
			.catch( ( err ) => createErrorNotice( errorMessage( err, __( 'Could not update the status.', 'erdo-draft-links' ) ), { type: 'snackbar' } ) )
			.finally( () => setBusy( false ) );
	};

	return (
		<li className={ `erdo-dl-fb erdo-dl-fb--${ item.type }${ resolved ? ' is-resolved' : '' }` }>
			<div className="erdo-dl-fb__head">
				<span className="erdo-dl-fb__type">{ TYPE_LABELS[ item.type ] || TYPE_LABELS.comment }</span>
				<span className="erdo-dl-fb__when">{ relative( item.created_at ) }</span>
			</div>
			<div className="erdo-dl-fb__author">
				{ item.author_name }
				{ item.link_label && <span className="erdo-dl-fb__via"> · { item.link_label }</span> }
			</div>
			{ item.suggestion ? (
				<div className="erdo-dl-suggest">
					<del>{ item.quote }</del>
					<ins>{ item.suggestion }</ins>
				</div>
			) : (
				item.quote && <blockquote className="erdo-dl-quote">{ item.quote }</blockquote>
			) }
			{ item.message && <p className="erdo-dl-fb__message">{ item.message }</p> }
			{ ( item.client_info || ( link && item.selector ) || ( item.quote && ! resolved ) ) && (
				<p className="erdo-dl-fb__device">
					{ [ item.client_info, item.viewport.replace( 'x', ' × ' ) ].filter( Boolean ).join( ' · ' ) }
					{ link && item.selector && link.url && (
						<a href={ `${ link.url }#erdo-note-${ item.id }` } target="_blank" rel="noreferrer">
							{ __( 'Show on page', 'erdo-draft-links' ) }
						</a>
					) }
					{ item.quote && ! resolved && (
						<Button variant="link" onClick={ showBlock }>
							{ __( 'Go to block', 'erdo-draft-links' ) }
						</Button>
					) }
					{ item.quote && ! resolved && hasNotes && ! noted && (
						<Button variant="link" onClick={ addNote } disabled={ busy }>
							{ __( 'Add to block notes', 'erdo-draft-links' ) }
						</Button>
					) }
				</p>
			) }
			{ item.suggestion && ! item.outcome && ! resolved && (
				<div className="erdo-dl-fb__buttons">
					<Button variant="primary" size="compact" onClick={ () => decide( 'accepted' ) } disabled={ busy }>
						{ __( 'Use this text', 'erdo-draft-links' ) }
					</Button>
					<Button variant="tertiary" size="compact" onClick={ () => decide( 'declined' ) } disabled={ busy }>
						{ __( 'Decline', 'erdo-draft-links' ) }
					</Button>
				</div>
			) }
			{ item.outcome && (
				<p className="erdo-dl-fb__device">{ 'accepted' === item.outcome ? __( 'Accepted', 'erdo-draft-links' ) : __( 'Declined', 'erdo-draft-links' ) }</p>
			) }
			{ translation && (
				<p className="erdo-dl-fb__translation">
					<span>{ __( 'Translation', 'erdo-draft-links' ) }</span>
					{ translation }
				</p>
			) }
			{ ai.available && item.message && ! item.is_internal && ! translation && (
				<Button variant="link" className="erdo-dl-fb__ai-link" onClick={ () => runAi( 'translate', setTranslation ) } isBusy={ 'translate' === aiBusy } disabled={ !! aiBusy }>
					{ __( 'Translate', 'erdo-draft-links' ) }
				</Button>
			) }

			{ item.replies.length > 0 && (
				<ul className="erdo-dl-fb__replies">
					{ item.replies.map( ( r ) => (
						<li key={ r.id } className={ r.is_staff ? 'is-staff' : '' }>
							<span className="erdo-dl-fb__author">{ r.author_name }</span>
							<span className="erdo-dl-fb__when">
								{ ' · ' + relative( r.created_at ) + ( r.is_internal && ! item.is_internal ? ' · ' + __( 'Team only', 'erdo-draft-links' ) : '' ) }
							</span>
							<p className="erdo-dl-fb__message">{ r.message }</p>
						</li>
					) ) }
				</ul>
			) }

			{ replying ? (
				<div className="erdo-dl-fb__reply">
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Reply', 'erdo-draft-links' ) }
						hideLabelFromVision
						help={
							internal || item.is_internal
								? __( 'Only your team sees this.', 'erdo-draft-links' )
								: __( 'The reviewer sees your reply on the page, and by email if they left their address.', 'erdo-draft-links' )
						}
						value={ reply }
						onChange={ setReply }
						rows={ 3 }
					/>
					{ ! item.is_internal && (
						<CheckboxControl __nextHasNoMarginBottom label={ __( 'Team only', 'erdo-draft-links' ) } checked={ internal } onChange={ setInternal } />
					) }
					{ ! item.is_internal && ai.available && item.message && (
						<Button
							variant="link"
							icon={ sparkIcon }
							iconSize={ 16 }
							className="erdo-dl-fb__ai-link"
							onClick={ () => runAi( 'reply', setReply ) }
							isBusy={ 'reply' === aiBusy }
							disabled={ !! aiBusy }
						>
							{ reply.trim() ? __( 'Suggest another reply', 'erdo-draft-links' ) : __( 'Suggest a reply', 'erdo-draft-links' ) }
						</Button>
					) }
					<div className="erdo-dl-fb__buttons">
						<Button variant="primary" size="compact" onClick={ sendReply } isBusy={ busy } disabled={ busy || ! reply.trim() }>
							{ __( 'Send reply', 'erdo-draft-links' ) }
						</Button>
						<Button variant="tertiary" size="compact" onClick={ () => setReplying( false ) }>
							{ __( 'Cancel', 'erdo-draft-links' ) }
						</Button>
					</div>
				</div>
			) : (
				<div className="erdo-dl-fb__buttons">
					<Button variant="secondary" size="compact" onClick={ () => setReplying( true ) }>
						{ __( 'Reply', 'erdo-draft-links' ) }
					</Button>
					{ resolvable && (
						<Button variant="tertiary" size="compact" onClick={ toggleResolved } disabled={ busy }>
							{ resolved ? __( 'Reopen', 'erdo-draft-links' ) : __( 'Mark resolved', 'erdo-draft-links' ) }
						</Button>
					) }
				</div>
			) }
		</li>
	);
}

/**
 * AI to-do list built from the open feedback. Each task can resolve the
 * feedback items it came from in one click.
 */
function TaskSummary( { postId, items } ) {
	const { setFeedbackStatus } = useDispatch( store );
	const { createErrorNotice } = useDispatch( noticesStore );
	const [ tasks, setTasks ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	const summarize = () => {
		setBusy( true );
		aiRequest( postId, 'summarize' )
			.then( ( data ) => setTasks( data.tasks || [] ) )
			.catch( ( err ) => createErrorNotice( errorMessage( err, __( 'Could not summarise the feedback.', 'erdo-draft-links' ) ), { type: 'snackbar' } ) )
			.finally( () => setBusy( false ) );
	};

	const isDone = ( task ) =>
		task.item_ids.length > 0 &&
		task.item_ids.every( ( id ) => {
			const item = items.find( ( i ) => i.id === id );
			return ! item || 'completed' === item.status;
		} );

	const resolve = ( task ) => {
		Promise.all( task.item_ids.map( ( id ) => setFeedbackStatus( postId, id, 'completed' ) ) ).catch( ( err ) =>
			createErrorNotice( errorMessage( err, __( 'Could not update the status.', 'erdo-draft-links' ) ), { type: 'snackbar' } )
		);
	};

	return (
		<div className="erdo-dl-tasks">
			<Button variant="secondary" icon={ sparkIcon } onClick={ summarize } isBusy={ busy } disabled={ busy } className="erdo-dl-ai-button">
				{ tasks ? __( 'Summarise again', 'erdo-draft-links' ) : __( 'Summarise into a to-do list', 'erdo-draft-links' ) }
			</Button>
			{ tasks && 0 === tasks.length && <p className="erdo-dl-hint">{ __( 'Nothing to do found in the open feedback.', 'erdo-draft-links' ) }</p> }
			{ tasks && tasks.length > 0 && (
				<ol className="erdo-dl-tasks__list">
					{ tasks.map( ( task, index ) => {
						const done = isDone( task );
						return (
							<li key={ index } className={ done ? 'is-done' : '' }>
								<span className="erdo-dl-tasks__text">{ task.task }</span>
								{ task.item_ids.length > 0 && ! done && (
									<Button variant="link" onClick={ () => resolve( task ) }>
										{ sprintf(
											/* translators: %d: number of feedback items the task came from */
											_n( 'Done — resolve %d comment', 'Done — resolve %d comments', task.item_ids.length, 'erdo-draft-links' ),
											task.item_ids.length
										) }
									</Button>
								) }
							</li>
						);
					} ) }
				</ol>
			) }
		</div>
	);
}

/** A note for colleagues, never shown to reviewers. */
function TeamNote( { postId } ) {
	const { addTeamNote } = useDispatch( store );
	const { createErrorNotice } = useDispatch( noticesStore );
	const [ open, setOpen ] = useState( false );
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const save = () => {
		setBusy( true );
		addTeamNote( postId, text )
			.then( () => {
				setText( '' );
				setOpen( false );
			} )
			.catch( ( err ) => createErrorNotice( errorMessage( err, __( 'Could not save the note.', 'erdo-draft-links' ) ), { type: 'snackbar' } ) )
			.finally( () => setBusy( false ) );
	};

	if ( ! open ) {
		return (
			<Button variant="tertiary" size="compact" className="erdo-dl-team-note" onClick={ () => setOpen( true ) }>
				{ __( 'Add a team note', 'erdo-draft-links' ) }
			</Button>
		);
	}
	return (
		<div className="erdo-dl-fb__reply">
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Team note', 'erdo-draft-links' ) }
				help={ __( 'Only people who can edit this post see it.', 'erdo-draft-links' ) }
				value={ text }
				rows={ 3 }
				onChange={ setText }
			/>
			<div className="erdo-dl-fb__buttons">
				<Button variant="primary" size="compact" onClick={ save } isBusy={ busy } disabled={ busy || ! text.trim() }>
					{ __( 'Save note', 'erdo-draft-links' ) }
				</Button>
				<Button variant="tertiary" size="compact" onClick={ () => setOpen( false ) }>
					{ __( 'Cancel', 'erdo-draft-links' ) }
				</Button>
			</div>
		</div>
	);
}

const REFRESH_EVERY = 30000;

/**
 * All feedback on this post across every share link, newest first, with
 * replies and resolve/reopen. Open items are shown first; resolved ones
 * are collapsed below.
 */
export default function FeedbackSidebar() {
	const { postId, isNew } = usePostContext();
	const { items, loaded, review } = useSelect(
		( select ) => ( {
			items: select( store ).getFeedback( postId ),
			loaded: select( store ).hasLoadedFeedback( postId ),
			review: select( store ).getReview( postId ),
		} ),
		[ postId ]
	);
	const isOpen = useSelect(
		( select ) => {
			const iface = select( 'core/interface' );
			return !! iface && 'erdo-draft-links/' + SIDEBAR === iface.getActiveComplementaryArea( 'core' );
		},
		[]
	);
	const ai = useAiStatus();
	const { fetchFeedback } = useDispatch( store );
	const { createErrorNotice } = useDispatch( noticesStore );

	// Load when the sidebar is opened, and again each time it's reopened.
	useEffect( () => {
		if ( isOpen && postId && ! isNew ) {
			fetchFeedback( postId ).catch( () =>
				createErrorNotice( __( 'Could not load feedback.', 'erdo-draft-links' ), { type: 'snackbar' } )
			);
		}
	}, [ isOpen, postId ] );

	// New comments appear by themselves while the sidebar is open.
	useEffect( () => {
		if ( ! isOpen || ! postId || isNew ) {
			return;
		}
		const timer = setInterval( () => {
			if ( 'visible' === document.visibilityState ) {
				fetchFeedback( postId ).catch( () => {} );
			}
		}, REFRESH_EVERY );
		return () => clearInterval( timer );
	}, [ isOpen, postId, isNew ] );

	const open = items.filter( ( i ) => 'completed' !== i.status || 'approval' === i.type );
	const resolved = items.filter( ( i ) => 'completed' === i.status && 'approval' !== i.type );
	const title = __( 'Client feedback', 'erdo-draft-links' );

	return (
		<>
			<PluginSidebarMoreMenuItem target={ SIDEBAR } icon={ commentIcon }>
				{ title }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar name={ SIDEBAR } title={ title } icon={ commentIcon } className="erdo-dl-feedback">
				<PanelBody>
					<ReviewBadge review={ review } />
					{ ! isNew && loaded && <TeamNote postId={ postId } /> }
					{ isNew && <p className="erdo-dl-hint">{ __( 'Save the draft and share a link to start collecting feedback.', 'erdo-draft-links' ) }</p> }
					{ ! isNew && ! loaded && <Spinner /> }
					{ loaded && 0 === items.length && (
						<p className="erdo-dl-hint">
							{ __( 'No feedback yet. Reviewers can comment, pin notes on the page, approve or request changes from the share link.', 'erdo-draft-links' ) }
						</p>
					) }
					{ ai.available && open.some( ( i ) => ! [ 'approval', 'internal' ].includes( i.type ) ) && <TaskSummary postId={ postId } items={ items } /> }
					{ open.length > 0 && (
						<ul className="erdo-dl-fb-list">
							{ open.map( ( item ) => (
								<FeedbackItem key={ item.id } postId={ postId } item={ item } ai={ ai } />
							) ) }
						</ul>
					) }
					{ loaded && items.length > 0 && ai.enabled && ! ai.available && ai.connectors_url && (
						<p className="erdo-dl-hint erdo-dl-ai-hint">
							{ createInterpolateElement(
								__( 'Want help summarising, replying or translating? Connect your own AI provider under <a>Settings → Connectors</a>.', 'erdo-draft-links' ),
								{ a: <a href={ ai.connectors_url } /> }
							) }
						</p>
					) }
				</PanelBody>
				{ resolved.length > 0 && (
					<PanelBody
						initialOpen={ false }
						title={ sprintf(
							/* translators: %d: number of resolved feedback items */
							_n( '%d resolved', '%d resolved', resolved.length, 'erdo-draft-links' ),
							resolved.length
						) }
					>
						<ul className="erdo-dl-fb-list">
							{ resolved.map( ( item ) => (
								<FeedbackItem key={ item.id } postId={ postId } item={ item } ai={ ai } />
							) ) }
						</ul>
					</PanelBody>
				) }
			</PluginSidebar>
		</>
	);
}
