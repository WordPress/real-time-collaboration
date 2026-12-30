/**
 * External dependencies
 */
import {
	afterEach,
	beforeEach,
	describe,
	expect,
	it,
	jest,
} from '@jest/globals';

/**
 * WordPress dependencies
 */
import { addFilter, removeFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import {
	getProviderCreators,
	registerSyncTransport,
	resetProviderCreatorsForTesting,
	type TransportRegistration,
} from '../../../plugins/real-time-collaboration/src/registry/transports';
import type {
	EngineSessionCodec,
	ProviderCreator,
	ProviderCreatorOptions,
	ProviderCreatorResult,
} from '../../../plugins/real-time-collaboration/src/registry/types';

const NAMESPACE = 'wp-rtc/tests/transports';

const connection: ProviderCreatorResult = {
	destroy: () => {},
	on: () => {},
};

/**
 * A transport whose connect function records what it was given.
 *
 * @param slug            The transport's slug.
 * @param protocolVersion The transport's protocol version.
 * @return The registration, and its connect function.
 */
const transport = ( slug: string, protocolVersion = 1 ) => {
	const connect = jest.fn< ProviderCreator >( async () => connection );
	const registration: TransportRegistration = {
		slug,
		protocolVersion,
		create: () => connect,
	};

	return { connect, registration };
};

const announce = ( value: unknown ) => {
	( window as { _wpCollaborationSync?: unknown } )._wpCollaborationSync =
		value;
};

const options: ProviderCreatorOptions = {
	objectType: 'postType/post',
	objectId: '7',
	session: { clientId: 1 } as EngineSessionCodec,
};

describe( 'the transport registry', () => {
	// The plugin's own transports, registered as src/index.ts does.
	let polling: ReturnType< typeof transport >;
	let socket: ReturnType< typeof transport >;

	beforeEach( () => {
		resetProviderCreatorsForTesting();
		(
			window as { __experimentalEnableRealTimeCollaboration?: boolean }
		 ).__experimentalEnableRealTimeCollaboration = true;

		polling = transport( 'http-polling' );
		socket = transport( 'websocket' );
		registerSyncTransport( polling.registration );
		registerSyncTransport( socket.registration );
	} );

	afterEach( () => {
		removeFilter( 'sync.transports', NAMESPACE );
		resetProviderCreatorsForTesting();
		announce( undefined );
	} );

	it( 'uses the first announced transport', async () => {
		announce( {
			transports: [ 'websocket', 'http-polling' ],
			transportProtocol: 1,
		} );

		const creators = getProviderCreators();
		expect( creators ).toHaveLength( 1 );
		await creators[ 0 ]( options );

		expect( socket.connect ).toHaveBeenCalledWith( options );
		expect( polling.connect ).not.toHaveBeenCalled();
	} );

	it( 'uses nothing when the server announced no transport', () => {
		expect( getProviderCreators() ).toEqual( [] );
	} );

	/*
	 * The path of a transport that another plugin provides. The plugin's
	 * script exports nothing, so the `sync.transports` filter is the only
	 * way in. The server announces the other plugin's slug first.
	 */
	describe( 'with a transport that other code adds through the sync.transports filter', () => {
		let outside: ReturnType< typeof transport >;

		beforeEach( () => {
			outside = transport( 'outside' );
			announce( {
				transports: [ 'outside', 'http-polling', 'websocket' ],
				transportProtocol: 1,
			} );
		} );

		it( 'gives each room and its session to that transport, and to no other', async () => {
			addFilter(
				'sync.transports',
				NAMESPACE,
				( transports: TransportRegistration[] ) => [
					...transports,
					outside.registration,
				]
			);

			const creators = getProviderCreators();
			expect( creators ).toHaveLength( 1 );
			await creators[ 0 ]( options );

			expect( outside.connect ).toHaveBeenCalledWith( options );
			expect( polling.connect ).not.toHaveBeenCalled();
			expect( socket.connect ).not.toHaveBeenCalled();
		} );

		it( 'lets that transport hand a room to polling, which it finds in the filtered list', async () => {
			addFilter(
				'sync.transports',
				NAMESPACE,
				( transports: TransportRegistration[] ) => {
					const own = transports.find(
						( { slug } ) => 'http-polling' === slug
					);

					return [
						...transports,
						{
							slug: 'outside',
							protocolVersion: 1,
							create: () => own!.create(),
						},
					];
				}
			);

			await getProviderCreators()[ 0 ]( options );

			expect( polling.connect ).toHaveBeenCalledWith( options );
		} );

		it( 'keeps the choice made when the first room asked, so a filter added later changes nothing', async () => {
			// The other script must add its filter before the editor
			// loads its first record. Here it is late: the next announced
			// transport was chosen, and stays.
			expect( getProviderCreators() ).toHaveLength( 1 );

			addFilter(
				'sync.transports',
				NAMESPACE,
				( transports: TransportRegistration[] ) => [
					...transports,
					outside.registration,
				]
			);
			await getProviderCreators()[ 0 ]( options );

			expect( outside.connect ).not.toHaveBeenCalled();
			expect( polling.connect ).toHaveBeenCalledWith( options );
		} );

		it( 'uses the next announced transport when the browser does not have that one', async () => {
			await getProviderCreators()[ 0 ]( options );

			expect( polling.connect ).toHaveBeenCalledWith( options );
		} );

		it( 'uses nothing when that transport announces a protocol version the others do not have', () => {
			// One number is announced, the active transport's, and it is
			// compared with every slug.
			announce( {
				transports: [ 'outside', 'http-polling', 'websocket' ],
				transportProtocol: 2,
			} );

			expect( getProviderCreators() ).toEqual( [] );
		} );
	} );
} );
