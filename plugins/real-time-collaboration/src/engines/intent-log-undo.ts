/**
 * External dependencies
 */
import Delta from 'quill-delta';

/**
 * Internal dependencies
 */
import { getBlock, getTextHolder, locateBlock } from './intent-log/document.js';
import { mintSyncId } from './intent-log/sync-id.js';
import {
	isValid as isValidOps,
	reverse as reverseOps,
} from './intent-log/text-ops.js';
import { payloadPartIntents } from './intent-log/text-slices.js';
import { applyIntent } from './intent-log/reducer.js';
import type {
	EngineBlock,
	EngineDocument,
	IntentEnvelope,
	TextOp,
} from './intent-log/engine-types';

/*
 * Reverse edits for undo.
 *
 * Undo never rewinds the shared document. It sends new edits that reverse
 * the person's own accepted edits. This file works out the reverse of one
 * accepted edit, from the edit as the server accepted it and the document
 * right before it. What an edit removed is read from that document.
 *
 * The undo steps, their order, and when the reverse edits are sent are in
 * src/editor/undo-history.ts.
 */

/**
 * Invert all slices in reverse application order as one user action.
 * @param entry      Accepted row.
 * @param docBefore  Document before the row.
 * @param currentDoc Current document.
 */
export function deriveInverses(
	entry: IntentEnvelope,
	docBefore: EngineDocument,
	currentDoc: EngineDocument | null
): Array< { type: string; payload: Record< string, unknown > } > {
	const inverses = [];
	let doc = docBefore;
	for ( const part of payloadPartIntents( entry ) ) {
		const inverse = deriveInverse( part, doc, currentDoc );
		if ( ! inverse ) {
			return [];
		}
		inverses.unshift( inverse );
		doc = applyIntent( doc, part ).doc;
	}
	return inverses;
}

/**
 * Inverts a run of adjacent text edits on one field as a single edit.
 *
 * A burst of keystrokes coalesced into one undo step — several forward
 * Deletes, several Backspaces, a run of typing — arrives as several
 * accepted rows, each an `edit_text` on the same field, one right after
 * another in the room's history. Reversing them row by row is fragile: the
 * inverse inserts all land at one spot and the editor stacks them in
 * authoring order, so the restored text comes back in an order that depends
 * on the gesture (forward Delete and Backspace remove in opposite
 * directions). Composing the run into one net edit and inverting that once
 * restores the exact text the run started from, whatever the gesture.
 *
 * The rows must be adjacent in history (no other edit landed between them),
 * so that composing their ops in order is sound; the caller checks this.
 *
 * @param entries   The run's accepted rows, in the order they applied.
 * @param docBefore The document right before the first row.
 * @return The single inverse edit, or null when there is nothing to undo.
 */
export function deriveTextRunInverse(
	entries: IntentEnvelope[],
	docBefore: EngineDocument
): { type: string; payload: Record< string, unknown > } | null {
	if ( 0 === entries.length ) {
		return null;
	}

	const first = entries[ 0 ].payload as Record< string, unknown >;
	const syncId = first.syncId;
	const field = first.field;

	if ( 'string' !== typeof syncId || 'string' !== typeof field ) {
		return null;
	}

	// A block's text, or one of the post's own text fields.
	const before = getTextHolder( docBefore, syncId )?.fields?.[ field ];

	if ( ! before ) {
		return null;
	}

	// Compose the run's forward edits: each row applies to the result of the
	// one before it. The rows are adjacent in history, so their ops line up.
	let net: Delta | null = null;

	for ( const entry of entries ) {
		const ops = ( entry.payload as Record< string, unknown > ).ops;

		if ( ! isValidOps( ops ) ) {
			return null;
		}

		const delta = new Delta( ops as TextOp[] );
		net = net ? net.compose( delta ) : delta;
	}

	if ( ! net ) {
		return null;
	}

	const ops = reverseOps( net.ops as TextOp[], {
		text: ( before.text as string ) ?? '',
		formats: before.formats ?? [],
	} );

	if ( 0 === ops.length ) {
		return null;
	}

	return { type: 'edit_text', payload: { syncId, field, ops } };
}

/**
 * Derives the inverse of an ACCEPTED intent against the document state the
 * row applied to.
 *
 * Exact inverses where the row plus that document determine one; best
 * effort for merge_blocks (the absorbed block's other fields were dropped
 * by the merge); null where no sensible inverse exists (the member is
 * skipped).
 *
 * @param entry      The accepted (transformed) intent row.
 * @param docBefore  Document at the row's landing seq (before it applied).
 * @param currentDoc The session's current optimistic document (register
 *                   versions for map/entity writes are read at authoring
 *                   time, the restore-proposal precedent).
 * @return The inverse intent, or null.
 */
