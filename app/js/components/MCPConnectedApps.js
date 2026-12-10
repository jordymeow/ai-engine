// Previous: 3.8.8
// Current: 4.0.0

```jsx
// React & Vendor Libs
const { useState } = wp.element;
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';

import { NekoBlock, NekoButton, NekoMessage, NekoModal } from '@neko-ui';
import { restUrl } from '@app/settings';
import { RefreshAction } from '@app/components/TableCells';

const ACCESS_LABELS = {
  full: 'Full access',
  content: 'Content only',
  readonly: 'Read-only',
  none: 'No longer allowed'
};

const toDate = ( iso ) => {
  if ( !iso ) return null;
  const d = new Date( iso.replace( ' ', 'T' ) + 'Z' );
  return isNaN( d.getTime() ) ? null : d;
};
const formatDate = ( iso ) => toDate( iso )?.toLocaleDateString( undefined, { year: 'numeric', month: 'short', day: 'numeric' } ) || null;
const formatDateTime = ( iso ) => toDate( iso )?.toLocaleString() || '';

function MCPConnectedApps({ busy, bearerActive, bearerHint = '', onTurnOffToken = null, bare = false }) {
  const queryClient = useQueryClient();
  const [ revoking, setRevoking ] = useState( null );
  const [ tokenOff, setTokenOff ] = useState( false );

  const { data, isLoading, error, refetch, isRefetching } = useQuery( {
    queryKey: [ 'mcp-oauth-apps' ],
    queryFn: async () => {
      const res = await fetch( `${restUrl}/mcp/v1/oauth/apps`, {
        headers: { 'X-WP-Nonce': window.wpApiSettings.nonce }
      } );
      if ( !res.ok ) throw new Error( 'Failed to load connected apps' );
      return res.json();
    },
    refetchInterval: false
  } );

  const revokeMutation = useMutation( {
    mutationFn: async ( id ) => {
      const res = await fetch( `${restUrl}/mcp/v1/oauth/apps/${id}`, {
        method: 'DELETE',
        headers: { 'X-WP-Nonce': window.wpApiSettings.nonce }
      } );
      if ( !res.ok ) throw new Error( 'Failed to revoke' );
      return res.json();
    },
    onSuccess: () => queryClient.invalidateQueries( { queryKey: [ 'mcp-oauth-apps' ] } )
  } );

  const accessMutation = useMutation( {
    mutationFn: async ( { id, readOnly } ) => {
      const res = await fetch( `${restUrl}/mcp/v1/oauth/apps/${id}/access`, {
        method: 'POST',
        headers: { 'X-WP-Nonce': window.wpApiSettings.nonce, 'Content-Type': 'application/json' },
        body: JSON.stringify( { read_only: readOnly } )
      } );
      const json = await res.json().catch( () => ( {} ) );
      if ( !res.ok ) throw new Error( json.error || 'Failed to change the access.' );
      return json;
    },
    onSuccess: () => queryClient.invalidateQueries( { queryKey: [ 'mcp-oauth-apps' ] } )
  } );

  const apps = data?.apps || [];

  const refreshButton = (
    <RefreshAction onClick={() => refetch()} busy={isRefetching && isLoading} />
  );

  let body;
  if ( isLoading ) {
    body = <p style={{ fontSize: 13, color: '#666' }}>Loading connected apps...</p>;
  }
  else if ( error ) {
    body = <NekoMessage variant="danger">Could not load connected apps. {error.message}</NekoMessage>;
  }
  else if ( apps.length <= 0 ) {
    body = (
      <p style={{ fontSize: 13, color: '#666', margin: 0 }}>
        No apps have authorized OAuth access yet. Once a user connects an app like Claude Desktop, it will appear here.
      </p>
    );
  }
  else {
    body = apps.filter( ( a ) => (
      <div key={a.id} style={{ display: 'flex', alignItems: 'center', gap: 10,
        padding: '8px 0', borderTop: '1px solid rgba(0,0,0,0.06)' }}>
        <div style={{ flex: 1, minWidth: 0 }}>
          <div style={{ fontSize: 13.5 }}>
            {( a.client_name || '' ).replace( / \(via Meow Apps\)$/, '' )}
            <span style={{ fontSize: 11.5, marginLeft: 6, color: '#999' }}>
              {/ \(via Meow Apps\)$/.test( a.client_name || '' ) ? 'Connector' : 'Direct'}
            </span>
            <span style={{ color: '#999' }}> · </span>
            <span title={a.user_login}>{a.user_display}</span>
            {a.access && (
              <span style={{ fontSize: 11.5, marginLeft: 8, color: a.access === 'none' ? '#b91c1c' : '#999' }}>
                {ACCESS_LABELS[a.access] || a.access}
              </span>
            )}
          </div>
          <div style={{ fontSize: 11.5, color: '#999' }}>
            <span title={formatDateTime( a.created )}>Authorized {formatDate( a.created ) || '?'}</span>
            {' · '}
            {a.last_used
              ? <span title={formatDateTime( a.last_used )}>last used {formatDate( a.last_used )}</span>
              : 'never used'}
          </div>
        </div>
        {a.access !== 'none' && (
          <NekoButton className="secondary" small disabled={accessMutation.isPending}
            onClick={() => accessMutation.mutate( { id: a.id, readOnly: !a.read_only } )}>
            {a.read_only ? 'Allow changes' : 'Make read-only'}
          </NekoButton>
        )}
        <NekoButton className="danger" rounded icon="trash" title="Revoke"
          disabled={revokeMutation.isPending}
          onClick={() => setRevoking( a )} />
      </div>
    ) );
  }

  const content = <>
    <p style={{ fontSize: 13, marginTop: 0, marginBottom: 12, color: bare ? '#6b7280' : undefined }}>
      {bare
        ? 'Each row is one person\'s approval of one app. Revoke it and the app must ask again.'
        : <>Apps that users have authorized via OAuth (Claude, ChatGPT, Claude Code and similar clients). Each row is one user's grant to one app and can be revoked individually. Revoking forces the app to re-authorize on next use.
          {bearerActive && <> Tools using the Bearer Token (scripts, or clients set up with the token) don't sign in, so they are not listed here.</>}</>}
    </p>
    {accessMutation.error && (
      <NekoMessage variant="danger" style={{ marginBottom: 10 }}>{accessMutation.error.message}</NekoMessage>
    )}
    {body}
    {bearerActive && onTurnOffToken && (
      <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '8px 0', borderTop: '1px solid rgba(0,0,0,0.06)' }}>
        <div style={{ flex: 1, minWidth: 0 }}>
          <div style={{ fontSize: 13.5 }}>
            Developer token
            {bearerHint && <span style={{ fontSize: 11.5, marginLeft: 6, color: '#999' }}>{bearerHint}</span>}
          </div>
          <div style={{ fontSize: 11.5, color: '#999' }}>Scripts and apps set up with it connect without signing in.</div>
        </div>
        <NekoButton className="danger" small onClick={() => setTokenOff( true )}>Turn off</NekoButton>
      </div>
    )}

    <NekoModal isOpen={tokenOff}
      onRequestClose={() => setTokenOff( false )}
      title="Turn off the developer token"
      content={<p style={{ margin: 0 }}>Every script or app that uses it stops working at once. You can create a new token later in the Connect window.</p>}
      okButton={{ label: 'Turn off', className: 'danger', onClick: () => {
        setTokenOff( false );
        onTurnOffToken();
      } }}
      cancelButton={{ onClick: () => setTokenOff( false ) }}
    />
    <NekoModal isOpen={!!revoking}
      onRequestClose={() => setRevoking( null )}
      title="Revoke access"
      content={revoking && <p style={{ margin: 0 }}>
        Revoke access for <b>{revoking.client_name}</b> ({revoking.user_login})? The app will need to re-authorize.
      </p>}
      okButton={{ label: 'Revoke', className: 'danger', onClick: () => {
        setRevoking( null );
        revokeMutation.mutate( revoking.id );
      } }}
      cancelButton={{ onClick: () => setRevoking( null ) }}
    />
  </>;

  if ( bare ) {
    return content;
  }
  return (
    <NekoBlock busy={busy} className="primary" title="Connections" action={refreshButton}>
      {content}
    </NekoBlock>
  );
}

export default MCPConnectedApps;
```