/**
 * A stand-in for the browser's WebSocket. It records what is sent, and a
 * test opens it, closes it and delivers messages by hand.
 */
export class FakeWebSocket {
	static instances: FakeWebSocket[] = [];
	static OPEN = 1;
	static failConstruction = false;
	public readyState = 0;
	public sent: string[] = [];
	private listeners: Record< string, Array< ( e: object ) => void > > = {};

	public constructor(
		public url: string,
		public protocols?: string[]
	) {
		if ( FakeWebSocket.failConstruction ) {
			throw new Error( 'Socket unavailable' );
		}

		FakeWebSocket.instances.push( this );
	}

	public addEventListener( type: string, cb: ( e: object ) => void ): void {
		( this.listeners[ type ] ??= [] ).push( cb );
	}

	public send( data: string ): void {
		this.sent.push( data );
	}

	public close(): void {
		this.readyState = 3;
		this.emit( 'close', {} );
	}

	public open(): void {
		this.readyState = FakeWebSocket.OPEN;
		this.emit( 'open', {} );
	}

	public receive( data: object ): void {
		this.emit( 'message', { data: JSON.stringify( data ) } );
	}

	private emit( type: string, e: object ): void {
		( this.listeners[ type ] ?? [] ).forEach( ( cb ) => cb( e ) );
	}
}