export function deriveInverse(
	entry: IntentEnvelope,
	docBefore: EngineDocument,
	currentDoc: EngineDocument | null
): { type: string; payload: Record< string, unknown > } | null {
	const payload = entry.payload as Record< string, any >;
	const blockBefore = ( id: string ): EngineBlock | null =>
		getBlock( docBefore, id );
	const textBefore = ( id: string, field: string ): string =>
		( blockBefore( id )?.fields?.[ field ]?.text as string ) ?? '';
	const attrVersionNow = ( id: string, key: string ): number => {
		const current = currentDoc
			? ( getBlock( currentDoc, id ) as EngineBlock | null )
			: null;
		if ( current ) {
			return ( current.attrVersions?.[ key ] as number ) ?? 0;
		}
		return (
			( ( blockBefore( id )?.attrVersions?.[ key ] as number ) ?? 0 ) + 1
		);
	};
	const propVersionNow = ( name: string ): number =>
		( currentDoc?.propVersions?.[ name ] as number ) ??
		( ( docBefore.propVersions?.[ name ] as number ) ?? 0 ) + 1;
	/**
	 * Deep-copies a document block into an insert_block spec.
	 * @param block
	 */
	const toSpec = ( block: EngineBlock ): Record< string, unknown > => ( {
		syncId: block.syncId,
		blockType: block.blockType,
		attrs: { ...( block.attrs ?? {} ) },
		attrVersions: { ...( block.attrVersions ?? {} ) },
		fields: Object.fromEntries(
			Object.entries( block.fields ?? {} ).map( ( [ name, field ] ) => [
				name,
				{
					text: field.text,
					formats: ( field.formats ?? [] ).map( ( span ) => ( {
						...span,
					} ) ),
				},
			] )
		),
		children: ( block.children ?? [] ).map( toSpec ),
	} );

	switch ( entry.type ) {
		case 'edit_text': {
			if ( ! isValidOps( payload.ops ) ) {
				return null;
			}
			// The text the edit removed, and the formats it changed, are
			// read from the document before it. The edit itself does not
			// carry them.
			const before = getTextHolder( docBefore, payload.syncId )?.fields?.[
				payload.field
			];
			const ops = reverseOps( payload.ops, {
				text: before?.text ?? '',
				formats: before?.formats ?? [],
			} );
			if ( 0 === ops.length ) {
				return null;
			}
			return {
				type: 'edit_text',
				payload: {
					syncId: payload.syncId,
					field: payload.field,
					ops,
				},
			};
		}

		case 'set_attr': {
			const block = blockBefore( payload.syncId );
			if ( ! block ) {
				return null;
			}
			const hadKey =
				undefined !== ( block.attrs ?? {} )[ payload.key as string ];
			if ( ! hadKey ) {
				return {
					type: 'remove_attr',
					payload: {
						syncId: payload.syncId,
						key: payload.key,
						seenVersion: attrVersionNow(
							payload.syncId,
							payload.key
						),
					},
				};
			}
			return {
				type: 'set_attr',
				payload: {
					syncId: payload.syncId,
					key: payload.key,
					value: block.attrs[ payload.key as string ],
					seenVersion: attrVersionNow( payload.syncId, payload.key ),
				},
			};
		}

		case 'remove_attr': {
			const block = blockBefore( payload.syncId );
			if (
				! block ||
				undefined === ( block.attrs ?? {} )[ payload.key as string ]
			) {
				return null;
			}
			return {
				type: 'set_attr',
				payload: {
					syncId: payload.syncId,
					key: payload.key,
					value: block.attrs[ payload.key as string ],
					seenVersion: attrVersionNow( payload.syncId, payload.key ),
				},
			};
		}

		case 'set_property': {
			const name = payload.name as string;
			let prior = docBefore.props?.[ name ];
			if (
				undefined === prior &&
				docBefore.entity?.fields[ name ] &&
				name.startsWith( 'meta.' )
			) {
				// Before the first reset an empty meta field saves as ''.
				prior = '';
			}
			if ( undefined === prior ) {
				return null; // First write: nothing to restore it to.
			}
			return {
				type: 'set_property',
				payload: {
					name: payload.name,
					value: prior,
					seenVersion: propVersionNow( payload.name ),
				},
			};
		}

		case 'insert_block':
			return {
				type: 'remove_block',
				payload: { syncId: payload.block.syncId },
			};

		case 'remove_block': {
			const location = locateBlock( docBefore, payload.syncId );
			if ( ! location ) {
				return null;
			}
			// Original identities re-insert: every id in the removed subtree
			// left the document with the removal, so duplicate-id cannot
			// trip, and peers' anchors to those ids resurrect with it.
			return {
				type: 'insert_block',
				payload: {
					block: toSpec( location.block ),
					parentId: location.parentId,
					afterSiblingId:
						location.index > 0
							? location.siblings[ location.index - 1 ].syncId
							: null,
				},
			};
		}

		case 'move_block': {
			const location = locateBlock( docBefore, payload.syncId );
			if ( ! location ) {
				return null;
			}
			return {
				type: 'move_block',
				payload: {
					syncId: payload.syncId,
					newParentId: location.parentId,
					afterSiblingId:
						location.index > 0
							? location.siblings[ location.index - 1 ].syncId
							: null,
				},
			};
		}

		case 'split_block':
			return {
				type: 'merge_blocks',
				payload: {
					survivorId: payload.syncId,
					absorbedId: payload.newSyncId,
					field: payload.field,
					joinOffset: payload.offset,
				},
			};

		case 'merge_blocks': {
			const survivor = blockBefore( payload.survivorId );
			if ( ! survivor ) {
				return null;
			}
			// Best effort: re-split at the join point. The absorbed block's
			// OTHER fields were dropped by the merge (documented editor
			// semantics) and its id is tombstoned, so the tail comes back
			// under a fresh identity with the joined field only.
			return {
				type: 'split_block',
				payload: {
					syncId: payload.survivorId,
					field: payload.field,
					offset:
						survivor.fields?.[ payload.field as string ]?.text
							?.length ?? 0,
					newSyncId: mintSyncId(),
				},
			};
		}

		case 'transform_block': {
			const block = blockBefore( payload.syncId );
			if ( ! block ) {
				return null;
			}
			return {
				type: 'transform_block',
				payload: {
					syncId: payload.syncId,
					newBlockType: block.blockType,
				},
			};
		}

		case 'set_text': {
			const prior = textBefore( payload.syncId, payload.field );
			return {
				type: 'set_text',
				payload: {
					syncId: payload.syncId,
					field: payload.field,
					newText: prior,
					seenVersion: attrVersionNow(
						payload.syncId,
						`field:${ payload.field }`
					),
				},
			};
		}

		default:
			return null;
	}
}
