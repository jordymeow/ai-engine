// Previous: none
// Current: 4.0.2

const { __ } = wp.i18n;

const WEEK = 7 * 24 * 3600 * 1000;

export const isRecent = ( iso ) => {
  const time = iso ? new Date( iso.replace( ' ', 'T' ) + 'Z' ).getTime() : NaN;
  return !isNaN( time ) && Date.now() - time < WEEK;
};

// How an assistant reaches the site: through the Meow Apps connector, a direct OAuth
// connection, or the developer token.
export const routeOf = ( name = '' ) => {
  const m = name.match( /^(.*) \(via Meow Apps\)$/ );
  if ( m ) return { name: m[1], route: 'connector' };
  const t = name.match( /^(.*) \(token\)$/ );
  if ( t ) return { name: t[1], route: 'token' };
  if ( /bearer|token/i.test( name ) ) return { name: __( 'Developer tools', 'ai-engine' ), route: 'token' };
  return { name, route: 'direct' };
};

/**
 * The site's AI assistant connections, one row per app on one route, and one for the token.
 * The Dashboard and the MCP tab both count these rows: the Dashboard used to count only the
 * signed-in apps, so a site used through its token read "0 connections" there and "1" in MCP.
 *
 * apps: the OAuth apps (access 'none' left out), assistants: the usage's assistants,
 * hasToken: whether a developer token is set.
 */
export const connectionRows = ( apps = [], assistants = [], hasToken = false ) => {
  const rows = [];
  const addRow = ( rawName, { count = 0, recent = false, calls = 0 } ) => {
    const { name, route } = routeOf( rawName );
    // There is one token: calls from before tools were named ("Bearer token") and after
    // ("Claude Code") are the same connection, named after the most specific one.
    const row = rows.find( r => r.route === route && ( route === 'token' || r.name === name ) );
    if ( row ) {
      row.count += count; row.recent = row.recent || recent; row.calls += calls;
      if ( route === 'token' && name !== __( 'Developer tools', 'ai-engine' ) ) row.name = name;
    }
    else { rows.push( { name, route, count, recent, calls } ); }
  };
  apps.filter( a => a.access !== 'none' )
    .forEach( a => addRow( a.client_name || __( 'Unknown app', 'ai-engine' ), { count: 1, recent: isRecent( a.last_used ) } ) );
  ( assistants || [] ).forEach( a => addRow( a.name, { recent: true, calls: a.calls } ) );
  // The token is listed even before its first call, so the list matches the count above it.
  if ( hasToken && !rows.some( r => r.route === 'token' ) ) {
    addRow( 'Bearer token', {} );
  }
  rows.sort( ( x, y ) => y.calls - x.calls || y.recent - x.recent );
  return rows;
};
