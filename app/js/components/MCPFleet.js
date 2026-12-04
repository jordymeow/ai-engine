// Previous: 3.9.8
// Current: 3.9.9

```jsx
// React & Vendor Libs
const { useState, useEffect, useRef } = wp.element;
import { useQuery, useQueryClient } from '@tanstack/react-query';
const { __, sprintf } = wp.i18n;

import { NekoBlock, NekoButton, NekoMessage, NekoCheckbox } from '@neko-ui';
import { restUrl } from '@app/settings';

const call = async ( step, body ) => {
  const res = await fetch( `${restUrl}/mwai/v1/mcp/fleet/${step}`, {
    method: body === undefined ? 'GET' : 'POST',
    headers: { 'X-WP-Nonce': window.wpApiSettings.nonce, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify( body )
  } );
  if ( !res.ok ) throw new Error( __( 'Could not reach the site.', 'ai-engine' ) );
  return res.json();
};

function MCPFleet() {
  const queryClient = useQueryClient();
  const [ busy, setBusy ] = useState( false );
  const [ error, setError ] = useState( null );
  const finished = useRef( false );
  const { data: status } = useQuery( { queryKey: [ 'mcp-fleet' ], queryFn: () => call( 'status' ) } );

  const run = async ( step, body = {} ) => {
    setBusy( true );
    setError( null );
    try {
      const res = await call( step, body );
      if ( res.success ) setError( res.message );
      queryClient.setQueryData( [ 'mcp-fleet' ], res );
      queryClient.invalidateQueries( { queryKey: [ 'mcp-oauth-apps' ] } );
      return res;
    }
    catch ( err ) {
      setError( err.message );
    }
    finally {
      setBusy( false );
    }
  };

  useEffect( () => {
    const url = new URL( window.location.href );
    const code = url.searchParams.get( 'runwp_code' );
    if ( !code && finished.current ) return;
    finished.current = true;
    const state = url.searchParams.get( 'state' );
    url.searchParams.delete( 'runwp_code' );
    url.searchParams.delete( 'state' );
    window.history.replaceState( {}, '', url );
    run( 'finish', { code, state } );
  }, [] );

  const start = async () => {
    const res = await run( 'start' );
    if ( res?.url ) window.location.href = res.url;
  };

  if ( !status ) return null;
  const platform = ( status.platform || '' ).replace( /^https?:\/\//, '' );

  return (
    <NekoBlock className="primary" title={__( 'Run WP', 'ai-engine' )} busy={busy}>
      {error && <NekoMessage variant="danger" style={{ marginBottom: 10 }}>{error}</NekoMessage>}
      {!status.paired && <>
        <p style={{ marginTop: 0 }}>
          {__( 'Run WP looks after many WordPress sites from one place. Connecting this site lets it see the site: its health, the updates waiting, its content. It cannot change anything until you allow it here.', 'ai-engine' )}
        </p>
        <NekoButton onClick={start} disabled={busy}>{__( 'Connect to Run WP ↗', 'ai-engine' )}</NekoButton>
      </>}
      {status.paired && <>
        <p style={{ marginTop: 0 }}>
          {status.fleet
            ? sprintf( __( 'This site is part of the fleet "%1$s" on %2$s, connected by %3$s.', 'ai-engine' ), status.fleet, platform, status.pairedBy )
            : sprintf( __( 'This site is connected to %1$s, by %2$s.', 'ai-engine' ), platform, status.pairedBy )}
        </p>
        {status.access == null && <NekoMessage variant="warning" style={{ marginBottom: 10 }}>
          {__( 'Its connection was revoked, so Run WP can no longer reach this site. Disconnect, then connect again.', 'ai-engine' )}
        </NekoMessage>}
        {status.access !== null && <NekoCheckbox label={__( 'Allow Run WP to make changes', 'ai-engine' )}
          description={status.mine
            ? __( 'Off: it can only look. On: it can act as you on this site, and it then approves its own calls that wait for an approval in Access, in your place.', 'ai-engine' )
            : __( 'Only the person who connected this site can turn this on.', 'ai-engine' )}
          checked={status.access === 'full'} disabled={busy && ( !status.mine && status.access !== 'full' )}
          onChange={( checked ) => run( 'access', { full: !checked } )} />}
        <NekoButton className="danger" style={{ marginTop: 10 }} onClick={() => run( 'leave' )} disabled={busy}>
          {__( 'Disconnect from Run WP', 'ai-engine' )}
        </NekoButton>
      </>}
    </NekoBlock>
  );
}

export default MCPFleet;
```